<?php
/**
 * The doctors' share of what was collected (Încasări medici): for a month, each payment on a
 * doctor's procedure, minus its part of the laboratory, gives the base; the doctor gets a percent
 * of it: the one set on the procedure, else its service's own percent (Ortodonție: 65%), else the
 * doctor's percent for the kind of work (Stomatologie, CAS, Medoc, Specialist), else the general
 * one (CAS 40%; Medoc as CAS until set), else the month's threshold (up to 30.000 lei after the laboratory: 30%, over: 45%).
 * All of it editable.
 * The page asks its own password (010203 at first) besides the account.
 */
declare(strict_types=1);

const PAYOUT_PIN_DEFAULT = '010203';
const PAYOUT_PIN_MINUTES = 30;

/** The kinds of work, each with its percent per doctor. */
const PAY_GROUPS = ['stomatologie' => 'Stomatologie', 'cas' => 'CAS', 'medoc' => 'Medoc', 'specialist' => 'Specialist'];

/**
 * The rules: thresholds [[from lei, percent], …] and how they apply; the kind of each service
 * (category id → stomatologie / cas / specialist) and its own percent, if any (category id →
 * percent); the general percent of CAS and of Specialist (null: the threshold's); each doctor's
 * three percents (null: the general one).
 */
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
    // The kind of each service; at first CAS for the services of the Health Insurance House,
    // Specialist for dento-alveolar surgery and orthodontics, Stomatologie for the rest. Rules saved
    // before the clinic's answer (revision 2) had implantology as Specialist: it goes back.
    $groups = is_array($s['groups'] ?? null) ? array_map('strval', $s['groups']) : [];
    $ownRates = is_array($s['category_rates'] ?? null) ? $s['category_rates'] : null;
    $categories = db_all('SELECT id, slug, name FROM categories');
    $rev = (int) ($s['rev'] ?? 1);
    foreach ($categories as $c) {
        if ($rev < 2 && $c['slug'] === 'implantologie' && ($groups[(int) $c['id']] ?? null) === 'specialist') {
            unset($groups[(int) $c['id']]);
        }
        // Medoc became a kind of its own (revision 3): the Medoc list, saved before as Stomatologie, is Medoc.
        if ($rev < 3 && payout_is_medoc($c) && ($groups[(int) $c['id']] ?? null) === 'stomatologie') {
            unset($groups[(int) $c['id']]);
        }
    }
    // The service's own percent: at first 65% on orthodontics.
    if ($ownRates === null) {
        $ownRates = [];
        foreach ($categories as $c) {
            if ($c['slug'] === 'ortodontie') {
                $ownRates[(int) $c['id']] = 65;
            }
        }
    }
    foreach ($categories as $c) {
        if (isset($groups[(int) $c['id']]) || isset($groups[(string) $c['id']])) {
            continue;
        }
        $old = array_column((array) ($s['special'] ?? []), 'rate', 'category_id');
        $groups[(int) $c['id']] = match (true) {
            isset($old[(int) $c['id']]) || preg_match('/(^|[^\p{L}])CAS([^\p{L}]|$)|Casa Na/u', (string) $c['name']) || str_contains((string) $c['slug'], 'casa-nationala') => 'cas',
            payout_is_medoc($c) => 'medoc',
            in_array($c['slug'], ['chirurgie-dento-alveolara', 'ortodontie'], true) => 'specialist',
            default => 'stomatologie',
        };
    }
    $groups = array_map(static fn ($g) => isset(PAY_GROUPS[$g]) ? $g : 'stomatologie', $groups);
    $rate = static fn ($v) => $v === null || $v === '' || !is_numeric($v) ? null : max(0, min(100, (float) $v));
    // The CAS percent saved with the first version (a list of special services) is kept.
    $firstSpecial = (array) ($s['special'] ?? []);
    $defaults = [
        'cas' => $rate($s['defaults']['cas'] ?? ($firstSpecial[0]['rate'] ?? 40)),
        // Medoc: until set (rules saved before it), the CAS percent.
        'medoc' => is_array($s['defaults'] ?? null) && array_key_exists('medoc', $s['defaults']) ? $rate($s['defaults']['medoc']) : $rate($s['defaults']['cas'] ?? ($firstSpecial[0]['rate'] ?? 40)),
        'specialist' => $rate($s['defaults']['specialist'] ?? null),
    ];
    $categoryRates = [];
    foreach ($ownRates as $id => $r) {
        if ($rate($r) !== null) {
            $categoryRates[(int) $id] = $rate($r);
        }
    }
    $doctors = [];
    foreach ((array) ($s['doctors'] ?? []) as $id => $r) {
        foreach (PAY_GROUPS as $g => $label) {
            $doctors[(int) $id][$g] = $rate($r[$g] ?? null);
        }
    }
    return [
        'tiers' => $tiers,
        'mode' => ($s['mode'] ?? 'tot') === 'progresiv' ? 'progresiv' : 'tot',
        'groups' => $groups,
        'category_rates' => $categoryRates,
        'defaults' => $defaults,
        'doctors' => $doctors,
        'pin_hash' => (string) ($s['pin_hash'] ?? ''),
    ];
}

/** The Medoc list (Servicii prin contract cu MEDOC). */
function payout_is_medoc(array $category): bool
{
    return $category['slug'] === 'servicii-medoc' || stripos((string) $category['name'], 'medoc') !== false;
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
 * @return array<int,array{doctor:string,lines:list<array>,by_group:array<string,int>,gross:int,lab:int,base:int,share:int,tier_rate:float,rates:array,done:array}>
 */
function payout_month(string $month, array $locationIds, ?int $ledger = 0): array
{
    $rules = payout_settings();
    $from = "{$month}-01";
    $to = date('Y-m-t', strtotime($from));
    $in = implode(',', array_map('intval', $locationIds ?: [0]));
    $ledgerSql = $ledger === null ? '' : ($ledger === 0 ? ' AND pp.ledger_user_id IS NULL' : ' AND pp.ledger_user_id = ' . (int) $ledger);
    $cols = 'p.id AS procedure_id, p.doctor_id, p.name, p.tooth, p.price, p.discount, p.insurer, p.insurer_amount, p.lab_cost, p.lab_id, p.doctor_rate, p.pay_group, p.done,
            p.patient_id, pt.last_name, pt.first_name, s.category_id, c.name AS category, lb.name AS lab_name';
    $joins = 'JOIN patients pt ON pt.id = p.patient_id
        LEFT JOIN services s ON s.id = p.service_id LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN labs lb ON lb.id = p.lab_id';
    $rows = db_all("SELECT i.amount, pp.paid_on, pp.method, 0 AS from_insurer, p.id AS procedure_id, p.doctor_id, p.name, p.tooth, p.price, p.discount, p.insurer, p.insurer_amount, p.lab_cost, p.lab_id, p.doctor_rate, p.pay_group, p.done,
            p.patient_id, pt.last_name, pt.first_name, s.category_id, c.name AS category, lb.name AS lab_name
        FROM procedure_payment_items i
        JOIN procedure_payments pp ON pp.id = i.payment_id AND pp.cancelled_at IS NULL
        JOIN procedures p ON p.id = i.procedure_id
        JOIN patients pt ON pt.id = p.patient_id
        LEFT JOIN services s ON s.id = p.service_id LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN labs lb ON lb.id = p.lab_id
        WHERE pp.paid_on BETWEEN ? AND ? AND pp.location_id IN ({$in}) AND p.doctor_id IS NOT NULL{$ledgerSql}
        ORDER BY pp.paid_on, pp.id", [$from, $to]);
    // What CAS / Medoc pays for a procedure: in the month the work was done (no payment is taken).
    $insurerRows = db_all("SELECT p.insurer_amount AS amount, p.performed_on AS paid_on, p.insurer AS method, 1 AS from_insurer, {$cols}
        FROM procedures p {$joins}
        WHERE p.done = 1 AND p.insurer IS NOT NULL AND p.insurer_amount > 0 AND p.performed_on BETWEEN ? AND ? AND p.location_id IN ({$in}) AND p.doctor_id IS NOT NULL"
        . ($ledger === null ? '' : ($ledger === 0 ? ' AND p.ledger_user_id IS NULL' : ' AND p.ledger_user_id = ' . (int) $ledger)), [$from, $to]);
    $rows = array_merge($rows, $insurerRows);
    usort($rows, static fn ($a, $b) => [$a['paid_on'], (int) $a['procedure_id'], (int) $a['from_insurer']] <=> [$b['paid_on'], (int) $b['procedure_id'], (int) $b['from_insurer']]);
    $names = array_column(db_all('SELECT id, public_name FROM doctors'), 'public_name', 'id');
    $blank = static fn (int $d) => ['doctor' => (string) ($names[$d] ?? 'Medic #' . $d), 'lines' => [], 'by_group' => array_fill_keys(array_keys(PAY_GROUPS), 0), 'base_by_group' => array_fill_keys(array_keys(PAY_GROUPS), 0), 'gross' => 0, 'lab' => 0, 'base' => 0, 'share' => 0, 'tier_rate' => 0.0, 'rates' => [], 'done' => []];
    $out = [];
    foreach ($rows as $r) {
        $d = (int) $r['doctor_id'];
        $out[$d] ??= $blank($d);
        // The work's whole value: what the patient pays and what CAS / Medoc pays.
        $value = procedure_due(['done' => 1] + $r) + ($r['insurer'] !== null ? (int) $r['insurer_amount'] : 0);
        $amount = (int) $r['amount'];
        // The laboratory in proportion to what was paid (all of it once the work is paid in full).
        $lab = $value > 0 ? min($amount, (int) round((int) $r['lab_cost'] * $amount / $value)) : 0;
        // The kind: set on the work, else its service's, else CAS / Medoc for a work they pay, else Stomatologie.
        $byService = $r['category_id'] !== null ? ($rules['groups'][(int) $r['category_id']] ?? 'stomatologie') : (in_array($r['insurer'], ['cas', 'medoc'], true) ? $r['insurer'] : 'stomatologie');
        $group = isset(PAY_GROUPS[(string) $r['pay_group']]) ? (string) $r['pay_group'] : $byService;
        $out[$d]['lines'][] = $r + ['paid' => $amount, 'lab' => $lab, 'base' => max(0, $amount - $lab), 'group' => $group, 'group_auto' => $byService];
        $out[$d]['by_group'][$group] += $amount;
        $out[$d]['base_by_group'][$group] += max(0, $amount - $lab);
    }
    foreach ($out as $d => &$doc) {
        // The threshold of the month: on what the doctor collected outside CAS and Medoc, after the laboratory.
        $doc['gross'] = $doc['base_by_group']['stomatologie'] + $doc['base_by_group']['specialist'];
        $doc['tier_rate'] = payout_tier_rate($doc['gross'], $rules);
        $doc['rates'] = payout_doctor_rates($d, $doc['tier_rate'], $rules);
        foreach ($doc['lines'] as &$l) {
            $ownRate = $l['category_id'] !== null ? ($rules['category_rates'][(int) $l['category_id']] ?? null) : null;
            [$l['rate_auto'], $l['rate_from']] = $ownRate !== null ? [$ownRate, 'al serviciului'] : [$doc['rates'][$l['group']]['rate'], $doc['rates'][$l['group']]['from']];
            $l['rate'] = $l['doctor_rate'] !== null ? (float) $l['doctor_rate'] : $l['rate_auto'];
            $l['rate_from'] = $l['doctor_rate'] !== null ? 'pe lucrare' : $l['rate_from'];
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
        if (!isset($out[$d])) {
            $out[$d] = $blank($d);
            $out[$d]['tier_rate'] = payout_tier_rate(0, $rules);
            $out[$d]['rates'] = payout_doctor_rates($d, $out[$d]['tier_rate'], $rules);
        }
        $out[$d]['done'] = ['n' => (int) $w['n'], 'due' => (int) $w['due'], 'paid' => min((int) $w['paid'], (int) $w['due'])];
    }
    uasort($out, static fn ($a, $b) => strcmp($a['doctor'], $b['doctor']));
    return $out;
}

/**
 * A doctor's percents for the month: the doctor's own, else the general one (CAS 40%; Medoc;
 * Specialist when set), else the threshold's. @return array<string,array{rate:float,from:string}>
 */
function payout_doctor_rates(int $doctorId, float $tierRate, array $rules): array
{
    $out = [];
    foreach (PAY_GROUPS as $g => $label) {
        $own = $rules['doctors'][$doctorId][$g] ?? null;
        $general = $g === 'stomatologie' ? null : $rules['defaults'][$g];
        $out[$g] = $own !== null ? ['rate' => $own, 'from' => 'al medicului']
            : ($general !== null ? ['rate' => $general, 'from' => 'general'] : ['rate' => $tierRate, 'from' => 'prag']);
    }
    return $out;
}

/**
 * Each work's laboratory cost at each laboratory (Servicii și prețuri), for the active laboratories:
 * service id → [laboratory id → cost in bani], in the laboratories' order.
 *
 * @param list<int>|null $serviceIds only these services (null: all)
 * @return array<int,array<int,int>>
 */
function service_lab_prices(?array $serviceIds = null): array
{
    if ($serviceIds === []) {
        return [];
    }
    $out = [];
    $where = $serviceIds !== null ? ' AND p.service_id IN (' . implode(',', array_map('intval', $serviceIds)) . ')' : '';
    foreach (db_all('SELECT p.service_id, p.lab_id, p.cost FROM service_lab_prices p JOIN labs l ON l.id = p.lab_id WHERE l.active = 1' . $where . ' ORDER BY l.sort_order, l.name') as $r) {
        $out[(int) $r['service_id']][(int) $r['lab_id']] = (int) $r['cost'];
    }
    return $out;
}

/** The laboratory costs of a work as data for the forms (admin.js): {"lab id": "250", …}. */
function lab_prices_attr(array $prices): string
{
    return $prices === [] ? '' : ' data-laboratoare="' . e((string) json_encode(array_map(static fn ($c) => lei_input($c), array_combine(array_map('strval', array_keys($prices)), $prices)), JSON_FORCE_OBJECT)) . '"';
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
