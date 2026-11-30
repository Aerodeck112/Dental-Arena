<?php
/**
 * The doctors' share of what was collected (Încasări medici): for a month, each payment on a
 * doctor's procedure, minus its part of the laboratory, gives the base; the doctor gets a percent
 * of it: the one set on the procedure, else the special one of its service (CAS: 40%), else the
 * one of the month's threshold (up to 30.000 lei collected: 30%, over: 45%). All of it editable.
 * The page asks its own password (010203 at first) besides the account.
 */
declare(strict_types=1);

const PAYOUT_PIN_DEFAULT = '010203';
const PAYOUT_PIN_MINUTES = 30;

/** The rules: thresholds [[from lei, percent], …], how they apply, special percents per service. */
function payout_settings(): array
{
    $s = setting('plata_medici');
    $s = is_array($s) ? $s : [];
    $tiers = [];
    foreach ((array) ($s['tiers'] ?? [[0, 30], [30000, 45]]) as $t) {
        if (is_array($t) && count($t) === 2 && is_numeric($t[0]) && is_numeric($t[1])) {
            $tiers[] = [max(0, (int) $t[0]), max(0, min(100, (float) $t[1]))];
        }
    }
    usort($tiers, static fn ($a, $b) => $a[0] <=> $b[0]);
    if ($tiers === [] || $tiers[0][0] !== 0) {
        array_unshift($tiers, [0, $tiers[0][1] ?? 30]);
    }
    // The services with their own percent; at first, those of CAS (the National Health Insurance House) at 40%.
    $special = $s['special'] ?? null;
    if (!is_array($special)) {
        $special = array_map(static fn ($c) => ['category_id' => (int) $c['id'], 'rate' => 40.0],
            db_all("SELECT id FROM categories WHERE name REGEXP '(^|[^[:alpha:]])CAS([^[:alpha:]]|$)' OR name LIKE '%Casa Na%' OR slug LIKE '%casa-nationala%'"));
    }
    return [
        'tiers' => $tiers,
        'mode' => ($s['mode'] ?? 'tot') === 'progresiv' ? 'progresiv' : 'tot',
        'special' => array_values(array_filter(array_map(static fn ($x) => ['category_id' => (int) ($x['category_id'] ?? 0), 'rate' => max(0, min(100, (float) ($x['rate'] ?? 0)))], $special), static fn ($x) => $x['category_id'] > 0)),
        'pin_hash' => (string) ($s['pin_hash'] ?? ''),
    ];
}

function payout_pin_check(string $pin): bool
{
    $hash = payout_settings()['pin_hash'];
    return $hash !== '' ? password_verify($pin, $hash) : hash_equals(PAYOUT_PIN_DEFAULT, $pin);
}

/** The page stays open for half an hour after its password, in this browser. */
function payout_unlocked(): bool
{
    session_begin();
    return (int) ($_SESSION['plata_medici'] ?? 0) > time() - PAYOUT_PIN_MINUTES * 60;
}

/** The percent of the thresholds for a month's collected sum (on all of it, or by brackets). */
function payout_tier_rate(int $gross, array $rules): float
{
    $tiers = $rules['tiers'];
    if ($rules['mode'] === 'tot' || $gross <= 0) {
        $rate = $tiers[0][1];
        foreach ($tiers as [$from, $r]) {
            if ($gross >= $from * 100) {
                $rate = $r;
            }
        }
        return $rate;
    }
    // By brackets: each part of the sum at its threshold's percent; the result as one percent.
    $share = 0.0;
    foreach ($tiers as $i => [$from, $r]) {
        $to = isset($tiers[$i + 1]) ? $tiers[$i + 1][0] * 100 : PHP_INT_MAX;
        $part = max(0, min($gross, $to) - $from * 100);
        $share += $part * $r / 100;
    }
    return round($share / $gross * 100, 6);
}

/**
 * A month's payments on the doctors' procedures and the doctors' share.
 *
 * @return array<int,array{doctor:string,lines:list<array>,gross:int,special_gross:int,lab:int,base:int,share:int,tier_rate:float,done:array}>
 */
function payout_month(string $month, array $locationIds, ?int $ledger = 0): array
{
    $rules = payout_settings();
    $special = array_column($rules['special'], 'rate', 'category_id');
    $from = "{$month}-01";
    $to = date('Y-m-t', strtotime($from));
    $in = implode(',', array_map('intval', $locationIds ?: [0]));
    $ledgerSql = $ledger === null ? '' : ($ledger === 0 ? ' AND pp.ledger_user_id IS NULL' : ' AND pp.ledger_user_id = ' . (int) $ledger);
    $rows = db_all("SELECT i.amount, pp.paid_on, pp.method, p.id AS procedure_id, p.doctor_id, p.name, p.tooth, p.price, p.discount, p.lab_cost, p.lab_id, p.doctor_rate, p.done,
            p.patient_id, pt.last_name, pt.first_name, s.category_id, c.name AS category, lb.name AS lab_name
        FROM procedure_payment_items i
        JOIN procedure_payments pp ON pp.id = i.payment_id AND pp.cancelled_at IS NULL
        JOIN procedures p ON p.id = i.procedure_id
        JOIN patients pt ON pt.id = p.patient_id
        LEFT JOIN services s ON s.id = p.service_id LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN labs lb ON lb.id = p.lab_id
        WHERE pp.paid_on BETWEEN ? AND ? AND pp.location_id IN ({$in}) AND p.doctor_id IS NOT NULL{$ledgerSql}
        ORDER BY pp.paid_on, pp.id", [$from, $to]);
    $names = array_column(db_all('SELECT id, public_name FROM doctors'), 'public_name', 'id');
    $out = [];
    foreach ($rows as $r) {
        $d = (int) $r['doctor_id'];
        $out[$d] ??= ['doctor' => (string) ($names[$d] ?? 'Medic #' . $d), 'lines' => [], 'gross' => 0, 'special_gross' => 0, 'lab' => 0, 'base' => 0, 'share' => 0, 'tier_rate' => 0.0, 'done' => []];
        $due = procedure_due(['done' => 1] + $r);
        $amount = (int) $r['amount'];
        // The laboratory in proportion to what was paid (all of it once the procedure is paid in full).
        $lab = $due > 0 ? min($amount, (int) round((int) $r['lab_cost'] * $amount / $due)) : 0;
        $isSpecial = $r['category_id'] !== null && isset($special[(int) $r['category_id']]);
        $out[$d]['lines'][] = $r + ['paid' => $amount, 'lab' => $lab, 'base' => max(0, $amount - $lab), 'special' => $isSpecial ? (float) $special[(int) $r['category_id']] : null];
        $out[$d][$isSpecial ? 'special_gross' : 'gross'] += $amount;
    }
    foreach ($out as $d => &$doc) {
        $doc['tier_rate'] = payout_tier_rate($doc['gross'], $rules);
        foreach ($doc['lines'] as &$l) {
            $l['rate'] = $l['doctor_rate'] !== null ? (float) $l['doctor_rate'] : ($l['special'] ?? $doc['tier_rate']);
            $l['rate_from'] = $l['doctor_rate'] !== null ? 'lucrare' : ($l['special'] !== null ? 'special' : 'prag');
            $l['share'] = (int) round($l['base'] * $l['rate'] / 100);
            $doc['lab'] += $l['lab'];
            $doc['base'] += $l['base'];
            $doc['share'] += $l['share'];
        }
        unset($l);
    }
    unset($doc);
    // The works done in the month (paid or not yet): for „what is still to collect”.
    foreach (db_all("SELECT p.doctor_id, COUNT(*) AS n, SUM(GREATEST(p.price - p.discount, 0)) AS due,
            SUM(COALESCE((SELECT SUM(i.amount) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = p.id AND pp.cancelled_at IS NULL), 0)) AS paid
        FROM procedures p WHERE p.done = 1 AND p.performed_on BETWEEN ? AND ? AND p.location_id IN ({$in}) AND p.doctor_id IS NOT NULL" . ($ledger === null ? '' : ($ledger === 0 ? ' AND p.ledger_user_id IS NULL' : ' AND p.ledger_user_id = ' . (int) $ledger)) . '
        GROUP BY p.doctor_id', [$from, $to]) as $w) {
        $d = (int) $w['doctor_id'];
        $out[$d] ??= ['doctor' => (string) ($names[$d] ?? 'Medic #' . $d), 'lines' => [], 'gross' => 0, 'special_gross' => 0, 'lab' => 0, 'base' => 0, 'share' => 0, 'tier_rate' => payout_tier_rate(0, $rules), 'done' => []];
        $out[$d]['done'] = ['n' => (int) $w['n'], 'due' => (int) $w['due'], 'paid' => min((int) $w['paid'], (int) $w['due'])];
    }
    uasort($out, static fn ($a, $b) => strcmp($a['doctor'], $b['doctor']));
    return $out;
}

/** The laboratories for a procedure's form: id → name (the active ones). */
function labs_list(): array
{
    return array_map('strval', array_column(db_all('SELECT id, name FROM labs WHERE active = 1 ORDER BY sort_order, name'), 'name', 'id'));
}

/** The laboratory chosen ('' none, an id, or „nou” with a new name, which is added). */
function lab_resolve(string $pick, string $newName): ?int
{
    if ($pick === 'nou') {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $newName) ?? ''), 0, 80);
        if ($name === '') {
            return null;
        }
        $id = db_value('SELECT id FROM labs WHERE name = ?', [$name]);
        if ($id) {
            db_run('UPDATE labs SET active = 1 WHERE id = ?', [(int) $id]);
            return (int) $id;
        }
        $id = db_insert('labs', ['name' => $name, 'sort_order' => 1 + (int) db_value('SELECT COALESCE(MAX(sort_order), 0) FROM labs'), 'created_at' => now_sql()]);
        audit('laborator-nou', $name);
        return $id;
    }
    $id = admin_int($pick);
    return $id !== null && db_value('SELECT 1 FROM labs WHERE id = ?', [$id]) ? $id : null;
}
