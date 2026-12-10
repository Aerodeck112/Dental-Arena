<?php
/**
 * The procedures done for a patient and what was paid for them (as in QDental): each doctor adds
 * what they did, with the price from the price list (it can be changed, or given a discount);
 * reception takes the payments. A payment is spread over the procedures not yet paid, the oldest
 * first; what is left over is an advance, used by the next procedure. Separate from the invoices.
 * An account with its own ledger keeps what it enters apart (ledger_users()).
 */
declare(strict_types=1);

const PROC_PAY_METHODS = ['numerar' => 'Numerar', 'card' => 'Card', 'transfer' => 'Transfer (OP)', 'altele' => 'Altă plată', 'qdental' => 'Din QDental'];

/** What the patient owes for a procedure (its price minus the discount; nothing while not done). */
function procedure_due(array $p): int
{
    return (int) $p['done'] === 1 ? max(0, (int) $p['price'] - (int) $p['discount']) : 0;
}

/**
 * The accounts with their own ledger (Utilizatori → „Registru separat”): what they enter (the
 * procedures they add, the payments they take) stays in their ledger. „Luduș 2”, or a doctor who
 * bills and collects himself. id → name.
 *
 * @return array<int,string>
 */
function ledger_users(): array
{
    static $all = null;
    return $all ??= array_map('strval', array_column(db_all('SELECT id, name FROM users WHERE own_ledger = 1 ORDER BY name'), 'name', 'id'));
}

function ledger_label(?int $ledger): string
{
    return $ledger === null || $ledger === 0 ? 'Registrul comun' : 'Registrul ' . (ledger_users()[$ledger] ?? "#{$ledger}");
}

/**
 * What part of the procedures and payments an account works with: from = the day its history
 * starts (history_from), ledger = null for all (administrators; $ask narrows it: „comun” or an
 * account's id), 0 for the common ledger, an account id for that account's own.
 *
 * @return array{from:?string,ledger:?int}
 */
function proc_scope(array $user, string $ask = ''): array
{
    if (!is_admin($user)) {
        return ['from' => history_from($user), 'ledger' => (int) ($user['own_ledger'] ?? 0) === 1 ? (int) $user['id'] : 0];
    }
    $ledger = match (true) {
        $ask === 'comun' => 0,
        $ask !== '' && isset(ledger_users()[(int) $ask]) => (int) $ask,
        default => null,
    };
    return ['from' => null, 'ledger' => $ledger];
}

/** The scope as SQL („ AND …”) on a table alias, with $dateCol for the day. @return array{0:string,1:list<mixed>} */
function proc_scope_sql(array $scope, string $alias, string $dateCol): array
{
    $sql = '';
    $params = [];
    if (($scope['from'] ?? null) !== null) {
        $sql .= " AND {$alias}.{$dateCol} >= ?";
        $params[] = $scope['from'];
    }
    if (($scope['ledger'] ?? null) === 0) {
        $sql .= " AND {$alias}.ledger_user_id IS NULL";
    } elseif (($scope['ledger'] ?? null) !== null) {
        $sql .= " AND {$alias}.ledger_user_id = ?";
        $params[] = (int) $scope['ledger'];
    }
    return [$sql, $params];
}

/**
 * A patient's procedures in the scope (proc_scope), newest first, each with what was paid for it.
 *
 * @return list<array>
 */
function patient_procedures(int $patientId, array $scope = []): array
{
    [$where, $params] = proc_scope_sql($scope, 'p', 'performed_on');
    return db_all(
        'SELECT p.*, d.public_name AS doctor, l.short_name AS clinic,
            COALESCE((SELECT SUM(i.amount) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = p.id AND pp.cancelled_at IS NULL), 0) AS paid
         FROM procedures p LEFT JOIN doctors d ON d.id = p.doctor_id LEFT JOIN locations l ON l.id = p.location_id
         WHERE p.patient_id = ?' . $where . ' ORDER BY p.performed_on DESC, p.id DESC',
        array_merge([$patientId], $params),
    );
}

/** @return array{total:int,paid:int,rest:int,advance:int,lab:int,count:int} */
function procedures_summary(int $patientId, array $scope = []): array
{
    $rows = patient_procedures($patientId, $scope);
    $total = array_sum(array_map('procedure_due', $rows));
    // Paid over a procedure's price (it happened in QDental) counts as advance.
    $paidOn = array_sum(array_map(static fn ($p) => min((int) $p['paid'], procedure_due($p)), $rows));
    [$where, $params] = proc_scope_sql($scope, 'pp', 'paid_on');
    $payments = (int) db_value('SELECT COALESCE(SUM(pp.amount), 0) FROM procedure_payments pp WHERE pp.patient_id = ? AND pp.cancelled_at IS NULL' . $where, array_merge([$patientId], $params));
    return [
        'total' => $total,
        'paid' => $paidOn,
        'rest' => max(0, $total - $paidOn),
        'advance' => max(0, $payments - $paidOn),
        'lab' => array_sum(array_map(static fn ($p) => (int) $p['lab_cost'], $rows)),
        'count' => count($rows),
    ];
}

/**
 * Spreads what a patient paid and is not yet on a procedure over the procedures not yet paid, the
 * oldest first. Call it inside the transaction that changed a procedure or a payment. Each ledger
 * on its own: a payment goes only to procedures of its ledger. With a scope (an account that
 * starts from zero) only its payments and procedures, since its day.
 */
function procedures_allocate(int $patientId, array $scope = []): void
{
    $ledgers = ($scope['ledger'] ?? null) !== null ? [(int) $scope['ledger']]
        : array_map('intval', array_column(db_all('SELECT DISTINCT COALESCE(ledger_user_id, 0) AS l FROM procedure_payments WHERE patient_id = ? AND cancelled_at IS NULL', [$patientId]), 'l'));
    foreach ($ledgers as $ledger) {
        $one = ['from' => $scope['from'] ?? null, 'ledger' => $ledger];
        [$where, $params] = proc_scope_sql($one, 'p', 'paid_on');
        $free = [];
        foreach (db_all('SELECT p.id, p.amount - COALESCE((SELECT SUM(i.amount) FROM procedure_payment_items i WHERE i.payment_id = p.id), 0) AS left_over FROM procedure_payments p WHERE p.patient_id = ? AND p.cancelled_at IS NULL' . $where . ' ORDER BY p.paid_on, p.id FOR UPDATE', array_merge([$patientId], $params)) as $r) {
            if ((int) $r['left_over'] > 0) {
                $free[] = ['id' => (int) $r['id'], 'left' => (int) $r['left_over']];
            }
        }
        if ($free === []) {
            continue;
        }
        foreach (array_reverse(patient_procedures($patientId, $one)) as $proc) {
            $owed = procedure_due($proc) - (int) $proc['paid'];
            while ($owed > 0 && $free !== []) {
                $take = min($owed, $free[0]['left']);
                db_run('INSERT INTO procedure_payment_items (payment_id, procedure_id, amount) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE amount = amount + VALUES(amount)', [$free[0]['id'], (int) $proc['id'], $take]);
                $owed -= $take;
                $free[0]['left'] -= $take;
                if ($free[0]['left'] === 0) {
                    array_shift($free);
                }
            }
        }
    }
}

/**
 * The ledger of what an account enters now: its own; the common one for the others; an
 * administrator chooses ($ask: „comun”, an account's id, or „medic”: the ledger of the doctor's
 * account, when that has its own).
 */
function proc_new_ledger(array $user, string $ask = 'comun', ?int $doctorId = null): ?int
{
    if (!is_admin($user)) {
        return (int) ($user['own_ledger'] ?? 0) === 1 ? (int) $user['id'] : null;
    }
    if ($ask === 'medic') {
        $id = $doctorId !== null ? db_value('SELECT id FROM users WHERE doctor_id = ? AND own_ledger = 1 AND active = 1 ORDER BY id LIMIT 1', [$doctorId]) : null;
        return $id !== null && $id !== false ? (int) $id : null;
    }
    return isset(ledger_users()[(int) $ask]) ? (int) $ask : null;
}

/**
 * „Registru separat” switched on for an account linked to a doctor: the doctor's procedures at
 * the account's clinics still in the common ledger, and the payments only on them, go to the
 * account's ledger. Returns how many procedures moved.
 */
function ledger_take_doctor_history(int $userId, int $doctorId, array $locationIds): int
{
    if ($locationIds === []) {
        return 0;
    }
    $in = implode(',', array_map('intval', $locationIds));
    $patients = array_map('intval', array_column(db_all("SELECT DISTINCT patient_id FROM procedures WHERE doctor_id = ? AND ledger_user_id IS NULL AND location_id IN ({$in})", [$doctorId]), 'patient_id'));
    $n = db_run("UPDATE procedures SET ledger_user_id = ? WHERE doctor_id = ? AND ledger_user_id IS NULL AND location_id IN ({$in})", [$userId, $doctorId]);
    db_run('UPDATE procedure_payments pp SET pp.ledger_user_id = ? WHERE pp.ledger_user_id IS NULL
        AND EXISTS (SELECT 1 FROM procedure_payment_items i JOIN procedures pr ON pr.id = i.procedure_id WHERE i.payment_id = pp.id AND pr.ledger_user_id = ?)
        AND NOT EXISTS (SELECT 1 FROM procedure_payment_items i JOIN procedures pr ON pr.id = i.procedure_id WHERE i.payment_id = pp.id AND (pr.ledger_user_id IS NULL OR pr.ledger_user_id <> ?))', [$userId, $userId, $userId]);
    // A payment of the common ledger that was on one of these procedures goes back to its ledger.
    foreach ($patients as $pid) {
        db_run('DELETE i FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id JOIN procedures pr ON pr.id = i.procedure_id
            WHERE pp.patient_id = ? AND COALESCE(pp.ledger_user_id, 0) <> COALESCE(pr.ledger_user_id, 0)', [$pid]);
        procedures_allocate($pid);
    }
    return $n;
}

/** A procedure's state, in words and colour: paid, partly paid, not paid, not done yet. */
function procedure_state_chip(array $p): string
{
    $due = procedure_due($p);
    [$label, $cls] = match (true) {
        (int) $p['done'] !== 1 => ['Neefectuată', 'border border-dashed border-linie-control text-discret'],
        $due === 0 && isset(PROC_INSURERS[(string) ($p['insurer'] ?? '')]) => ['Decontat ' . PROC_INSURERS[$p['insurer']], 'bg-menta-pal text-cerneala'],
        $due === 0 => ['Fără plată', 'bg-adancit text-discret'],
        (int) $p['paid'] >= $due => ['Achitată', 'bg-menta-pal text-cerneala'],
        (int) $p['paid'] > 0 => ['Achitată parțial', 'bg-portocaliu-pal text-portocaliu'],
        default => ['Neachitată', 'bg-carmin-pal text-carmin'],
    };
    return '<span class="' . e(cn('inline-flex items-center whitespace-nowrap rounded-chip px-2.5 py-0.5 text-mic font-medium', $cls)) . '">' . e($label) . '</span>';
}

/**
 * The prices approved at each clinic (Servicii și prețuri → „Preț aprobat în clinică”), in bani.
 *
 * @param list<int>|null $serviceIds null for all
 * @return array<int,array<int,int>> service id → clinic id → price
 */
function service_clinic_prices(?array $serviceIds = null): array
{
    if ($serviceIds === []) {
        return [];
    }
    $out = [];
    foreach (db_all('SELECT service_id, location_id, price FROM service_clinic_prices' . ($serviceIds !== null ? ' WHERE service_id IN (' . implode(',', array_map('intval', $serviceIds)) . ')' : '')) as $r) {
        $out[(int) $r['service_id']][(int) $r['location_id']] = (int) $r['price'];
    }
    return $out;
}

/**
 * The price list for the „Procedura” field: services grouped by their page, with the site price
 * and the price of each clinic (the form takes the one of the chosen clinic).
 */
function procedure_price_options(): array
{
    $out = [];
    $clinic = service_clinic_prices();
    foreach (db_all('SELECT s.id, s.name, s.price_min, s.lab_cost, s.insurer_amount, s.public_visible, c.name AS category, c.public_visible AS category_visible FROM services s JOIN categories c ON c.id = s.category_id ORDER BY c.sort_order, s.sort_order, s.id') as $s) {
        $out[$s['category']][(int) $s['id']] = ['name' => $s['name'], 'price' => $s['price_min'] !== null ? (int) $s['price_min'] : null, 'lab' => (int) ($s['lab_cost'] ?? 0), 'ins' => $s['insurer_amount'] !== null ? (int) $s['insurer_amount'] : null, 'clinics' => $clinic[(int) $s['id']] ?? [],
            'panel_only' => (int) $s['public_visible'] === 0 || (int) $s['category_visible'] === 0];
    }
    return $out;
}

/**
 * The lists kept only for the panel (Medoc, or a service like CAS whose prices are not on the site):
 * a service hidden on the site, or all of whose prices are. „Adaugă procedură” offers them at every
 * clinic, also at one with its own price list (Luduș).
 *
 * @param array<string,array<int,array>> $options procedure_price_options()
 * @return array<string,true> category name → true
 */
function procedure_panel_lists(array $options): array
{
    return array_map(static fn () => true, array_filter($options, static fn ($items) => $items !== [] && !in_array(false, array_column($items, 'panel_only'), true)));
}

/** Who pays a part of a procedure besides the patient. */
const PROC_INSURERS = ['cas' => 'CAS', 'medoc' => 'Medoc'];

/**
 * What CAS / Medoc settles for a service of their list, as written in Servicii și prețuri (the
 * list price is then what the patient pays). Not written yet (the earlier way): CAS settles the
 * list price and the patient pays nothing; Medoc's contract list has what the patient pays, so
 * Medoc's part is 0 until written.
 */
function service_insurer_amount(array $service, string $insurer): int
{
    if (($service['insurer_amount'] ?? null) !== null) {
        return (int) $service['insurer_amount'];
    }
    return $insurer === 'medoc' ? 0 : (int) ($service['price_min'] ?? 0);
}

/**
 * A service of the CAS / Medoc lists: [what the patient pays, what CAS / Medoc settles], in bani.
 * The patient's part not written in the list (a CAS row with only CAS's amount, as at first): null,
 * to be written at the procedure (a proteză CAS: 655 CAS, the patient 1.145, not 0).
 *
 * @return array{0:?int,1:int}
 */
function service_insurer_split(array $service, string $insurer): array
{
    $theirs = service_insurer_amount($service, $insurer);
    if (($service['insurer_amount'] ?? null) === null && $insurer !== 'medoc') {
        return [null, $theirs];
    }
    return [$service['price_min'] !== null ? (int) $service['price_min'] : null, $theirs];
}

/**
 * The lists of services paid by CAS or Medoc: category name → 'cas' / 'medoc'. CAS: the services
 * marked CAS in Încasări medici (or named so); Medoc: the Medoc list (or marked Medoc there).
 *
 * @return array<string,string>
 */
function insurer_categories(): array
{
    $groups = function_exists('payout_settings') ? payout_settings()['groups'] : [];
    $out = [];
    foreach (db_all('SELECT id, slug, name FROM categories') as $c) {
        if ($c['slug'] === 'servicii-medoc' || stripos((string) $c['name'], 'medoc') !== false) {
            $out[(string) $c['name']] = 'medoc';
        } elseif (in_array($groups[(int) $c['id']] ?? null, ['cas', 'medoc'], true)) {
            $out[(string) $c['name']] = $groups[(int) $c['id']];
        }
    }
    return $out;
}

/**
 * The clinics' own price lists (Servicii și prețuri → „Lista de prețuri a clinicii”), the active
 * services by name. A clinic with a list gets it at „Adaugă procedură” instead of the site's.
 *
 * @return array<int,array<int,array{name:string,price:?int}>> clinic id → service id → service
 */
function clinic_service_lists(): array
{
    $out = [];
    foreach (db_all('SELECT id, location_id, name, price, lab_cost FROM clinic_services WHERE active = 1 ORDER BY name, id') as $r) {
        $out[(int) $r['location_id']][(int) $r['id']] = ['name' => $r['name'], 'price' => $r['price'] !== null ? (int) $r['price'] : null, 'lab' => (int) ($r['lab_cost'] ?? 0)];
    }
    return $out;
}

// ── Treatment plans → procedures ───────────────────────────────────────────────────────────

/** The plan's lines already in the patient's procedures: plan item id → procedure (with what was paid). */
function plan_item_procedures(int $planId): array
{
    $out = [];
    foreach (db_all('SELECT p.*, COALESCE((SELECT SUM(i.amount) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = p.id AND pp.cancelled_at IS NULL), 0) AS paid
        FROM procedures p JOIN treatment_plan_items t ON t.id = p.plan_item_id WHERE t.plan_id = ?', [$planId]) as $r) {
        $out[(int) $r['plan_item_id']] = $r;
    }
    return $out;
}

/**
 * „Activați planul”: every line of the plan not cancelled and not yet in the procedures goes there,
 * not done (or done, if marked so in the plan), with its doctor, tooth, price and discount (the
 * plan's own discount shared over the lines by their value). A plan still a draft or presented
 * becomes accepted. Call inside a transaction. Returns how many procedures were added.
 */
function plan_activate(array $plan, array $user, int $locationId): int
{
    $items = array_values(array_filter(plan_items((int) $plan['id']), static fn ($i) => $i['status'] !== 'anulat'));
    $moved = plan_item_procedures((int) $plan['id']);
    $net = static fn (array $i) => max(0, (int) $i['quantity'] * (int) $i['unit_price'] - (int) $i['discount']);
    $all = array_sum(array_map($net, $items));
    $planDiscount = min((int) $plan['discount'], $all);
    $n = 0;
    foreach ($items as $i) {
        if (isset($moved[(int) $i['id']])) {
            continue;
        }
        $gross = (int) $i['quantity'] * (int) $i['unit_price'];
        $share = $all > 0 ? (int) round($planDiscount * $net($i) / $all) : 0;
        $doc = $i['doctor_id'] !== null ? (int) $i['doctor_id'] : ($plan['doctor_id'] !== null ? (int) $plan['doctor_id'] : null);
        $done = $i['status'] === 'efectuat';
        db_insert('procedures', [
            'patient_id' => (int) $plan['patient_id'], 'location_id' => $locationId, 'doctor_id' => $doc,
            'service_id' => $i['service_id'] !== null ? (int) $i['service_id'] : null,
            'performed_on' => $done && $i['performed_at'] ? substr((string) $i['performed_at'], 0, 10) : date('Y-m-d'),
            'tooth' => $i['tooth'] !== null ? (string) $i['tooth'] : null,
            'name' => mb_substr($i['description'] . ((int) $i['quantity'] > 1 ? ' × ' . (int) $i['quantity'] : ''), 0, 255),
            'price' => $gross, 'discount' => min($gross, (int) $i['discount'] + $share), 'done' => $done ? 1 : 0,
            'lab_cost' => (int) ($i['lab_cost'] ?? 0), 'lab_id' => isset($i['lab_id']) ? (int) $i['lab_id'] : null,
            'insurer' => isset(PROC_INSURERS[(string) ($i['insurer'] ?? '')]) ? $i['insurer'] : null, 'insurer_amount' => isset(PROC_INSURERS[(string) ($i['insurer'] ?? '')]) ? (int) $i['insurer_amount'] : 0,
            'notes' => mb_substr('Din planul „' . $plan['title'] . '”', 0, 500), 'source' => 'plan', 'plan_item_id' => (int) $i['id'],
            'ledger_user_id' => proc_new_ledger($user, 'medic', $doc), 'created_by' => (int) $user['id'], 'created_at' => now_sql(), 'updated_at' => now_sql(),
        ]);
        $n++;
    }
    $row = ['activated_at' => $plan['activated_at'] ?? now_sql(), 'updated_at' => now_sql()];
    if (in_array($plan['status'], ['ciorna', 'prezentat'], true)) {
        $row += ['status' => 'acceptat', 'accepted_at' => now_sql()];
        db_run("UPDATE treatment_plan_items SET status = 'acceptat' WHERE plan_id = ? AND status = 'propus'", [(int) $plan['id']]);
    }
    db_update('treatment_plans', $row, 'id = :id', ['id' => (int) $plan['id']]);
    plan_refresh_status((int) $plan['id']);
    procedures_allocate((int) $plan['patient_id']);
    return $n;
}

/** A plan with work done is „în curs”; with all of it done, „finalizat”. */
function plan_refresh_status(int $planId): void
{
    $plan = db_one('SELECT * FROM treatment_plans WHERE id = ?', [$planId]);
    if ($plan === null || !in_array($plan['status'], ['acceptat', 'in-curs', 'finalizat'], true)) {
        return;
    }
    $items = array_filter(plan_items($planId), static fn ($i) => $i['status'] !== 'anulat');
    $done = count(array_filter($items, static fn ($i) => $i['status'] === 'efectuat'));
    $to = match (true) {
        $items !== [] && $done === count($items) => 'finalizat',
        $done > 0 => 'in-curs',
        default => $plan['status'] === 'finalizat' ? 'in-curs' : $plan['status'],
    };
    if ($to !== $plan['status']) {
        db_update('treatment_plans', ['status' => $to, 'finished_at' => $to === 'finalizat' ? now_sql() : null, 'updated_at' => now_sql()], 'id = :id', ['id' => $planId]);
    }
}

/** A procedure from a plan marked done or not done: its plan line follows. */
function plan_item_follow_procedure(int $procedureId): void
{
    $p = db_one('SELECT * FROM procedures WHERE id = ?', [$procedureId]);
    if ($p === null || $p['plan_item_id'] === null) {
        return;
    }
    $item = db_one('SELECT * FROM treatment_plan_items WHERE id = ?', [(int) $p['plan_item_id']]);
    if ($item === null || $item['status'] === 'anulat') {
        return;
    }
    if ((int) $p['done'] === 1 && $item['status'] !== 'efectuat') {
        db_update('treatment_plan_items', ['status' => 'efectuat', 'performed_at' => $p['performed_on'] . ' ' . date('H:i:s'), 'performed_by' => $p['doctor_id']], 'id = :id', ['id' => (int) $item['id']]);
    } elseif ((int) $p['done'] !== 1 && $item['status'] === 'efectuat') {
        db_update('treatment_plan_items', ['status' => 'acceptat', 'performed_at' => null, 'performed_by' => null], 'id = :id', ['id' => (int) $item['id']]);
    }
    plan_refresh_status((int) $item['plan_id']);
}
