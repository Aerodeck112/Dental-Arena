<?php
/**
 * /admin/pacienti/{id}/planuri/{plan|nou}: a treatment plan. Doctors and administrators create
 * it, add lines (from the price list, per tooth, in phases), move it through its steps and mark
 * the work done; reception sees it, prints it and invoices it.
 */
declare(strict_types=1);

$p = patient_or_404($param, $user);
$pid = (int) $p['id'];
$manage = can('plans.manage', $user) && $p['anonymized_at'] === null;
$names = admin_clinic_names();
$docs = doctor_short_names();
$isNew = $param2 === 'nou';
$plan = $isNew ? null : find_plan((int) $param2, $pid);
if ((!$isNew && $plan === null) || ($isNew && !$manage)) {
    admin_not_found($user);
}
$base = "/admin/pacienti/{$pid}/planuri";
$errors = [];
$userDoctor = isset($user['doctor_id']) && $user['doctor_id'] ? (int) $user['doctor_id'] : null;

$meta = [
    'title' => $plan['title'] ?? 'Plan de tratament',
    'doctor_id' => (string) ($plan['doctor_id'] ?? $userDoctor ?? $p['primary_doctor_id'] ?? ''),
    'location_id' => (string) ($plan['location_id'] ?? $p['preferred_location_id'] ?? current_clinic_id($user) ?? ''),
    'valid_until' => $plan['valid_until'] ?? date('Y-m-d', strtotime('+60 days')),
    'discount' => lei_input(isset($plan['discount']) && (int) $plan['discount'] > 0 ? (int) $plan['discount'] : null),
    'notes' => $plan['notes'] ?? '',
];
$editId = admin_int(query('linie') ?: post('item_id'));
$editItem = $editId !== null && $plan ? db_one('SELECT * FROM treatment_plan_items WHERE id = ? AND plan_id = ?', [$editId, $plan['id']]) : null;
$it = [
    'service_id' => (string) ($editItem['service_id'] ?? query('serviciu')),
    'description' => $editItem['description'] ?? '',
    'tooth' => (string) ($editItem['tooth'] ?? query('dinte')),
    'item_doctor' => (string) ($editItem['doctor_id'] ?? ($plan['doctor_id'] ?? $userDoctor ?? '')),
    'phase' => (string) ($editItem['phase'] ?? query('faza') ?: '1'),
    'quantity' => (string) ($editItem['quantity'] ?? '1'),
    'price' => $editItem ? lei_input((int) $editItem['unit_price']) : '',
    'discount' => $editItem && (int) $editItem['discount'] > 0 ? lei_input((int) $editItem['discount']) : '',
    'lab' => $editItem && (int) ($editItem['lab_cost'] ?? 0) > 0 ? lei_input((int) $editItem['lab_cost']) : '',
    'lab_id' => (string) ($editItem['lab_id'] ?? ''),
    'lab_new' => '',
    'insurer' => (string) ($editItem['insurer'] ?? ''),
    'insurer_amount' => $editItem && (int) ($editItem['insurer_amount'] ?? 0) > 0 ? lei_input((int) $editItem['insurer_amount']) : '',
];

// The clinic of the works put in the patient's file: the plan's, else the user's, else the first allowed.
$fileClinic = static function () use ($plan, $user, $names): ?int {
    $allowedLocs = allowed_location_ids($user);
    $loc = admin_int(post('location_id'));
    return $loc !== null && isset($names[$loc]) && in_array($loc, $allowedLocs, true) ? $loc
        : ($plan !== null && $plan['location_id'] !== null && in_array((int) $plan['location_id'], $allowedLocs, true) ? (int) $plan['location_id'] : (current_clinic_id($user) ?? ($allowedLocs[0] ?? null)));
};
// A plan accepted (or begun) has all its works in the patient's file: what is not there yet goes there.
$toFile = static function (int $planId) use ($user, $fileClinic, $pid): int {
    $fresh = db_one('SELECT * FROM treatment_plans WHERE id = ?', [$planId]);
    $loc = $fileClinic();
    if ($fresh === null || $loc === null || !in_array($fresh['status'], ['acceptat', 'in-curs', 'finalizat'], true)) {
        return 0;
    }
    $n = plan_activate($fresh, $user, $loc);
    if ($n > 0) {
        audit('plan-activat', $fresh['title'] . ' · ' . $n . ' lucrări în fișă', null, $pid);
    }
    return $n;
};

if (is_post() && $manage) {
    csrf_check();
    $op = post('op');
    $planId = $plan ? (int) $plan['id'] : null;
    try {
        if ($op === 'detalii') {
            foreach (array_keys($meta) as $k) {
                $meta[$k] = post($k);
            }
            if (mb_strlen($meta['title']) < 2) {
                $errors['title'] = 'Scrieți un titlu, de exemplu „Reabilitare arcada inferioară”.';
            }
            if ($meta['valid_until'] !== '' && DateTimeImmutable::createFromFormat('!Y-m-d', $meta['valid_until']) === false) {
                $errors['valid_until'] = 'Data nu este corectă.';
            }
            $disc = 0;
            try {
                $disc = parse_lei($meta['discount']) ?? 0;
            } catch (InvalidArgumentException $e) {
                $errors['discount'] = 'Reducerea este o sumă în lei.';
            }
            if ($errors === []) {
                $row = [
                    'title' => mb_substr($meta['title'], 0, 190),
                    'doctor_id' => isset($docs[(int) $meta['doctor_id']]) ? (int) $meta['doctor_id'] : null,
                    'location_id' => isset($names[(int) $meta['location_id']]) ? (int) $meta['location_id'] : null,
                    'valid_until' => $meta['valid_until'] ?: null,
                    'notes' => mb_substr($meta['notes'], 0, 2000) ?: null,
                    'updated_at' => now_sql(),
                ];
                if ($plan === null || plan_prices_editable($plan['status'])) {
                    $row['discount'] = $disc;
                }
                if ($plan === null) {
                    $planId = db_insert('treatment_plans', $row + ['patient_id' => $pid, 'status' => 'ciorna', 'created_by' => $user['id'], 'created_at' => now_sql()]);
                    audit('plan-nou', $row['title'], null, $pid);
                    flash('Planul a fost creat. Adăugați lucrările.');
                } else {
                    db_update('treatment_plans', $row, 'id = :id', ['id' => $planId]);
                    audit('plan', $row['title'], null, $pid);
                    flash('Planul a fost salvat.');
                }
                redirect("{$base}/{$planId}");
            }
        } elseif ($plan !== null && $op === 'activeaza') {
            // „Activați planul”: the works go into the patient's file, not done yet.
            if (!can('procedures', $user) || !in_array($plan['status'], ['ciorna', 'prezentat', 'acceptat', 'in-curs'], true)) {
                throw new DomainException('Planul nu se mai poate activa.');
            }
            $loc = $fileClinic();
            if ($loc === null) {
                throw new DomainException('Alegeți clinica.');
            }
            $n = db_tx(static fn () => plan_activate($plan, $user, $loc));
            audit('plan-activat', $plan['title'] . ' · ' . $n . ' lucrări în fișă', null, $pid);
            flash($n > 0 ? 'Planul e activ: ' . count_ro($n, 'o lucrare a fost trecută', 'lucrări au fost trecute') . ' în „Proceduri și plăți”, ca neefectuate. Pe măsură ce le faceți, le marcați efectuate (aici sau acolo).' : 'Toate lucrările planului sunt deja în fișă.');
            redirect("{$base}/{$planId}");
        } elseif ($plan !== null && $op === 'stare') {
            $to = post('stare');
            if (!in_array($to, PLAN_TRANSITIONS[$plan['status']], true)) {
                throw new DomainException('Planul nu poate trece din „' . PLAN_STATUS[$plan['status']] . '” în „' . (PLAN_STATUS[$to] ?? $to) . '”.');
            }
            $moved = db_tx(static function () use ($plan, $to, $pid, $toFile): int {
                $row = ['status' => $to, 'updated_at' => now_sql()];
                if ($to === 'prezentat') {
                    $row['presented_at'] = now_sql();
                }
                if ($to === 'finalizat') {
                    $row['finished_at'] = now_sql();
                }
                if ($to === 'acceptat') {
                    $row['accepted_at'] = now_sql();
                    db_run("UPDATE treatment_plan_items SET status = 'acceptat' WHERE plan_id = ? AND status = 'propus'", [$plan['id']]);
                }
                db_update('treatment_plans', $row, 'id = :id', ['id' => $plan['id']]);
                // A plan cancelled: its works not done and not paid leave the patient's file.
                if ($to === 'anulat') {
                    db_run('DELETE p FROM procedures p JOIN treatment_plan_items t ON t.id = p.plan_item_id
                        WHERE t.plan_id = ? AND p.done = 0 AND NOT EXISTS (SELECT 1 FROM procedure_payment_items i WHERE i.procedure_id = p.id)', [$plan['id']]);
                    procedures_allocate($pid);
                }
                audit('plan-' . $to, $plan['title'], null, $pid);
                // Accepted or begun: the works go into the patient's file, by themselves.
                return in_array($to, ['acceptat', 'in-curs'], true) ? $toFile((int) $plan['id']) : 0;
            });
            flash('Planul este acum „' . PLAN_STATUS[$to] . '”.' . ($moved > 0 ? ' ' . count_ro($moved, 'O lucrare a fost trecută', 'lucrări au fost trecute') . ' în fișa pacientului („Proceduri și plăți”), ca neefectuate.' : ''));
            redirect("{$base}/{$planId}");
        } elseif ($plan !== null && $op === 'linie') {
            if (!plan_open($plan['status'])) {
                throw new DomainException('Planul este închis; nu se mai adaugă lucrări.');
            }
            foreach (array_keys($it) as $k) {
                $it[$k] = post($k);
            }
            $svc = admin_int($it['service_id']);
            $svcRow = $svc !== null ? db_one('SELECT * FROM services WHERE id = ?', [$svc]) : null;
            if ($it['description'] === '' && $svcRow) {
                $it['description'] = $svcRow['name'];
            }
            if (mb_strlen($it['description']) < 2) {
                $errors['description'] = 'Alegeți serviciul sau scrieți ce se face.';
            }
            // Several teeth („16, 17” or picked on the odontogram): one line for each, at the price.
            $teeth = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', trim($it['tooth'])) ?: [], static fn ($x) => $x !== '')));
            foreach ($teeth as $x) {
                if (!ctype_digit($x) || !is_fdi_tooth((int) $x)) {
                    $errors['tooth'] = 'Scrieți dintele ca în schema FDI, de exemplu 36 (sau 75 la dinții temporari).';
                }
            }
            if ($editItem !== null && count($teeth) > 1) {
                $errors['tooth'] = 'O lucrare are un singur dinte; pentru alți dinți adăugați lucrări noi.';
            } elseif (count($teeth) > 16) {
                $errors['tooth'] = 'Cel mult 16 dinți odată.';
            }
            $tooth = $teeth !== [] ? (int) $teeth[0] : null;
            $itemDoctor = admin_int($it['item_doctor']);
            $itemDoctor = $itemDoctor !== null && isset($docs[$itemDoctor]) ? $itemDoctor : null;
            $phase = max(1, min(9, (int) $it['phase']));
            $qty = ctype_digit($it['quantity']) ? (int) $it['quantity'] : 0;
            if ($qty < 1 || $qty > 99) {
                $errors['quantity'] = 'Cantitatea este între 1 și 99.';
            }
            // A CAS / Medoc service with nothing typed: the list price is what they settle.
            $svcInsurer = $svcRow && isset($svcRow['category_id']) ? (insurer_categories()[(string) db_value('SELECT name FROM categories WHERE id = ?', [(int) $svcRow['category_id']])] ?? null) : null;
            if ($it['insurer'] === '' && $svcInsurer !== null && trim($it['price']) === '' && trim($it['insurer_amount']) === '') {
                [$patientPart, $insurerPart] = service_insurer_split($svcRow, $svcInsurer);
                $it['insurer'] = $svcInsurer;
                $it['insurer_amount'] = $insurerPart > 0 ? lei_input($insurerPart) : '';
                $it['price'] = $patientPart !== null ? lei_input($patientPart) : '';
            }
            $insurer = isset(PROC_INSURERS[$it['insurer']]) ? $it['insurer'] : null;
            $insurerAmount = 0;
            try {
                $insurerAmount = $insurer !== null ? (parse_lei($it['insurer_amount']) ?? 0) : 0;
            } catch (InvalidArgumentException $e) {
                $insurerAmount = -1;
            }
            if ($insurer !== null && $insurerAmount <= 0) {
                $errors['insurer_amount'] = 'Scrieți cât decontează ' . PROC_INSURERS[$insurer] . ' pentru lucrare, de exemplu 120.';
            }
            $price = 0;
            $disc = 0;
            try {
                $price = parse_lei($it['price']) ?? ($svcRow && $svcRow['price_min'] !== null ? (int) $svcRow['price_min'] : null);
                $disc = parse_lei($it['discount']) ?? 0;
            } catch (InvalidArgumentException $e) {
                $errors['price'] = 'Prețul și reducerea sunt sume în lei, de exemplu 2.200 sau 150,50.';
            }
            if ($price === null && !isset($errors['price'])) {
                $errors['price'] = 'Scrieți prețul.';
            }
            // Decontată: what the patient pays on top is written (0 if nothing), never taken as 0 by itself.
            if ($insurer !== null && trim($it['price']) === '') {
                $errors['price'] = 'Scrieți cât plătește pacientul în plus față de ' . PROC_INSURERS[$insurer] . ' (0 dacă nimic).';
            }
            $lab = 0;
            try {
                // Left empty on a new work: the service's usual laboratory cost (Servicii și prețuri).
                $lab = parse_lei($it['lab']) ?? ($editItem === null ? (int) ($svcRow['lab_cost'] ?? 0) : 0);
                // A laboratory chosen with its cost in the price list (Polident 250, Restore 450…), the
                // cost left empty or another laboratory chosen: the list's cost.
                $labPick = admin_int($it['lab_id']);
                $labList = $svcRow ? (service_lab_prices([(int) $svcRow['id']])[(int) $svcRow['id']] ?? []) : [];
                if ($labPick !== null && isset($labList[$labPick]) && (trim($it['lab']) === '' || $editItem === null || (int) ($editItem['lab_id'] ?? 0) !== $labPick)) {
                    $lab = $labList[$labPick];
                }
            } catch (InvalidArgumentException $e) {
                $errors['lab'] = 'Costul laboratorului este o sumă în lei, de exemplu 450.';
            }
            if (!isset($errors['price']) && $disc > $qty * $price) {
                $errors['discount'] = 'Reducerea nu poate depăși valoarea lucrării.';
            }
            if ($errors === []) {
                // The laboratory is the clinic's cost, not the patient's price: it can change at any time.
                $labId = lab_resolve($it['lab_id'], $it['lab_new']);
                $row = ['service_id' => $svcRow ? (int) $svcRow['id'] : null, 'doctor_id' => $itemDoctor, 'tooth' => $tooth, 'description' => mb_substr($it['description'], 0, 255), 'phase' => $phase, 'lab_cost' => (int) $lab, 'lab_id' => $labId,
                    'insurer' => $insurer, 'insurer_amount' => $insurer !== null ? (int) $insurerAmount : 0];
                if ($editItem === null || plan_prices_editable($plan['status'])) {
                    $row += ['quantity' => $qty, 'unit_price' => $price, 'discount' => $disc];
                }
                if ($editItem !== null) {
                    db_update('treatment_plan_items', $row, 'id = :id', ['id' => $editItem['id']]);
                    // Already in the file and not done: the doctor, the tooth and the name follow.
                    db_run('UPDATE procedures SET doctor_id = COALESCE(?, doctor_id), tooth = ?, name = ?, updated_at = ? WHERE plan_item_id = ? AND done = 0',
                        [$itemDoctor, $tooth !== null ? (string) $tooth : null, mb_substr($row['description'] . ((int) ($row['quantity'] ?? $editItem['quantity']) > 1 ? ' × ' . (int) ($row['quantity'] ?? $editItem['quantity']) : ''), 0, 255), now_sql(), (int) $editItem['id']]);
                    // The laboratory and the CAS / Medoc part, when changed here: on the work in the file
                    // too, done or not.
                    if ((int) $lab !== (int) ($editItem['lab_cost'] ?? 0) || $labId !== ($editItem['lab_id'] !== null ? (int) $editItem['lab_id'] : null)) {
                        db_run('UPDATE procedures SET lab_cost = ?, lab_id = ?, updated_at = ? WHERE plan_item_id = ?', [(int) $lab, $labId, now_sql(), (int) $editItem['id']]);
                    }
                    if ($row['insurer'] !== ($editItem['insurer'] ?? null) || $row['insurer_amount'] !== (int) ($editItem['insurer_amount'] ?? 0)) {
                        db_run('UPDATE procedures SET insurer = ?, insurer_amount = ?, updated_at = ? WHERE plan_item_id = ?', [$row['insurer'], $row['insurer_amount'], now_sql(), (int) $editItem['id']]);
                    }
                } else {
                    $order = (int) db_value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM treatment_plan_items WHERE plan_id = ?', [$plan['id']]);
                    foreach ($teeth !== [] ? $teeth : [null] as $x) {
                        db_insert('treatment_plan_items', ['tooth' => $x !== null ? (int) $x : null] + $row + ['plan_id' => $plan['id'], 'status' => in_array($plan['status'], ['acceptat', 'in-curs'], true) ? 'acceptat' : 'propus', 'sort_order' => $order++]);
                    }
                }
                db_update('treatment_plans', ['updated_at' => now_sql()], 'id = :id', ['id' => $plan['id']]);
                // A plan already accepted: the new works go into the patient's file at once.
                db_tx(static fn () => $toFile((int) $plan['id']));
                audit($editItem ? 'plan-linie' : 'plan-linie-noua', $row['description'] . ($teeth !== [] ? ' (dinte ' . implode(', ', $teeth) . ')' : '') . ($itemDoctor ? ' · ' . $docs[$itemDoctor] : ''), null, $pid);
                flash($editItem ? 'Lucrarea a fost salvată.' : (count($teeth) > 1 ? 'Au fost adăugate ' . count($teeth) . ' lucrări, câte una pe dinte.' : 'Lucrarea a fost adăugată.'));
                redirect("{$base}/{$planId}#lucrari");
            }
        } elseif ($plan !== null && in_array($op, ['stare-linie', 'sterge-linie'], true)) {
            $item = db_one('SELECT * FROM treatment_plan_items WHERE id = ? AND plan_id = ?', [(int) post('item_id'), $plan['id']]);
            if ($item === null) {
                throw new DomainException('Lucrarea nu mai există.');
            }
            if (in_array((int) $item['id'], invoiced_item_ids((int) $plan['id']), true)) {
                throw new DomainException('Lucrarea este pe o factură emisă; nu se mai schimbă.');
            }
            if ($op === 'sterge-linie') {
                if (!plan_prices_editable($plan['status'])) {
                    throw new DomainException('După acceptare lucrările nu se șterg; anulați-le.');
                }
                db_run('DELETE FROM treatment_plan_items WHERE id = ?', [$item['id']]);
                audit('plan-linie-stearsa', $item['description'], null, $pid);
                flash('Lucrarea a fost ștearsă.');
            } else {
                $to = post('stare');
                if (!in_array($to, ITEM_TRANSITIONS[$item['status']], true)) {
                    throw new DomainException('Lucrarea nu poate trece din „' . ITEM_STATUS[$item['status']] . '” în „' . (ITEM_STATUS[$to] ?? $to) . '”.');
                }
                $linked = db_one('SELECT p.*, COALESCE((SELECT SUM(i.amount) FROM procedure_payment_items i JOIN procedure_payments pp ON pp.id = i.payment_id WHERE i.procedure_id = p.id AND pp.cancelled_at IS NULL), 0) AS paid FROM procedures p WHERE p.plan_item_id = ?', [(int) $item['id']]);
                if ($to === 'anulat' && $linked !== null && ((int) $linked['done'] === 1 || (int) $linked['paid'] > 0)) {
                    throw new DomainException('Lucrarea e deja efectuată sau plătită în „Proceduri și plăți”; acolo se schimbă.');
                }
                db_tx(static function () use ($item, $to, $plan, $userDoctor, $pid, $linked, $toFile): void {
                    // The same work in the patient's file follows: done today, or taken out when cancelled.
                    if ($linked !== null && $to === 'efectuat' && (int) $linked['done'] !== 1) {
                        db_update('procedures', ['done' => 1, 'performed_on' => date('Y-m-d'), 'updated_at' => now_sql()], 'id = :id', ['id' => (int) $linked['id']]);
                    } elseif ($linked !== null && $to === 'anulat') {
                        db_run('DELETE FROM procedures WHERE id = ?', [(int) $linked['id']]);
                    }
                    $row = ['status' => $to];
                    if ($to === 'efectuat') {
                        $row += ['performed_at' => now_sql(), 'performed_by' => ($item['doctor_id'] !== null ? (int) $item['doctor_id'] : null) ?? $userDoctor ?? ($plan['doctor_id'] !== null ? (int) $plan['doctor_id'] : null)];
                        if ($plan['status'] === 'acceptat') {
                            db_update('treatment_plans', ['status' => 'in-curs', 'updated_at' => now_sql()], 'id = :id', ['id' => $plan['id']]);
                        }
                    }
                    db_update('treatment_plan_items', $row, 'id = :id', ['id' => $item['id']]);
                    if ($linked !== null) {
                        plan_refresh_status((int) $plan['id']);
                        procedures_allocate($pid);
                    } elseif ($to !== 'anulat') {
                        // Not in the file yet (a plan accepted before): it goes there now, done or not.
                        $toFile((int) $plan['id']);
                    }
                    audit('plan-linie-' . $to, $item['description'] . ($item['tooth'] ? " (dinte {$item['tooth']})" : ''), null, $pid);
                });
                flash('„' . $item['description'] . '”: ' . mb_strtolower(ITEM_STATUS[$to]) . '.');
            }
            redirect("{$base}/{$planId}#lucrari");
        }
    } catch (DomainException $e) {
        flash($e->getMessage(), 'eroare');
        redirect($plan ? "{$base}/{$plan['id']}" : $base);
    }
}

$err = static fn (string $k): ?string => $errors[$k] ?? null;
$docOptions = ['' => 'Nespecificat'] + array_map('strval', $docs);
$clinicOptions = ['' => 'Nespecificată'];
foreach ($names as $lid => $n) {
    $clinicOptions[(string) $lid] = $n;
}
$metaForm = '<form method="post" novalidate class="flex flex-col gap-4">' . csrf_field() . '<input type="hidden" name="op" value="detalii">'
    . ($isNew ? error_summary($errors) : '')
    . text_field('title', 'Titlul planului', ['value' => $meta['title'], 'required' => true, 'error' => $err('title')])
    . '<div class="grid gap-4 md:grid-cols-3">'
    . select_field('doctor_id', 'Medicul', $docOptions, ['value' => $meta['doctor_id']])
    . select_field('location_id', 'Clinica', $clinicOptions, ['value' => $meta['location_id']])
    . text_field('valid_until', 'Prețuri valabile până la', ['type' => 'date', 'value' => $meta['valid_until'], 'optional' => true, 'error' => $err('valid_until')])
    . '</div>'
    . (($plan === null || plan_prices_editable($plan['status'])) ? text_field('discount', 'Reducere pe tot planul (lei)', ['value' => $meta['discount'], 'inputmode' => 'decimal', 'optional' => true, 'error' => $err('discount'), 'class' => 'max-w-xs']) : '')
    . text_area('notes', 'Observații pentru pacient', ['value' => $meta['notes'], 'rows' => 3, 'optional' => true, 'hint' => 'Apar pe planul tipărit: alternative, durata estimată, indicații.'])
    . '<div><button type="submit" class="' . e(btn('primary')) . '">' . ($isNew ? 'Creați planul' : 'Salvați detaliile') . '</button></div></form>';

if ($isNew) {
    $body = patient_header($p, $user, 'planuri') . '<div class="max-w-3xl">' . admin_section_open('Plan nou', 'plan-nou') . '<div class="mt-4">' . $metaForm . '</div></section></div>';
    admin_page('Plan nou', $body, $user);
    exit;
}

$planId = (int) $plan['id'];
$items = plan_items($planId);
$inFile = plan_item_procedures($planId);
$notMoved = array_filter($items, static fn ($i) => $i['status'] !== 'anulat' && !isset($inFile[(int) $i['id']]));
$invoiced = invoiced_item_ids($planId);
$t = plan_totals($items, (int) $plan['discount']);
$editable = plan_prices_editable($plan['status']);

// The lines, by phase.
$th = 'px-3 py-2 text-left text-mic font-semibold text-discret';
$byPhase = [];
$labNames = array_column(db_all('SELECT id, name FROM labs'), 'name', 'id');
foreach ($items as $i) {
    $byPhase[(int) $i['phase']][] = $i;
}
$tables = '';
foreach ($byPhase as $phase => $list) {
    $rows = '';
    foreach ($list as $i) {
        $iid = (int) $i['id'];
        $gross = (int) $i['quantity'] * (int) $i['unit_price'];
        $net = $gross - min((int) $i['discount'], $gross);
        $isInvoiced = in_array($iid, $invoiced, true);
        $btns = '';
        if ($manage && !$isInvoiced) {
            foreach (ITEM_TRANSITIONS[$i['status']] as $to) {
                if ($to === 'propus' && $i['status'] !== 'anulat') {
                    continue;
                }
                $label = ['acceptat' => 'Acceptat', 'programat' => 'Programat', 'efectuat' => 'Efectuat', 'anulat' => 'Anulați', 'propus' => 'Reactivați'][$to];
                $btns .= '<button type="submit" name="stare" value="' . e($to) . '" class="' . e(btn($to === 'efectuat' ? 'primary' : 'text', 's')) . '"' . ($to === 'anulat' ? ' data-confirma="Anulați lucrarea?"' : '') . '>' . e($label) . '</button>';
            }
        }
        $tools = '';
        if ($manage && !$isInvoiced && plan_open($plan['status']) && $i['status'] !== 'efectuat') {
            $tools .= '<a href="' . e(admin_url("{$base}/{$planId}", ['linie' => $iid])) . '#linie-noua" class="' . e(btn('text', 's')) . '" aria-label="Modificați: ' . e($i['description']) . '">' . icon('pencil', 16) . '</a>';
        }
        if ($manage && !$isInvoiced && $editable) {
            $tools .= '<form method="post" class="inline" data-confirma="Ștergeți lucrarea?">' . csrf_field() . '<input type="hidden" name="op" value="sterge-linie"><input type="hidden" name="item_id" value="' . $iid . '"><button type="submit" class="' . e(btn('text', 's')) . '" aria-label="Ștergeți: ' . e($i['description']) . '">' . icon('trash-2', 16) . '</button></form>';
        }
        $rows .= '<tr class="' . e(cn('border-t border-linie align-top', $i['status'] === 'anulat' ? 'text-discret' : '')) . '">'
            . '<td class="cifre px-3 py-2 font-semibold">' . ($i['tooth'] ? (int) $i['tooth'] : '—') . '</td>'
            . '<td class="px-3 py-2"><span class="' . ($i['status'] === 'anulat' ? 'line-through' : '') . '">' . e($i['description']) . '</span>'
            . ($i['doctor_id'] !== null && isset($docs[(int) $i['doctor_id']]) ? '<span class="block text-mic font-medium text-discret">' . e($docs[(int) $i['doctor_id']]) . '</span>' : '')
            . ($i['performed_at'] ? '<span class="block text-mic text-discret">Efectuat ' . e(format_date($i['performed_at'])) . ($i['performed_by'] ? ', ' . e($docs[(int) $i['performed_by']] ?? '') : '') . '</span>' : '')
            . ($isInvoiced ? '<span class="block text-mic font-medium text-actiune">Facturat</span>' : '')
            . (isset($inFile[$iid]) ? '<a href="/admin/pacienti/' . $pid . '/proceduri#proc-' . (int) $inFile[$iid]['id'] . '" class="mt-1 inline-flex items-center gap-1 text-mic text-link underline underline-offset-4">În fișă: ' . e(mb_strtolower(strip_tags(procedure_state_chip($inFile[$iid])))) . ((int) $inFile[$iid]['paid'] > 0 ? ', plătit ' . e(lei((int) $inFile[$iid]['paid'])) : '') . '</a>' : '') . '</td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . ((int) $i['quantity'] > 1 ? (int) $i['quantity'] . ' × ' : '') . e(lei((int) $i['unit_price'])) . ((int) $i['discount'] > 0 ? '<span class="block text-mic text-discret">−' . e(lei((int) $i['discount'])) . '</span>' : '')
                . (isset(PROC_INSURERS[(string) ($i['insurer'] ?? '')]) && (int) $i['insurer_amount'] > 0 ? '<span class="block text-mic text-discret">+ decontat ' . e(PROC_INSURERS[$i['insurer']]) . ' ' . e(lei((int) $i['insurer_amount'])) . '</span>' : '')
                . ((int) ($i['lab_cost'] ?? 0) > 0 || !empty($i['lab_id']) ? '<span class="block text-mic text-discret">Laborator' . ((int) $i['lab_cost'] > 0 ? ' ' . e(lei((int) $i['lab_cost'])) : '') . (!empty($i['lab_id']) && isset($labNames[(int) $i['lab_id']]) ? ' · ' . e($labNames[(int) $i['lab_id']]) : '') . '</span>' : '') . '</td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right font-semibold">' . e(lei($net)) . '</td>'
            . '<td class="px-3 py-2">' . item_status_chip($i['status']) . '</td>'
            . '<td class="px-3 py-2"><div class="flex flex-wrap items-center justify-end gap-1">'
            . ($btns !== '' ? '<form method="post" class="flex flex-wrap gap-1">' . csrf_field() . '<input type="hidden" name="op" value="stare-linie"><input type="hidden" name="item_id" value="' . $iid . '">' . $btns . '</form>' : '')
            . $tools . '</div></td></tr>';
    }
    $tables .= '<h3 class="mt-6 text-control font-semibold first:mt-3">Faza ' . $phase . '</h3>'
        . '<div class="mt-2 relative overflow-x-auto"><table class="w-full min-w-[52rem] table-fixed border-collapse text-corp"><thead><tr><th scope="col" class="' . $th . ' w-16">Dinte</th><th scope="col" class="' . $th . '">Lucrarea</th><th scope="col" class="' . $th . ' w-32 text-right">Preț</th><th scope="col" class="' . $th . ' w-32 text-right">Valoare</th><th scope="col" class="' . $th . ' w-28">Stare</th><th scope="col" class="' . $th . ' w-72"><span class="sr-only">Acțiuni</span></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
}
if ($tables === '') {
    $tables = '<p class="mt-3 text-corp text-discret">Nicio lucrare încă.' . ($manage ? ' Adăugați-le mai jos sau din odontogramă.' : '') . '</p>';
}

$itemForm = '';
if ($manage && plan_open($plan['status'])) {
    // The tooth chart, as at „Adaugă procedură”: a click puts the tooth in „Dintele (dinții)”, another
    // click takes it out (admin.js); the doctors also see what the odontogram notes.
    $findings = [];
    if (can('medical', $user)) {
        foreach (db_all('SELECT tooth, kind, surfaces FROM tooth_conditions WHERE patient_id = ? AND resolved_at IS NULL', [$pid]) as $c) {
            $findings[(int) $c['tooth']][] = $c;
        }
    }
    $age = !empty($p['birth_date']) ? (new DateTimeImmutable($p['birth_date']))->diff(new DateTimeImmutable())->y : null;
    $milk = query('temporari') !== '' ? query('temporari') === '1' : (array_filter(array_keys($findings), static fn ($x) => intdiv($x, 10) >= 5) !== [] || ($age !== null && $age < 13));
    $toothChart = '<div class="flex flex-col gap-2"><div class="flex flex-wrap items-baseline justify-between gap-2"><p class="text-control font-medium">Alegeți dinții pe odontogramă</p>'
        . '<a class="text-mic text-link underline underline-offset-4" href="' . e(admin_url("{$base}/{$planId}", ['temporari' => $milk ? '0' : '1'])) . '#linie-noua">' . ($milk ? 'Ascundeți dinții temporari' : 'Arătați dinții temporari') . '</a></div>'
        . '<p class="-mt-1 text-mic text-discret">Clic pe dinte: intră la „Dintele (dinții)”; încă un clic îl scoate. Fiecare dinte devine o lucrare, cu prețul ei.</p>'
        . '<div class="overflow-x-auto rounded-control border border-linie bg-fundal p-2" data-alege-dinti="#field-tooth">' . odontogram_svg($findings, null, static fn (int $x) => '#dinte-' . $x, $milk) . '</div></div>';
    $itemForm = admin_section_open($editItem ? 'Modificați lucrarea' : 'Adăugați o lucrare', 'linie-noua', $editItem && !$editable ? 'Planul este acceptat: prețul nu se mai schimbă.' : 'Alegeți din lista de prețuri; prețul se completează singur și îl puteți schimba.')
        . '<form method="post" novalidate class="mt-4 grid gap-4 md:grid-cols-12">' . csrf_field() . '<input type="hidden" name="op" value="linie">' . ($editItem ? '<input type="hidden" name="item_id" value="' . (int) $editItem['id'] . '">' : '')
        . '<div class="md:col-span-12">' . error_summary($errors) . '</div>'
        . service_select('service_id', 'Serviciul', admin_int($it['service_id']), ['class' => 'md:col-span-6', 'target' => 'field-price', 'nameTarget' => 'field-description', 'empty' => 'Din lista de prețuri', 'decont' => ['field-insurer', 'field-insurer_amount'], 'labTarget' => 'field-lab'])
        . text_field('description', 'Descrierea', ['value' => $it['description'], 'error' => $err('description'), 'class' => 'md:col-span-6'])
        . ($editItem === null ? '<div class="md:col-span-12">' . $toothChart . '</div>' : '')
        . text_field('tooth', $editItem === null ? 'Dintele (dinții)' : 'Dintele', ['value' => $it['tooth'], 'maxlength' => $editItem === null ? 80 : 2, 'optional' => true, 'error' => $err('tooth'), 'class' => 'md:col-span-3', 'hint' => $editItem === null ? 'De exemplu 16 sau 13, 14, 15: câte o lucrare pe dinte.' : null])
        . select_field('item_doctor', 'Medicul care o face', $docOptions, ['value' => $it['item_doctor'], 'class' => 'md:col-span-3'])
        . select_field('phase', 'Faza', array_combine(array_map('strval', range(1, 6)), array_map(static fn ($n) => "Faza {$n}", range(1, 6))), ['value' => $it['phase'], 'class' => 'md:col-span-2'])
        . (($editItem === null || $editable) ? text_field('quantity', 'Cantitatea', ['value' => $it['quantity'], 'inputmode' => 'numeric', 'error' => $err('quantity'), 'class' => 'md:col-span-2'])
            . text_field('price', 'Preț unitar (lei)', ['value' => $it['price'], 'inputmode' => 'decimal', 'error' => $err('price'), 'class' => 'md:col-span-3', 'hint' => 'Cât plătește pacientul; la CAS / Medoc doar suma în plus (0 dacă nimic).'])
            . text_field('discount', 'Reducere (lei)', ['value' => $it['discount'], 'inputmode' => 'decimal', 'optional' => true, 'error' => $err('discount'), 'class' => 'md:col-span-3'])
            : '<input type="hidden" name="quantity" value="' . e($it['quantity']) . '"><input type="hidden" name="price" value="' . e($it['price']) . '"><input type="hidden" name="discount" value="' . e($it['discount']) . '">')
        // The laboratory (protetică, implantologie): only in the panel, not on the plan for the patient.
        . '<div data-lab-cost-camp class="md:col-span-3">' . text_field('lab', 'Laborator (lei)', ['id' => 'field-lab', 'value' => $it['lab'], 'inputmode' => 'decimal', 'optional' => true, 'error' => $err('lab'), 'hint' => 'Costul laboratorului; se scade din preț la Încasări medici.']) . '</div>'
        . '<div class="flex flex-col gap-1.5 md:col-span-3">' . select_field('lab_id', 'Laboratorul', ['' => '—'] + labs_list() + ['nou' => '+ Laborator nou…'], ['id' => 'field-lab_id', 'value' => $it['lab_id'], 'optional' => true, 'attrs' => ['data-laborator-pentru' => '#field-service_id', 'data-lab-cost' => '#field-lab']])
        . '<input name="lab_new" value="' . e($it['lab_new']) . '" maxlength="80" placeholder="Numele laboratorului nou" aria-label="Numele laboratorului nou" data-arata-cand="#field-lab_id=nou"' . ($it['lab_id'] === 'nou' ? '' : ' hidden') . ' class="' . e(input_classes('h-control')) . '"></div>'
        // Settled in part by CAS / Medoc: who and how much (added to Raport încasări when done).
        . select_field('insurer', 'Decontat prin', ['' => '— (fără decont)'] + PROC_INSURERS, ['id' => 'field-insurer', 'value' => $it['insurer'], 'optional' => true, 'class' => 'md:col-span-3'])
        . text_field('insurer_amount', 'Suma decontată (lei)', ['id' => 'field-insurer_amount', 'value' => $it['insurer_amount'], 'inputmode' => 'decimal', 'optional' => true, 'error' => $err('insurer_amount'), 'class' => 'md:col-span-3', 'hint' => 'Cât plătește CAS / Medoc pentru lucrare.'])
        . '<p data-total-decont="#field-price,#field-insurer,#field-insurer_amount" class="text-mic font-medium text-discret md:col-span-12" aria-live="polite" hidden></p>'
        . '<div class="flex flex-wrap gap-3 md:col-span-12"><button type="submit" class="' . e(btn('primary')) . '">' . ($editItem ? 'Salvați lucrarea' : icon('plus', 18) . 'Adăugați lucrarea') . '</button>'
        . ($editItem ? '<a href="' . e("{$base}/{$planId}") . '" class="' . e(btn('text')) . '">Renunțați</a>' : '') . '</div></form></section>';
}

$statusButtons = '';
if ($manage) {
    foreach (PLAN_TRANSITIONS[$plan['status']] as $to) {
        $statusButtons .= '<button type="submit" name="stare" value="' . e($to) . '" class="' . e(btn(in_array($to, ['anulat', 'ciorna', 'respins'], true) ? 'secondary' : 'primary', 's')) . '"' . ($to === 'anulat' ? ' data-confirma="Anulați planul?"' : '') . '>' . e(PLAN_ACTION[$to]) . '</button>';
    }
    $statusButtons = $statusButtons !== '' ? '<form method="post" class="flex flex-wrap gap-2">' . csrf_field() . '<input type="hidden" name="op" value="stare">' . $statusButtons . '</form>' : '';
}
// „Activați planul”: the works go into the patient's file (Proceduri și plăți), not done yet.
$activateBox = '';
if ($manage && can('procedures', $user) && in_array($plan['status'], ['ciorna', 'prezentat', 'acceptat', 'in-curs'], true) && $notMoved !== []) {
    $locs = [];
    foreach (allowed_location_ids($user) as $l) {
        if (isset($names[$l])) {
            $locs[(string) $l] = $names[$l];
        }
    }
    $locDefault = (string) ($plan['location_id'] ?? current_clinic_id($user) ?? array_key_first($locs) ?? '');
    $first = $plan['activated_at'] === null;
    $activateBox = '<form method="post" class="mb-6 flex flex-col gap-3 rounded-panou border-2 border-actiune bg-menta-pal p-4 md:flex-row md:items-end md:justify-between">' . csrf_field() . '<input type="hidden" name="op" value="activeaza">'
        . '<div class="min-w-0"><p class="text-h3 font-semibold">' . ($first ? 'Activați planul' : 'Lucrări noi în plan') . '</p>'
        . '<p class="mt-1 text-corp">' . ($first
            ? 'Pacientul e de acord: lucrările planului (' . e(count_ro(count($notMoved), 'o lucrare', 'lucrări')) . ') trec în fișa pacientului, la „Proceduri și plăți”, ca <strong>neefectuate</strong>. Pe măsură ce le faceți, le marcați efectuate; abia atunci intră la plată. Un avans lăsat de pacient se trece singur pe ele. (Și „Pacientul a acceptat” le trece în fișă; lucrările adăugate după aceea ajung și ele singure.)'
            : e(count_ro(count($notMoved), 'O lucrare adăugată în plan nu e', 'lucrări adăugate în plan nu sunt')) . ' încă în fișa pacientului.') . '</p></div>'
        . '<div class="flex flex-wrap items-end gap-3">' . (count($locs) > 1 ? select_field('location_id', 'Clinica', $locs, ['value' => $locDefault, 'class' => 'w-44']) : '')
        . '<button type="submit" class="' . e(btn('primary')) . '">' . icon('check', 18) . ($first ? 'Activați planul' : 'Treceți-le în fișă') . '</button></div></form>';
} elseif ($plan['activated_at'] !== null) {
    $activateBox = '<p class="mb-6 flex flex-wrap items-center gap-2 rounded-panou bg-menta-pal p-3 text-corp">' . icon('check', 18, 'text-actiune') . 'Plan activat pe ' . e(format_date(substr((string) $plan['activated_at'], 0, 10))) . ': lucrările sunt în <a class="text-link underline underline-offset-4" href="/admin/pacienti/' . $pid . '/proceduri">Proceduri și plăți</a>.</p>';
}
$tile = static fn (string $label, string $value, string $cls = '') => '<div class="' . e(cn('rounded-panou border border-linie bg-suprafata p-4', $cls)) . '"><p class="text-mic text-discret">' . e($label) . '</p><p class="mt-1 font-display text-[1.6rem] leading-tight cifre">' . e($value) . '</p></div>';
$tiles = '<div class="grid gap-3 sm:grid-cols-3">' . $tile('Total plan', lei($t['total']), 'bg-menta-pal')
    . $tile('Efectuat', lei($t['done']) . ' · ' . $t['done_count'] . '/' . $t['count'])
    . $tile($t['plan_discount'] > 0 ? 'Reduceri (din care pe plan)' : 'Reduceri', lei($t['line_discounts'] + $t['plan_discount']) . ($t['plan_discount'] > 0 ? ' · ' . format_amount($t['plan_discount']) : '')) . '</div>';

$actions = '<a href="' . e("{$base}/{$planId}/tipar") . '" class="' . e(btn('secondary')) . '">' . icon('printer', 18) . 'Tipăriți</a>'
    . (can('billing', $user) && in_array($plan['status'], ['acceptat', 'in-curs', 'finalizat'], true) ? '<a href="/admin/facturi/noua?pacient=' . $pid . '" class="' . e(btn('primary')) . '">' . icon('receipt', 18) . 'Facturați</a>' : '');
$body = patient_header($p, $user, 'planuri')
    . '<div class="mb-6 flex flex-col gap-4 md:flex-row md:items-start md:justify-between"><div>'
    . '<p><a href="' . e($base) . '" class="text-mic text-link underline">Toate planurile</a></p>'
    . '<h2 class="mt-1 flex flex-wrap items-center gap-3 font-display text-h2">' . e($plan['title']) . ' ' . plan_status_chip($plan['status']) . '</h2>'
    . '<p class="mt-1 text-mic text-discret">' . e(implode(' · ', array_filter(['Creat ' . format_date($plan['created_at']), $docs[(int) $plan['doctor_id']] ?? '', $names[(int) $plan['location_id']] ?? '', $plan['valid_until'] ? 'prețuri valabile până la ' . format_date($plan['valid_until']) : '']))) . '</p>'
    . '</div><div class="flex flex-wrap gap-3">' . $actions . '</div></div>'
    . $activateBox
    . ($statusButtons !== '' ? '<div class="mb-6 rounded-panou border border-linie bg-suprafata p-4"><p class="mb-2 text-mic font-semibold text-discret">Pasul următor</p>' . $statusButtons . '</div>' : '')
    . $tiles
    . '<div class="mt-8 flex flex-col gap-8">'
    . admin_section_open('Lucrări', 'lucrari') . $tables . '</section>'
    . $itemForm
    . ($manage ? '<details class="rounded-panou border border-linie bg-suprafata p-4 md:p-6"' . ($errors !== [] && post('op') === 'detalii' ? ' open' : '') . '><summary class="cursor-pointer text-h3 font-semibold">Detaliile planului</summary><div class="mt-4">' . $metaForm . '</div></details>'
        : ($plan['notes'] ? admin_section_open('Observații', 'observatii') . '<p class="mt-2 whitespace-pre-line text-corp">' . e($plan['notes']) . '</p></section>' : ''))
    . '</div>';
admin_page($plan['title'], $body, $user);
