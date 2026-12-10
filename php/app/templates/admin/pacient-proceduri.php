<?php
/**
 * /admin/pacienti/{id}/proceduri: the procedures done for the patient and what was paid for them
 * (as in QDental): the totals (to pay, paid, left, advance), „Adaugă procedură” for the doctor,
 * the list with the state of each one, the payments and „Încasare” for reception.
 */
declare(strict_types=1);

$p = patient_or_404($param, $user);
$pid = (int) $p['id'];
$writable = $p['anonymized_at'] === null;
$canPay = can('procedures.pay', $user) && $writable;
$names = admin_clinic_names();
$allowed = array_values(array_filter(allowed_location_ids($user), static fn ($l) => isset($names[$l])));
$doctors = array_column(db_all('SELECT id, public_name FROM doctors ORDER BY sort_order, id'), 'public_name', 'id');
$errors = [];
$back = "/admin/pacienti/{$pid}/proceduri";
$today = date('Y-m-d');
$v = [
    'performed_on' => preg_match('/^\d{4}-\d{2}-\d{2}$/', query('data')) ? query('data') : $today,
    'doctor_id' => (string) (admin_int(query('medic')) ?? ($user['doctor_id'] ?? null) ?? ($p['primary_doctor_id'] ?? '')),
    'location_id' => (string) (admin_int(query('clinica')) ?? current_clinic_id($user) ?? ($p['preferred_location_id'] ?? ($allowed[0] ?? ''))),
    'service_id' => '', 'name' => '', 'tooth' => '', 'price' => '', 'discount' => '', 'insurer' => '', 'insurer_amount' => '', 'lab' => '', 'lab_id' => '', 'lab_new' => '', 'done' => '1', 'notes' => '',
    'appointment_id' => (string) (admin_int(query('programare')) ?? ''),
];
// An account that starts from zero („Luduș 2”) sees and changes only what is since its day; an
// account with its own ledger only what it entered; the others the common ledger; the
// administrators all (or one ledger, ?registru=).
$hist = history_from($user);
$scope = proc_scope($user, query('registru'));
$ledgers = ledger_users();
$inScope = static fn (array $r) => ($scope['ledger'] === null || (int) ($r['ledger_user_id'] ?? 0) === $scope['ledger']) && ($hist === null || $r['performed_on'] >= $hist);
// Who may change or delete a procedure: an administrator, or whoever added it, the same week.
$mayEdit = static fn (array $r) => $writable && $inScope($r) && (is_admin($user) || ((int) $r['created_by'] === (int) $user['id'] && strtotime($r['created_at']) > time() - 7 * 86400));

if (is_post() && $writable) {
    csrf_check();
    $op = post('op');
    if ($op === 'adauga' || $op === 'modifica') {
        foreach (array_keys($v) as $k) {
            $v[$k] = post($k);
        }
        $v['done'] = post('done') === '1' ? '1' : '0';
        $edit = null;
        if ($op === 'modifica') {
            $edit = db_one('SELECT * FROM procedures WHERE id = ? AND patient_id = ?', [(int) post('id'), $pid]);
            if ($edit === null || !$mayEdit($edit)) {
                flash('Procedura nu mai poate fi modificată.', 'eroare');
                redirect($back);
            }
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $v['performed_on']);
        if ($date === false || $v['performed_on'] > $today || ($hist !== null && $v['performed_on'] < $hist)) {
            $errors['performed_on'] = 'Alegeți ziua în care s-a făcut procedura (nu în viitor).';
        }
        // „c12”: a service of the clinic's own list (Luduș), with its name and price.
        $service = null;
        if (preg_match('/^c(\d+)$/', $v['service_id'], $cm)) {
            $cs = db_one('SELECT * FROM clinic_services WHERE id = ?', [(int) $cm[1]]);
            $service = $cs !== null ? ['id' => null, 'name' => $cs['name'], 'price_min' => $cs['price'], 'lab_cost' => $cs['lab_cost']] : null;
        } elseif ($v['service_id'] !== '') {
            $service = db_one('SELECT * FROM services WHERE id = ?', [(int) $v['service_id']]);
        }
        $name = trim($v['name']) !== '' ? trim($v['name']) : (string) ($service['name'] ?? '');
        if ($name === '') {
            $errors['service_id'] = 'Alegeți procedura din listă sau scrieți-o.';
        }
        $doc = admin_int($v['doctor_id']);
        if ($doc !== null && !isset($doctors[$doc])) {
            $doc = null;
        }
        // A new procedure always has its doctor: the one chosen, else the appointment's, else the
        // doctor's own account; none of these → the doctor must be chosen.
        if ($doc === null && $op === 'adauga') {
            $fromAppt = admin_int($v['appointment_id']) !== null ? admin_int((string) db_value('SELECT doctor_id FROM appointments WHERE id = ? AND patient_id = ?', [admin_int($v['appointment_id']), $pid])) : null;
            $doc = $fromAppt ?? admin_int((string) ($user['doctor_id'] ?? ''));
            $doc = $doc !== null && isset($doctors[$doc]) ? $doc : null;
            if ($doc === null) {
                $errors['doctor_id'] = 'Alegeți medicul care a făcut procedura.';
            } else {
                $v['doctor_id'] = (string) $doc;
            }
        }
        $loc = admin_int($v['location_id']);
        if ($loc === null || !in_array($loc, $allowed, true)) {
            $errors['location_id'] = 'Alegeți clinica.';
        }
        // CAS / Medoc: a service of their list, with the price left empty, is all theirs (the
        // patient pays nothing on top, unless written in „Prețul”).
        $insurerCats = insurer_categories();
        $serviceInsurer = $service && isset($service['category_id']) ? ($insurerCats[(string) db_value('SELECT name FROM categories WHERE id = ?', [(int) $service['category_id']])] ?? null) : null;
        if ($v['insurer'] === '' && $serviceInsurer !== null && trim($v['price']) === '' && trim($v['insurer_amount']) === '') {
            [$patientPart, $insurerPart] = service_insurer_split($service, $serviceInsurer);
            $v['insurer'] = $serviceInsurer;
            $v['insurer_amount'] = $insurerPart > 0 ? lei_input($insurerPart) : '';
            $v['price'] = $patientPart !== null ? lei_input($patientPart) : '';
        }
        $insurer = isset(PROC_INSURERS[$v['insurer']]) ? $v['insurer'] : null;
        try {
            $price = parse_lei($v['price']) ?? ($service && $service['price_min'] !== null ? (int) $service['price_min'] : null);
            // Left empty on a new procedure: the service's usual laboratory cost (Servicii și prețuri).
            $lab = parse_lei($v['lab']) ?? ($op === 'adauga' ? (int) ($service['lab_cost'] ?? 0) : 0);
        } catch (InvalidArgumentException $e) {
            $errors['price'] = $e->getMessage();
            $price = $lab = 0;
        }
        try {
            $insurerAmount = $insurer !== null ? parse_lei($v['insurer_amount']) : 0;
        } catch (InvalidArgumentException $e) {
            $insurerAmount = null;
        }
        if ($insurer !== null && ($insurerAmount === null || $insurerAmount <= 0)) {
            $errors['insurer_amount'] = 'Scrieți cât decontează ' . PROC_INSURERS[$insurer] . ' pentru procedură.';
        }
        if ($price === null) {
            $errors['price'] = 'Scrieți prețul (0 pentru o procedură fără plată).';
        }
        // Decontată: what the patient pays on top is written (0 if nothing), never taken as 0 by itself.
        if ($insurer !== null && trim($v['price']) === '') {
            $errors['price'] = 'Scrieți cât plătește pacientul în plus față de ' . PROC_INSURERS[$insurer] . ' (0 dacă nimic).';
        }
        // A work with laboratory costs in the price list (Polident 250, Restore 450…): the laboratory
        // must be chosen, and its cost comes from the list (on a change, only if the laboratory changed).
        $labList = $service && ($service['id'] ?? null) !== null ? (service_lab_prices([(int) $service['id']])[(int) $service['id']] ?? []) : [];
        $pick = admin_int($v['lab_id']);
        $sameWork = $edit !== null && (int) ($edit['service_id'] ?? 0) === (int) ($service['id'] ?? -1);
        // An older procedure of the same work, written without a laboratory: it stays as it was.
        if ($labList !== [] && !($sameWork && $pick === null && empty($edit['lab_id']))) {
            if ($pick === null || !isset($labList[$pick])) {
                $errors['lab_id'] = 'Alegeți laboratorul: ' . implode(', ', array_map(static fn ($l) => labs_list()[$l] ?? '', array_keys($labList))) . '.';
            } elseif (!$sameWork || (int) ($edit['lab_id'] ?? 0) !== $pick) {
                $lab = $labList[$pick];
            }
            $v['lab_new'] = '';
        }
        $pct = str_replace(',', '.', trim($v['discount']));
        if ($pct !== '' && (!is_numeric($pct) || (float) $pct < 0 || (float) $pct > 100)) {
            $errors['discount'] = 'Reducerea este între 0 și 100%.';
        }
        // Several teeth („13, 14, 15”): one line for each, each at the price above.
        $teeth = array_values(array_filter(preg_split('/[\s,;]+/', trim($v['tooth'])) ?: [], static fn ($t) => $t !== ''));
        if (count($teeth) > 16) {
            $errors['tooth'] = 'Cel mult 16 dinți odată.';
        }
        if ($errors === []) {
            $row = [
                'location_id' => $loc, 'doctor_id' => $doc, 'service_id' => $service && $service['id'] !== null ? (int) $service['id'] : null,
                'performed_on' => $v['performed_on'], 'name' => mb_substr($name, 0, 255),
                'price' => (int) $price, 'discount' => (int) round((int) $price * ((float) ($pct ?: 0)) / 100),
                'insurer' => $insurer, 'insurer_amount' => $insurer !== null ? (int) $insurerAmount : 0,
                'lab_cost' => (int) $lab, 'lab_id' => lab_resolve($v['lab_id'], $v['lab_new']), 'done' => (int) $v['done'], 'notes' => mb_substr(trim($v['notes']), 0, 500) ?: null,
                'updated_at' => now_sql(),
            ];
            $ledger = proc_new_ledger($user, post('ledger') ?: 'medic', $doc);
            db_tx(static function () use ($op, $edit, $row, $teeth, $pid, $user, $v, $scope, $ledger): void {
                if ($op === 'modifica') {
                    db_update('procedures', $row + ['tooth' => $teeth !== [] ? mb_substr(implode(', ', $teeth), 0, 40) : null], 'id = :id', ['id' => (int) $edit['id']]);
                    // A lower price: what was paid over it goes back to the advance.
                    db_run('DELETE FROM procedure_payment_items WHERE procedure_id = ?', [(int) $edit['id']]);
                    plan_item_follow_procedure((int) $edit['id']);
                } else {
                    foreach ($teeth !== [] ? $teeth : [null] as $t) {
                        db_insert('procedures', $row + [
                            'patient_id' => $pid, 'tooth' => $t !== null ? mb_substr($t, 0, 40) : null,
                            'appointment_id' => admin_int($v['appointment_id']), 'source' => 'panou', 'ledger_user_id' => $ledger,
                            'created_by' => (int) $user['id'], 'created_at' => now_sql(),
                        ]);
                    }
                }
                procedures_allocate($pid, $scope);
            });
            $n = max(1, count($teeth));
            audit($op === 'modifica' ? 'procedura-modificata' : 'procedura', $name . ($teeth !== [] ? ' · ' . implode(', ', $teeth) : '') . ' · ' . lei((int) $price - $row['discount']) . ($insurer !== null ? ' + ' . PROC_INSURERS[$insurer] . ' ' . lei($row['insurer_amount']) : '') . ($n > 1 ? " × {$n}" : ''), null, $pid);
            flash($op === 'modifica' ? 'Procedura a fost modificată.' : ($n > 1 ? "Au fost adăugate {$n} proceduri." : 'Procedura a fost adăugată.'));
            // The form stays open for the next procedure, with the same doctor, day, clinic (and appointment).
            redirect($op === 'modifica' ? $back : admin_url($back, ['adauga' => 1, 'medic' => $doc, 'data' => $v['performed_on'], 'clinica' => $loc, 'programare' => admin_int($v['appointment_id'])]) . '#adauga');
        }
    } elseif ($op === 'stare') {
        // „Schimbați” next to a procedure: done / not done, or its rest paid now, on it.
        $r = db_one('SELECT * FROM procedures WHERE id = ? AND patient_id = ?', [(int) post('id'), $pid]);
        $what = post('actiune');
        if ($r !== null && $inScope($r)) {
            $paidOn = (int) db_value('SELECT COALESCE(SUM(i.amount), 0) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = ? AND pp.cancelled_at IS NULL', [(int) $r['id']]);
            $rest = max(0, procedure_due(['done' => 1] + $r) - $paidOn);
            $method = isset(PROC_PAY_METHODS[post('pay_method')]) && post('pay_method') !== 'qdental' ? post('pay_method') : 'numerar';
            if (in_array($what, ['efectuata', 'neefectuata'], true) && can('procedures', $user) && ($what === 'efectuata' || $paidOn === 0)) {
                db_tx(static function () use ($r, $what, $pid, $scope): void {
                    // A work of a treatment plan is done today (it was put in the file when the plan began).
                    $day = $what === 'efectuata' && $r['plan_item_id'] !== null && (int) $r['done'] !== 1 ? ['performed_on' => date('Y-m-d')] : [];
                    db_update('procedures', ['done' => $what === 'efectuata' ? 1 : 0, 'updated_at' => now_sql()] + $day, 'id = :id', ['id' => (int) $r['id']]);
                    plan_item_follow_procedure((int) $r['id']);
                    procedures_allocate($pid, $scope);
                });
                audit('procedura-stare', $r['name'] . ': ' . ($what === 'efectuata' ? 'efectuată' : 'neefectuată'), null, $pid);
                flash($what === 'efectuata' ? 'Procedura e marcată efectuată.' : 'Procedura e marcată neefectuată (nu se mai plătește până o efectuați).');
            } elseif ($what === 'achita' && $canPay && (int) $r['done'] === 1 && $rest > 0 && ($hist === null || $today >= $hist)) {
                // The whole rest, or a part of it (100 lei now of a root canal treatment).
                try {
                    $part = post('suma') !== '' ? parse_lei(post('suma')) : $rest;
                } catch (InvalidArgumentException $e) {
                    $part = null;
                }
                if ($part === null || $part <= 0 || $part > $rest) {
                    flash('Scrieți o sumă între 0 și ' . lei($rest) . ' (cât mai are de plată procedura).', 'eroare');
                    redirect($back . '#proc-' . (int) $r['id']);
                }
                $rest = $part;
                $loc = $r['location_id'] !== null && in_array((int) $r['location_id'], $allowed, true) ? (int) $r['location_id'] : ($allowed[0] ?? null);
                db_tx(static function () use ($r, $rest, $method, $loc, $pid, $user, $today): void {
                    $payId = db_insert('procedure_payments', [
                        'patient_id' => $pid, 'location_id' => $loc, 'amount' => $rest, 'paid_on' => $today, 'method' => $method,
                        'notes' => mb_substr('Pentru: ' . $r['name'], 0, 255), 'received_by' => (int) $user['id'],
                        // The payment goes to the procedure's ledger (an account with its own sees only that).
                        'ledger_user_id' => $r['ledger_user_id'] !== null ? (int) $r['ledger_user_id'] : null, 'created_at' => now_sql(),
                    ]);
                    db_run('INSERT INTO procedure_payment_items (payment_id, procedure_id, amount) VALUES (?, ?, ?)', [$payId, (int) $r['id'], $rest]);
                });
                audit('plata-proceduri', lei($rest) . ', ' . PROC_PAY_METHODS[$method] . ' · ' . $r['name'], null, $pid);
                flash('Plata de ' . lei($rest) . ' (' . mb_strtolower(PROC_PAY_METHODS[$method]) . ') a fost înregistrată pentru „' . $r['name'] . '”.');
            }
        }
        redirect($back . '#proc-' . (int) post('id'));
    } elseif ($op === 'sterge') {
        $r = db_one('SELECT * FROM procedures WHERE id = ? AND patient_id = ?', [(int) post('id'), $pid]);
        if ($r !== null && $mayEdit($r)) {
            db_tx(static function () use ($r, $pid, $scope): void {
                db_run('DELETE FROM procedures WHERE id = ?', [(int) $r['id']]);
                procedures_allocate($pid, $scope);
            });
            audit('procedura-stearsa', $r['name'] . ' · ' . format_date($r['performed_on']), null, $pid);
            flash('Procedura a fost ștearsă. Ce se plătise pentru ea a rămas ca avans.');
        }
        redirect($back);
    } elseif ($op === 'plata' && $canPay) {
        try {
            $amount = parse_lei(post('amount'));
        } catch (InvalidArgumentException $e) {
            $amount = null;
        }
        $method = isset(PROC_PAY_METHODS[post('pay_method')]) && post('pay_method') !== 'qdental' ? post('pay_method') : '';
        $paidOn = DateTimeImmutable::createFromFormat('!Y-m-d', post('paid_on'));
        $loc = admin_int(post('pay_location'));
        if ($amount === null || $amount <= 0) {
            $errors['amount'] = 'Scrieți suma încasată.';
        }
        if ($method === '') {
            $errors['pay_method'] = 'Alegeți cum a plătit.';
        }
        if ($paidOn === false || post('paid_on') > $today || ($hist !== null && post('paid_on') < $hist)) {
            $errors['paid_on'] = 'Alegeți ziua plății (nu în viitor).';
        }
        if ($loc === null || !in_array($loc, $allowed, true)) {
            $errors['pay_location'] = 'Alegeți clinica.';
        }
        // „Pentru procedura”: the payment goes on it (up to its rest); what is over goes on the oldest.
        $target = null;
        $targetRest = 0;
        if (admin_int(post('procedura')) !== null) {
            $target = db_one('SELECT * FROM procedures WHERE id = ? AND patient_id = ?', [admin_int(post('procedura')), $pid]);
            if ($target !== null) {
                $targetRest = procedure_due($target) - (int) db_value('SELECT COALESCE(SUM(i.amount), 0) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = ? AND pp.cancelled_at IS NULL', [(int) $target['id']]);
            }
            if ($target === null || !$inScope($target) || (int) $target['done'] !== 1 || $targetRest <= 0) {
                $errors['procedura'] = 'Procedura aleasă nu mai are nimic de plată. Alegeți alta.';
            }
        }
        if ($errors === []) {
            // On a procedure: in its ledger (as „Încasați” in its row).
            $ledger = $target !== null ? ($target['ledger_user_id'] !== null ? (int) $target['ledger_user_id'] : null) : proc_new_ledger($user, post('pay_ledger') ?: 'comun');
            db_tx(static function () use ($pid, $loc, $amount, $method, $user, $scope, $ledger, $target, $targetRest): void {
                $payId = db_insert('procedure_payments', [
                    'patient_id' => $pid, 'location_id' => $loc, 'amount' => $amount, 'paid_on' => post('paid_on'), 'method' => $method,
                    'reference' => mb_substr(trim(post('reference')), 0, 60) ?: null, 'notes' => mb_substr(trim(post('pay_notes')), 0, 255) ?: ($target !== null ? mb_substr('Pentru: ' . $target['name'], 0, 255) : null),
                    'received_by' => (int) $user['id'], 'ledger_user_id' => $ledger, 'created_at' => now_sql(),
                ]);
                if ($target !== null) {
                    db_run('INSERT INTO procedure_payment_items (payment_id, procedure_id, amount) VALUES (?, ?, ?)', [$payId, (int) $target['id'], min($amount, $targetRest)]);
                }
                procedures_allocate($pid, $scope);
            });
            audit('plata-proceduri', lei($amount) . ', ' . PROC_PAY_METHODS[$method] . ($target !== null ? ' · ' . $target['name'] : ''), null, $pid);
            flash('Plata de ' . lei($amount) . ' a fost înregistrată' . ($target !== null ? ' pentru „' . $target['name'] . '”' . ($amount > $targetRest ? '; ce a fost peste (' . lei($amount - $targetRest) . ') s-a trecut pe celelalte proceduri neachitate, de la cea mai veche' : '') : '') . '.');
            redirect($back . '#plati');
        }
    } elseif ($op === 'anuleaza-plata' && is_admin($user)) {
        $pay = db_one('SELECT * FROM procedure_payments WHERE id = ? AND patient_id = ? AND cancelled_at IS NULL', [(int) post('id'), $pid]);
        if ($pay !== null) {
            db_tx(static function () use ($pay, $pid, $user): void {
                db_update('procedure_payments', ['cancelled_at' => now_sql(), 'cancelled_by' => (int) $user['id']], 'id = :id', ['id' => (int) $pay['id']]);
                db_run('DELETE FROM procedure_payment_items WHERE payment_id = ?', [(int) $pay['id']]);
                procedures_allocate($pid);
            });
            audit('plata-proceduri-anulata', lei((int) $pay['amount']) . ' din ' . format_date($pay['paid_on']), null, $pid);
            flash('Plata a fost anulată.');
        }
        redirect($back . '#plati');
    }
}

$rows = patient_procedures($pid, $scope);
$sum = procedures_summary($pid, $scope);
[$payWhere, $payParams] = proc_scope_sql($scope, 'pp', 'paid_on');
$payments = db_all('SELECT pp.*, u.name AS who FROM procedure_payments pp LEFT JOIN users u ON u.id = pp.received_by WHERE pp.patient_id = ?' . $payWhere . ' ORDER BY pp.paid_on DESC, pp.id DESC', array_merge([$pid], $payParams));
// The ledger of a row, for the administrators (who see them all).
$ledgerTag = static fn (array $r): string => is_admin($user) && (int) ($r['ledger_user_id'] ?? 0) > 0
    ? '<span class="mt-1 flex w-fit whitespace-nowrap rounded-chip border border-linie-control px-2 text-mic text-discret">' . e(ledger_label((int) $r['ledger_user_id'])) . '</span>' : '';
$err = static fn (string $k): ?string => $errors[$k] ?? null;

// ── The totals ──
$tile = static fn (string $label, int $value, string $cls = '') => '<div class="' . e(cn('rounded-panou border border-linie bg-suprafata p-4', $cls)) . '"><p class="text-mic text-discret">' . e($label) . '</p><p class="mt-1 font-display text-[1.75rem] leading-tight cifre">' . e(lei($value)) . '</p></div>';
$tiles = '<div class="mb-8 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">'
    . $tile('Total de plată', $sum['total'])
    . $tile('Achitat', $sum['paid'], 'border-actiune/40')
    . $tile('Rămas de plată', $sum['rest'], $sum['rest'] > 0 ? 'border-carmin bg-carmin-pal' : '')
    . $tile('Avans (plătit înainte)', $sum['advance'])
    . '</div>';
// The works not done yet (a treatment plan begun): what they will cost, and the advance kept for them.
$pending = array_filter(patient_procedures($pid, $scope), static fn ($r) => (int) $r['done'] !== 1);
if ($pending !== []) {
    $pendingValue = array_sum(array_map(static fn ($r) => procedure_due(['done' => 1] + $r), $pending));
    $tiles .= '<p class="-mt-4 mb-8 rounded-panou border border-linie bg-suprafata p-4 text-corp">' . admin_icon('clipboard-list', 18, 'mr-1 inline align-[-3px] text-discret')
        . 'De efectuat: <strong>' . e(count_ro(count($pending), 'o lucrare', 'lucrări')) . '</strong>, în valoare de <strong class="cifre">' . e(lei($pendingValue)) . '</strong>'
        . ($sum['advance'] > 0 ? '; avansul de <strong class="cifre">' . e(lei($sum['advance'])) . '</strong> se trece singur pe ele, pe măsură ce se efectuează' : '') . '.</p>';
}

// ── „Adaugă procedură” ──
$priceList = procedure_price_options();
// Each option has the site price and the price approved at each clinic; the form takes the price
// of the clinic chosen below (admin.js), and the list shows the one of the usual clinic.
$priceClinic = (int) $v['location_id'];
// A clinic with its own price list (Luduș) gets it instead of the site's: its options carry
// data-clinica, and admin.js shows those of the clinic chosen below.
$clinicLists = array_intersect_key(clinic_service_lists(), array_flip($allowed));
// Medoc and the like (not on the site): offered at every clinic, also next to Luduș's own list.
$panelLists = procedure_panel_lists($priceList);
$insurerCats = insurer_categories();
$labPrices = service_lab_prices();
$opts = static function (string $selected) use ($priceList, $priceClinic, $clinicLists, $names, $panelLists, $insurerCats, $labPrices): string {
    $out = '<option value="">Alegeți din lista de prețuri…</option>';
    foreach ($clinicLists as $lid => $items) {
        $out .= '<optgroup label="' . e('Lista ' . ($names[$lid] ?? '')) . '" data-clinica="' . (int) $lid . '">';
        foreach ($items as $cid => $c) {
            $out .= '<option value="c' . $cid . '" data-clinica="' . (int) $lid . '" data-pret="' . e($c['price'] !== null ? lei_input($c['price']) : '') . '"' . ($c['lab'] > 0 ? ' data-lab="' . e(lei_input($c['lab'])) . '"' : '') . ("c{$cid}" === $selected ? ' selected' : '') . '>'
                . e($c['name'] . ($c['price'] !== null ? ' · ' . lei($c['price']) : '')) . '</option>';
        }
        $out .= '</optgroup>';
    }
    foreach ($priceList as $cat => $items) {
        $out .= '<optgroup label="' . e($cat . (isset($panelLists[$cat]) ? ' (prețuri doar în panou)' : '')) . '"' . (isset($panelLists[$cat]) ? ' data-mereu' : '') . '>';
        foreach ($items as $sid => $s) {
            $shown = $s['clinics'][$priceClinic] ?? $s['price'];
            // CAS / Medoc with the patient's price and theirs (data-decont-lista; Medoc's contract
            // list is the patient's price, Medoc's part to be written).
            // A CAS row with only CAS's amount: the patient's part to be written (data-pret empty).
            $split = isset($insurerCats[$cat]);
            $onlyTheirs = $split && $s['ins'] === null && $insurerCats[$cat] === 'cas';
            $theirs = $split ? (int) ($onlyTheirs ? ($s['price'] ?? 0) : ($s['ins'] ?? 0)) : 0;
            $patientPrice = $onlyTheirs ? null : $s['price'];
            $shown = $onlyTheirs ? null : $shown;
            $out .= '<option value="' . $sid . '" data-pret="' . e($patientPrice !== null ? lei_input($patientPrice) : '') . '"' . ($s['lab'] > 0 ? ' data-lab="' . e(lei_input($s['lab'])) . '"' : '') . (isset($insurerCats[$cat]) ? ' data-decont="' . $insurerCats[$cat] . '"' : '') . ($split ? ' data-decont-lista="' . e($theirs > 0 ? lei_input($theirs) : '') . '"' : '') . lab_prices_attr($labPrices[(int) $sid] ?? [])
                . implode('', array_map(static fn ($lid, $pr) => ' data-pret-' . (int) $lid . '="' . e(lei_input((int) $pr)) . '"', array_keys($s['clinics']), $s['clinics']))
                . ((string) $sid === $selected ? ' selected' : '') . '>' . e($s['name'] . ($split ? ' · pacientul ' . ($shown !== null ? lei((int) $shown) : 'de scris') . ($theirs > 0 ? ' + ' . PROC_INSURERS[$insurerCats[$cat]] . ' ' . lei($theirs) : '') : ($shown !== null ? ' · ' . lei((int) $shown) : ''))) . '</option>';
        }
        $out .= '</optgroup>';
    }
    return $out;
};
$docOptions = ['' => '—'] + array_map('strval', $doctors);
$locOptions = [];
foreach ($allowed as $l) {
    $locOptions[(string) $l] = $names[$l];
}
// „Adaugă procedură”: the tooth chart. A click puts the tooth in „Dintele (dinții)”, another click
// takes it out (admin.js); the doctors also see on it what the odontogram notes.
$findings = [];
if (can('medical', $user)) {
    foreach (db_all('SELECT tooth, kind, surfaces FROM tooth_conditions WHERE patient_id = ? AND resolved_at IS NULL', [$pid]) as $c) {
        $findings[(int) $c['tooth']][] = $c;
    }
}
$age = !empty($p['birth_date']) ? (new DateTimeImmutable($p['birth_date']))->diff(new DateTimeImmutable())->y : null;
$milk = query('temporari') !== '' ? query('temporari') === '1' : (array_filter(array_keys($findings), static fn ($t) => intdiv($t, 10) >= 5) !== [] || ($age !== null && $age < 13));
$toothChart = '<div class="flex flex-col gap-2"><div class="flex flex-wrap items-baseline justify-between gap-2"><p class="text-control font-medium">Alegeți dinții pe odontogramă</p>'
    . '<a class="text-mic text-link underline underline-offset-4" href="' . e(admin_url($back, ['adauga' => '1', 'temporari' => $milk ? '0' : '1'] + array_diff_key($_GET, ['adauga' => 1, 'temporari' => 1]))) . '#adauga">' . ($milk ? 'Ascundeți dinții temporari' : 'Arătați dinții temporari') . '</a></div>'
    . '<p class="-mt-1 text-mic text-discret">Clic pe dinte: intră la „Dintele (dinții)”; încă un clic îl scoate. Fiecare dinte devine un rând, cu prețul lui.</p>'
    . '<div class="overflow-x-auto rounded-control border border-linie bg-fundal p-2" data-alege-dinti="#field-tooth">' . odontogram_svg($findings, null, static fn (int $t) => '#dinte-' . $t, $milk) . '</div></div>';
$ledgerOptions = ['comun' => 'Registrul comun'] + array_combine(array_map('strval', array_keys($ledgers)), array_map(static fn ($id) => ledger_label((int) $id), array_keys($ledgers)));
$ledgerPick = is_admin($user) && $ledgers !== []
    ? select_field('ledger', 'Registrul', ['medic' => 'Al medicului ales (dacă are registru separat), altfel comun'] + $ledgerOptions, ['value' => post('ledger') ?: 'medic', 'class' => 'sm:col-span-2'])
    : '';
$labOptions = labs_list();
$procForm = static function (array $v, string $op, ?int $id) use ($labOptions, $opts, $docOptions, $locOptions, $err, $toothChart, $ledgerPick, $clinicLists): string {
    $sid = $id !== null ? "-{$id}" : '';
    return '<form method="post" novalidate class="flex flex-col gap-5">' . csrf_field()
        . '<input type="hidden" name="op" value="' . $op . '">' . ($id !== null ? '<input type="hidden" name="id" value="' . $id . '">' : '')
        . '<input type="hidden" name="appointment_id" value="' . e($v['appointment_id']) . '">'
        . '<div class="flex flex-col gap-1.5"><label for="field-service_id' . $sid . '" class="text-control font-medium">Procedura</label>'
        . '<select id="field-service_id' . $sid . '" name="service_id" data-pret-sursa="#field-price' . $sid . '" data-lab-in="#field-lab' . $sid . '" data-decont-tip="#field-insurer' . $sid . '" data-decont-suma="#field-insurer_amount' . $sid . '" data-pret-clinica="#field-location_id' . $sid . '" data-liste-clinici="' . e(implode(',', array_keys($clinicLists))) . '" class="' . e(input_classes('h-control')) . '">' . $opts($v['service_id']) . '</select>'
        . field_error("field-service_id{$sid}-error", $id === null ? $err('service_id') : null) . '</div>'
        . text_field('name', 'Sau scrieți procedura', ['id' => "field-name{$sid}", 'value' => $v['name'], 'optional' => true, 'maxlength' => 255, 'hint' => 'Doar dacă nu e în listă (sau ca s-o numiți altfel).'])
        . ($id === null ? $toothChart : '')
        . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">'
        . text_field('performed_on', 'Data', ['id' => "field-performed_on{$sid}", 'type' => 'date', 'value' => $v['performed_on'], 'max' => date('Y-m-d'), 'error' => $id === null ? $err('performed_on') : null])
        . text_field('tooth', 'Dintele (dinții)', ['id' => "field-tooth{$sid}", 'value' => $v['tooth'], 'optional' => true, 'maxlength' => 80, 'hint' => $id === null ? 'De exemplu 16 sau 13, 14, 15 (câte un rând pe dinte).' : null, 'error' => $id === null ? $err('tooth') : null])
        . select_field('doctor_id', 'Medicul', $docOptions, ['id' => "field-doctor_id{$sid}", 'value' => $v['doctor_id'], 'error' => $id === null ? $err('doctor_id') : null])
        . select_field('location_id', 'Clinica', $locOptions, ['id' => "field-location_id{$sid}", 'value' => $v['location_id'], 'error' => $id === null ? $err('location_id') : null])
        . text_field('price', 'Prețul (lei)', ['id' => "field-price{$sid}", 'value' => $v['price'], 'inputmode' => 'decimal', 'error' => $id === null ? $err('price') : null, 'hint' => 'Cât plătește pacientul; la CAS / Medoc doar suma în plus (0 dacă nimic).', 'attrs' => ['data-pret-tinta' => '']])
        . text_field('discount', 'Reducere (%)', ['id' => "field-discount{$sid}", 'value' => $v['discount'], 'inputmode' => 'decimal', 'optional' => true, 'error' => $id === null ? $err('discount') : null])
        // Next to the price, the laboratory of the work (protetică, implantologie): its cost, and which
        // laboratory, from the list or a new one, added to the list.
        // A work with laboratory costs in the price list: only „Laboratorul” (required), its cost
        // filled in by itself (admin.js hides „Laborator (lei)”).
        . '<div data-lab-cost-camp>' . text_field('lab', 'Laborator (lei)', ['id' => "field-lab{$sid}", 'value' => $v['lab'], 'inputmode' => 'decimal', 'optional' => true, 'hint' => 'Costul laboratorului; se scade din preț la Încasări medici.']) . '</div>'
        . '<div class="flex flex-col gap-1.5">' . select_field('lab_id', 'Laboratorul', ['' => '—'] + $labOptions + ['nou' => '+ Laborator nou…'], ['id' => "field-lab_id{$sid}", 'value' => $v['lab_id'], 'optional' => true, 'error' => $id === null ? $err('lab_id') : null, 'attrs' => ['data-laborator-pentru' => "#field-service_id{$sid}", 'data-lab-cost' => "#field-lab{$sid}", 'data-lab-obligatoriu' => true]])
        . '<input name="lab_new" value="' . e($v['lab_new']) . '" maxlength="80" placeholder="Numele laboratorului nou" aria-label="Numele laboratorului nou" data-arata-cand="#field-lab_id' . $sid . '=nou"' . ($v['lab_id'] === 'nou' ? '' : ' hidden') . ' class="' . e(input_classes('h-control')) . '"></div>'
        // CAS / Medoc: who pays the rest and how much (filled in from their list).
        . select_field('insurer', 'Decontat prin', ['' => '— (fără decont)'] + PROC_INSURERS, ['id' => "field-insurer{$sid}", 'value' => $v['insurer'], 'optional' => true])
        . text_field('insurer_amount', 'Suma decontată (lei)', ['id' => "field-insurer_amount{$sid}", 'value' => $v['insurer_amount'], 'inputmode' => 'decimal', 'optional' => true, 'hint' => 'Cât plătește CAS / Medoc pentru procedură.', 'error' => $id === null ? $err('insurer_amount') : null])
        . '<div class="flex items-end pb-2">' . checkbox_field('done', 'Procedura e efectuată', ['id' => "field-done{$sid}", 'checked' => $v['done'] === '1']) . '</div>'
        // CAS / Medoc: the work's total, the patient's part + theirs (admin.js).
        . '<p data-total-decont="#field-price' . $sid . ',#field-insurer' . $sid . ',#field-insurer_amount' . $sid . '" class="text-mic font-medium text-discret sm:col-span-2 lg:col-span-4" aria-live="polite" hidden></p>'
        . ($id === null ? $ledgerPick : '')
        . '</div>'
        . text_field('notes', 'Observații', ['id' => "field-notes{$sid}", 'value' => $v['notes'], 'optional' => true, 'maxlength' => 500])
        . '<div><button type="submit" class="' . e(btn('primary')) . '">' . ($id === null ? icon('plus', 18) . 'Adăugați procedura' : 'Salvați') . '</button></div></form>';
};
$addSection = $writable ? '<details id="adauga" class="mb-8 rounded-panou border border-linie bg-suprafata p-5"' . ($errors !== [] && post('op') === 'adauga' || query('programare') !== '' || query('adauga') === '1' ? ' open' : '') . '>'
    . '<summary class="flex min-h-control cursor-pointer items-center gap-2 text-h3 font-semibold">' . icon('plus', 20) . 'Adaugă procedură</summary>'
    . '<div class="mt-4">' . ($errors !== [] && post('op') === 'adauga' ? error_summary($errors) : '') . $procForm($v, 'adauga', null) . '</div></details>' : '';

// ── The list ──
// The plan of each work that came from a treatment plan (for the link under its name).
$planOf = array_map('intval', array_column(db_all('SELECT t.id, t.plan_id FROM treatment_plan_items t JOIN treatment_plans tp ON tp.id = t.plan_id WHERE tp.patient_id = ?', [$pid]), 'plan_id', 'id'));
$th = 'px-3 py-2 text-left text-mic font-semibold text-discret';
$list = '';
foreach ($rows as $r) {
    $due = procedure_due($r);
    $edit = '';
    if ($mayEdit($r)) {
        $ev = ['performed_on' => $r['performed_on'], 'doctor_id' => (string) ($r['doctor_id'] ?? ''), 'location_id' => (string) ($r['location_id'] ?? ''), 'service_id' => (string) ($r['service_id'] ?? ''), 'name' => $r['service_id'] ? '' : $r['name'],
            'tooth' => (string) $r['tooth'], 'price' => lei_input((int) $r['price']), 'insurer' => (string) ($r['insurer'] ?? ''), 'insurer_amount' => (int) $r['insurer_amount'] > 0 ? lei_input((int) $r['insurer_amount']) : '', 'discount' => (int) $r['price'] > 0 && (int) $r['discount'] > 0 ? rtrim(rtrim(number_format((int) $r['discount'] / (int) $r['price'] * 100, 2, ',', ''), '0'), ',') : '',
            'lab' => (int) $r['lab_cost'] > 0 ? lei_input((int) $r['lab_cost']) : '', 'lab_id' => (string) ($r['lab_id'] ?? ''), 'lab_new' => '', 'done' => (string) $r['done'], 'notes' => (string) $r['notes'], 'appointment_id' => (string) ($r['appointment_id'] ?? '')];
        $edit = '<details class="mt-2"><summary class="cursor-pointer text-mic text-link underline">Modificați</summary><div class="mt-3 rounded-panou border border-linie p-4">' . $procForm($ev, 'modifica', (int) $r['id'])
            . '<form method="post" class="mt-4 border-t border-linie pt-4" data-confirma="Ștergeți procedura „' . e($r['name']) . '”?">' . csrf_field() . '<input type="hidden" name="op" value="sterge"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button type="submit" class="' . e(btn('danger', 's')) . '">' . icon('trash-2', 16) . 'Ștergeți procedura</button></form>'
            . '</div></details>';
    }
    // „Schimbați” in the state cell: the rest paid now (reception), done / not done.
    $rest = max(0, $due - (int) $r['paid']);
    $stateForm = static fn (string $actiune, string $label, string $extra = '', string $style = 'secondary') => '<form method="post" class="flex flex-col gap-2">' . csrf_field()
        . '<input type="hidden" name="op" value="stare"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><input type="hidden" name="actiune" value="' . $actiune . '">' . $extra
        . '<button type="submit" class="' . e(btn($style, 's', 'w-full justify-center')) . '">' . e($label) . '</button></form>';
    $stateActions = '';
    if ($writable && $inScope($r)) {
        if ($canPay && (int) $r['done'] === 1 && $rest > 0) {
            $stateActions .= $stateForm('achita', 'Încasați', '<label class="flex flex-col gap-1 text-mic font-medium" for="suma-' . (int) $r['id'] . '">Suma (lei), din ' . e(lei($rest)) . '<input id="suma-' . (int) $r['id'] . '" name="suma" value="' . e(lei_input($rest)) . '" inputmode="decimal" class="' . e(input_classes('h-control cifre')) . '"></label>'
                . '<label class="sr-only" for="plata-' . (int) $r['id'] . '">Cum a plătit</label><select id="plata-' . (int) $r['id'] . '" name="pay_method" class="' . e(input_classes('h-control')) . '">'
                . implode('', array_map(static fn ($k, $l) => '<option value="' . e($k) . '">' . e($l) . '</option>', array_keys(array_diff_key(PROC_PAY_METHODS, ['qdental' => ''])), array_diff_key(PROC_PAY_METHODS, ['qdental' => '']))) . '</select>', 'primary');
        }
        if (can('procedures', $user) && (int) $r['done'] !== 1) {
            $stateActions .= $stateForm('efectuata', 'Marcați efectuată');
        } elseif (can('procedures', $user) && (int) $r['paid'] === 0 && $due > 0) {
            $stateActions .= $stateForm('neefectuata', 'Marcați neefectuată', '', 'text');
        }
    }
    $stateCell = procedure_state_chip($r) . ($stateActions !== '' ? '<details class="mt-1"><summary class="cursor-pointer text-mic text-link underline">Schimbați</summary><div class="mt-2 flex w-full flex-col gap-2 rounded-panou border border-linie bg-fundal p-2">' . $stateActions . '</div></details>' : '');
    $list .= '<tr id="proc-' . (int) $r['id'] . '" class="border-t border-linie align-top">'
        . '<td class="px-3 py-2 cifre whitespace-nowrap">' . e(date('d.m.Y', strtotime($r['performed_on']))) . '</td>'
        . '<td class="px-3 py-2 cifre">' . e((string) $r['tooth']) . '</td>'
        . '<td class="px-3 py-2"><span class="font-medium">' . e($r['name']) . '</span>'
        . ((int) $r['discount'] > 0 ? '<span class="block text-mic text-discret">Reducere ' . e(lei((int) $r['discount'])) . '</span>' : '')
        . (isset(PROC_INSURERS[(string) $r['insurer']]) && (int) $r['insurer_amount'] > 0 ? '<span class="block text-mic text-discret">Decontat ' . e(PROC_INSURERS[$r['insurer']]) . ' ' . e(lei((int) $r['insurer_amount'])) . ' + pacient ' . e(lei($due)) . ' = <strong class="font-semibold text-cerneala">' . e(lei((int) $r['insurer_amount'] + $due)) . '</strong></span>' : '')
        . ((int) $r['lab_cost'] > 0 || $r['lab_id'] ? '<span class="block text-mic text-discret">Laborator' . ((int) $r['lab_cost'] > 0 ? ' ' . e(lei((int) $r['lab_cost'])) : '') . ($r['lab_id'] && isset($labOptions[(int) $r['lab_id']]) ? ' · ' . e($labOptions[(int) $r['lab_id']]) : '') . '</span>' : '')
        . ($r['notes'] ? '<span class="block text-mic text-discret">' . ($r['plan_item_id'] !== null && isset($planOf[(int) $r['plan_item_id']]) ? '<a class="text-link underline underline-offset-4" href="/admin/pacienti/' . $pid . '/planuri/' . (int) $planOf[(int) $r['plan_item_id']] . '">' . e($r['notes']) . '</a>' : e($r['notes'])) . '</span>' : '') . $ledgerTag($r) . $edit . '</td>'
        . '<td class="whitespace-nowrap px-3 py-2">' . e($r['doctor'] ?? '—') . ($r['clinic'] ? '<span class="block text-mic text-discret">' . e($r['clinic']) . '</span>' : '') . '</td>'
        . '<td class="px-3 py-2 text-right cifre whitespace-nowrap">' . e(lei($due)) . '</td>'
        . '<td class="px-3 py-2 text-right cifre whitespace-nowrap">' . e(lei((int) $r['paid'])) . '</td>'
        . '<td class="px-3 py-2 text-right cifre whitespace-nowrap font-semibold">' . e(lei(max(0, $due - (int) $r['paid']))) . '</td>'
        . '<td class="whitespace-nowrap px-3 py-2">' . $stateCell . '</td></tr>';
}
$table = $list !== ''
    ? '<div class="relative overflow-x-auto rounded-panou border border-linie bg-suprafata"><table class="w-full min-w-[62rem] border-collapse text-corp"><thead class="bg-fundal"><tr>'
        . '<th scope="col" class="' . $th . ' w-24">Data</th><th scope="col" class="' . $th . ' w-20">Dinte</th><th scope="col" class="' . $th . ' min-w-[16rem]">Procedura</th><th scope="col" class="' . $th . ' w-44">Medicul</th>'
        . '<th scope="col" class="' . $th . ' w-28 text-right">De plată</th><th scope="col" class="' . $th . ' w-28 text-right">Achitat</th><th scope="col" class="' . $th . ' w-28 text-right">Rămas</th><th scope="col" class="' . $th . ' w-52 min-w-[13rem]">Starea</th></tr></thead><tbody>' . $list . '</tbody>'
        // The totals under the list, the same as the rows above.
        . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td colspan="4" class="px-3 py-2 text-right">Total (' . count_ro(count($rows), 'o procedură', 'proceduri') . ')</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . e(lei(array_sum(array_map('procedure_due', $rows)))) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . e(lei(array_sum(array_map(static fn ($r) => (int) $r['paid'], $rows)))) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . e(lei(array_sum(array_map(static fn ($r) => max(0, procedure_due($r) - (int) $r['paid']), $rows)))) . '</td><td></td></tr></tfoot></table></div>'
    : '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Nicio procedură încă. Medicul o adaugă după intervenție, cu „Adaugă procedură”.</p>';

// ── The payments ──
$payRows = '';
foreach ($payments as $pay) {
    $cancelled = $pay['cancelled_at'] !== null;
    $payRows .= '<tr class="' . e(cn('border-t border-linie', $cancelled ? 'text-discret line-through' : '')) . '">'
        . '<td class="px-3 py-2 cifre whitespace-nowrap">' . e(date('d.m.Y', strtotime($pay['paid_on']))) . '</td>'
        . '<td class="px-3 py-2 text-right cifre whitespace-nowrap font-semibold">' . e(lei((int) $pay['amount'])) . '</td>'
        . '<td class="whitespace-nowrap px-3 py-2">' . e(PROC_PAY_METHODS[$pay['method']] ?? $pay['method']) . '</td>'
        . '<td class="px-3 py-2 cifre">' . e((string) $pay['reference']) . '</td>'
        . '<td class="px-3 py-2 text-mic text-discret">' . e(trim(($pay['who'] ?? '') . ($pay['notes'] ? ' · ' . $pay['notes'] : ''), ' ·')) . $ledgerTag($pay) . '</td>'
        . '<td class="px-3 py-2">' . (!$cancelled && is_admin($user) && $writable ? '<form method="post" data-confirma="Anulați plata de ' . e(lei((int) $pay['amount'])) . '?">' . csrf_field() . '<input type="hidden" name="op" value="anuleaza-plata"><input type="hidden" name="id" value="' . (int) $pay['id'] . '"><button type="submit" class="' . e(btn('text', 's')) . '">Anulați</button></form>' : ($cancelled ? 'anulată' : '')) . '</td></tr>';
}
$payTable = $payRows !== ''
    ? '<div class="relative overflow-x-auto rounded-panou border border-linie bg-suprafata"><table class="w-full min-w-[40rem] border-collapse text-corp"><thead class="bg-fundal"><tr><th scope="col" class="' . $th . ' w-24">Data</th><th scope="col" class="' . $th . ' w-32 text-right">Suma</th><th scope="col" class="' . $th . ' w-32">Cum</th><th scope="col" class="' . $th . ' w-28">Nr. chitanță</th><th scope="col" class="' . $th . '">Cine / observații</th><th scope="col" class="' . $th . ' w-24"></th></tr></thead><tbody>' . $payRows . '</tbody>'
        . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td class="px-3 py-2">Total</td><td class="cifre whitespace-nowrap px-3 py-2 text-right">' . e(lei(array_sum(array_map(static fn ($x) => $x['cancelled_at'] === null ? (int) $x['amount'] : 0, $payments)))) . '</td><td colspan="4" class="px-3 py-2 text-mic font-normal text-discret">fără plățile anulate</td></tr></tfoot></table></div>'
    : '<p class="text-corp text-discret">Nicio plată încă.</p>';
// An administrator's payment goes by default to the ledger of the oldest procedure not yet paid.
$payLedgerDefault = 'comun';
foreach (array_reverse($rows) as $r) {
    if (procedure_due($r) > (int) $r['paid']) {
        $payLedgerDefault = (int) ($r['ledger_user_id'] ?? 0) > 0 ? (string) (int) $r['ledger_user_id'] : 'comun';
        break;
    }
}
// „Pentru procedura”: the unpaid procedures, the newest first (the one of today is chosen); or the oldest first, on their own.
$unpaid = array_values(array_filter($rows, static fn ($r) => $inScope($r) && (int) $r['done'] === 1 && procedure_due($r) > (int) $r['paid']));
$targetOptions = ['' => 'Automat: pe cele mai vechi neachitate'];
$targetRests = '';
foreach ($unpaid as $r) {
    $left = procedure_due($r) - (int) $r['paid'];
    $targetOptions[(string) (int) $r['id']] = date('d.m.Y', strtotime($r['performed_on'])) . ' · ' . $r['name'] . ($r['tooth'] ? ' · ' . $r['tooth'] : '') . ' — rest ' . lei($left);
    $targetRests .= ' data-rest-' . (int) $r['id'] . '="' . e(lei_input($left)) . '"';
}
$targetDefault = post('op') === 'plata' ? post('procedura') : ($unpaid !== [] ? (string) (int) $unpaid[0]['id'] : '');
$amountDefault = post('op') === 'plata' ? post('amount') : ($targetDefault !== '' ? lei_input(procedure_due($unpaid[0]) - (int) $unpaid[0]['paid']) : ($sum['rest'] > 0 ? lei_input($sum['rest']) : ''));
$payForm = $canPay ? '<form method="post" novalidate data-plata-procedura data-rest-automat="' . e($sum['rest'] > 0 ? lei_input($sum['rest']) : '') . '"' . $targetRests . ' class="mt-4 flex flex-col gap-4 rounded-panou border border-linie bg-suprafata p-5">' . csrf_field() . '<input type="hidden" name="op" value="plata">'
    . '<h3 class="text-h3 font-semibold">Încasare</h3>' . (post('op') === 'plata' && $errors !== [] ? error_summary($errors) : '')
    // The patient's whole rest, with a button that puts it in „Suma” (on the oldest first).
    . ($sum['rest'] > 0 ? '<p class="flex flex-wrap items-center gap-3 rounded-control bg-fundal px-3 py-2 text-corp">Total de plată al pacientului: <strong class="cifre">' . e(lei($sum['rest'])) . '</strong>'
        . (count($unpaid) > 1 ? '<button type="button" data-plata-tot class="' . e(btn('secondary', 's')) . '">Încasați tot restul</button>' : '') . '</p>' : '')
    . ($unpaid === [] && $pending !== [] ? '<p class="rounded-control bg-fundal px-3 py-2 text-corp">Nu e nimic efectuat de plată: suma încasată rămâne <strong>avans</strong> și se trece singură pe lucrările planului, pe măsură ce se efectuează.</p>' : '')
    . ($unpaid !== [] ? select_field('procedura', 'Pentru procedura', $targetOptions, ['value' => $targetDefault, 'error' => $err('procedura'), 'hint' => 'Plata se trece pe procedura aleasă (se poate și o parte din ea); ce e peste restul ei merge pe celelalte, de la cea mai veche.']) : '')
    . '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">'
    . text_field('amount', 'Suma (lei)', ['value' => $amountDefault, 'inputmode' => 'decimal', 'error' => $err('amount'), 'hint' => 'O parte e în regulă: de exemplu 100 lei din tratamentul de canal.'])
    . text_field('paid_on', 'Data', ['type' => 'date', 'value' => post('op') === 'plata' ? post('paid_on') : $today, 'max' => $today, 'error' => $err('paid_on')])
    . text_field('reference', 'Nr. chitanță', ['value' => post('reference'), 'optional' => true, 'maxlength' => 60])
    . select_field('pay_location', 'Clinica', $locOptions, ['value' => post('pay_location') ?: $v['location_id'], 'error' => $err('pay_location')])
    . (is_admin($user) && $ledgers !== [] ? select_field('pay_ledger', 'Registrul', $ledgerOptions, ['value' => post('pay_ledger') ?: $payLedgerDefault, 'class' => 'sm:col-span-2', 'hint' => 'Plata se trece doar pe procedurile acestui registru.']) : '')
    . '</div>'
    . radio_group('pay_method', 'Cum a plătit', array_diff_key(PROC_PAY_METHODS, ['qdental' => '']), ['inline' => true, 'value' => post('pay_method') ?: 'numerar', 'error' => $err('pay_method')])
    . text_field('pay_notes', 'Observații', ['value' => post('pay_notes'), 'optional' => true, 'maxlength' => 255])
    . '<div><button type="submit" class="' . e(btn('primary')) . '">' . icon('wallet', 18) . 'Înregistrați plata</button></div></form>' : '';

$actions = $writable ? '<a href="#adauga" data-deschide="adauga" class="' . e(btn('primary')) . '">' . icon('plus', 18) . 'Adaugă procedură</a>' : '';
$ledgerBar = '';
if (is_admin($user) && $ledgers !== []) {
    $ledgerBar = '<form method="get" class="mb-4 flex flex-wrap items-end gap-3">' . select_field('registru', 'Registrul', ['' => 'Toate registrele'] + $ledgerOptions, ['value' => query('registru')])
        . '<button type="submit" class="' . e(btn('secondary')) . '">Arătați</button></form>';
} elseif ($scope['ledger'] !== null && $scope['ledger'] > 0) {
    $ledgerBar = '<p class="mb-4 rounded-panou bg-menta-pal p-3 text-corp">Registrul dumneavoastră: vedeți doar procedurile și plățile trecute de dumneavoastră.</p>';
}
$body = patient_header($p, $user, 'proceduri', $actions)
    . (post('op') === 'modifica' && $errors !== [] ? error_summary($errors, 'Procedura nu a fost modificată') : '')
    . $ledgerBar . $tiles . $addSection
    . admin_section_open('Procedurile efectuate', 'lista', count_ro($sum['count'], 'o procedură', 'proceduri') . ($sum['lab'] > 0 ? ' · laborator ' . lei($sum['lab']) : '') . '. Cele mai noi sus.')
    . '<div class="mt-4">' . $table . '</div></section>'
    . '<div class="mt-8">' . admin_section_open('Plățile pacientului', 'plati', 'Fiecare plată se trece pe procedurile neachitate; ce rămâne în plus e avans pentru următoarele.')
    . '<div class="mt-4">' . $payTable . '</div>' . $payForm . '</section></div>';
admin_page('Proceduri: ' . patient_name($p), $body, $user);
