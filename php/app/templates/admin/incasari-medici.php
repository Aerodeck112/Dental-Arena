<?php
/**
 * /admin/incasari-medici (administrators, behind its own password, 010203 at first): for a month,
 * what each doctor's works brought in, the laboratory taken off, the percent and what the doctor
 * gets. Each doctor has a percent for each kind of work (Stomatologie, CAS, Medoc, Specialist); each work's percent, kind
 * and laboratory can be changed here; so can the rules (the thresholds of the month, the kind of
 * each service, the general percents) and the password.
 */
declare(strict_types=1);

$back = '/admin/incasari-medici';
$error = null;
session_begin();

// ── The password of the page ──
if (is_post() && post('op') === 'parola') {
    csrf_check();
    $tries = array_filter((array) ($_SESSION['plata_medici_greseli'] ?? []), static fn ($t) => $t > time() - 600);
    if (count($tries) >= 5) {
        $error = 'Prea multe încercări. Așteptați 10 minute.';
    } elseif (payout_pin_check(trim(post('pin')))) {
        $_SESSION['plata_medici'] = time();
        unset($_SESSION['plata_medici_greseli']);
        audit('incasari-medici', 'deschis');
        redirect(admin_safe_return(post('inapoi')) ?? $back);
    } else {
        $tries[] = time();
        $_SESSION['plata_medici_greseli'] = array_values($tries);
        audit('incasari-medici-parola-gresita', '');
        $error = 'Parola nu este corectă.';
    }
}
if (!payout_unlocked()) {
    $body = admin_header('Încasări medici', 'Calculul pe medici: ce s-a încasat din lucrările lor și cât le revine.')
        . '<form method="post" novalidate class="flex max-w-sm flex-col gap-4 rounded-panou border border-linie bg-suprafata p-6">' . csrf_field()
        . '<input type="hidden" name="op" value="parola"><input type="hidden" name="inapoi" value="' . e($_SERVER['REQUEST_URI'] ?? $back) . '">'
        . '<p class="flex items-center gap-2 text-corp font-semibold">' . icon('lock', 18) . 'Secțiune cu parolă</p>'
        . text_field('pin', 'Parola secțiunii', ['type' => 'password', 'inputmode' => 'numeric', 'autocomplete' => 'off', 'error' => $error, 'attrs' => ['autofocus' => true]])
        . '<div><button type="submit" class="' . e(btn('primary')) . '">Deschideți</button></div></form>';
    admin_page('Încasări medici', $body, $user);
    exit;
}
$_SESSION['plata_medici'] = time();

$names = admin_clinic_names();
$allowed = array_values(array_filter(allowed_location_ids($user), static fn ($l) => isset($names[$l])));
$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', query('luna')) ? query('luna') : date('Y-m');
$clinic = admin_int(query('clinica'));
$locIds = $clinic !== null && in_array($clinic, $allowed, true) ? [$clinic] : $allowed;
$ledgers = ledger_users();
$ledgerPick = query('registru') !== '' ? query('registru') : 'comun';
$ledger = match (true) {
    $ledgerPick === 'toate' => null,
    $ledgerPick !== 'comun' && isset($ledgers[(int) $ledgerPick]) => (int) $ledgerPick,
    default => 0,
};
$filters = ['luna' => $month, 'clinica' => $clinic, 'registru' => $ledgerPick === 'comun' ? null : $ledgerPick];

$savePay = static function (array $saved): void {
    $old = setting('plata_medici');
    setting_save('plata_medici', $saved + (is_array($old) ? $old : []));
};
$rateIn = static function ($v): ?float {
    $v = trim(str_replace(',', '.', (string) $v));
    return $v === '' || !is_numeric($v) ? null : max(0, min(100, round((float) $v, 2)));
};

if (is_post()) {
    csrf_check();
    $op = post('op');
    if ($op === 'inchide') {
        unset($_SESSION['plata_medici']);
        redirect('/admin');
    }
    // A doctor's three percents (empty: the general one, or the threshold's).
    if ($op === 'medic-procente') {
        $d = (int) post('medic');
        if (db_value('SELECT 1 FROM doctors WHERE id = ?', [$d])) {
            $rules = payout_settings();
            $doctors = $rules['doctors'];
            foreach (PAY_GROUPS as $g => $label) {
                $doctors[$d][$g] = $rateIn(post("procent_{$g}"));
            }
            $savePay(['doctors' => $doctors]);
            $name = (string) db_value('SELECT public_name FROM doctors WHERE id = ?', [$d]);
            audit('incasari-medici-procente', $name . ': ' . implode(', ', array_map(static fn ($g, $l) => $l . ' ' . ($doctors[$d][$g] === null ? 'după reguli' : $doctors[$d][$g] . '%'), array_keys(PAY_GROUPS), PAY_GROUPS)));
            flash('Procentele pentru ' . $name . ' au fost salvate.');
        }
        redirect(admin_url($back, $filters + ['medic' => $d]) . '#medic-' . $d);
    }
    // The percent, the kind and the laboratory of the works of a doctor.
    if ($op === 'linii') {
        $changed = 0;
        foreach ((array) ($_POST['rate'] ?? []) as $pid => $rate) {
            $proc = db_one('SELECT * FROM procedures WHERE id = ?', [(int) $pid]);
            if ($proc === null || !in_array((int) $proc['location_id'], $allowed, true)) {
                continue;
            }
            $group = (string) ($_POST['grup'][$pid] ?? '');
            $row = ['doctor_rate' => $rateIn($rate), 'pay_group' => isset(PAY_GROUPS[$group]) ? $group : null];
            try {
                $lab = parse_lei((string) ($_POST['lab'][$pid] ?? ''));
                $row['lab_cost'] = max(0, (int) ($lab ?? 0));
            } catch (InvalidArgumentException $e) {
                $error = 'Laboratorul la „' . $proc['name'] . '”: ' . $e->getMessage();
                continue;
            }
            $row['lab_id'] = lab_resolve((string) ($_POST['lab_id'][$pid] ?? ''), '');
            $old = ['doctor_rate' => $proc['doctor_rate'] !== null ? (float) $proc['doctor_rate'] : null, 'pay_group' => $proc['pay_group'], 'lab_cost' => (int) $proc['lab_cost'], 'lab_id' => $proc['lab_id'] !== null ? (int) $proc['lab_id'] : null];
            if ($row != $old) {
                db_update('procedures', $row + ['updated_at' => now_sql()], 'id = :id', ['id' => (int) $proc['id']]);
                audit('incasari-medici-lucrare', $proc['name'] . ': ' . ($row['pay_group'] !== null ? PAY_GROUPS[$row['pay_group']] . ', ' : '') . 'procent ' . ($row['doctor_rate'] === null ? 'după reguli' : $row['doctor_rate'] . '%') . ', laborator ' . lei($row['lab_cost']), null, (int) $proc['patient_id']);
                $changed++;
            }
        }
        if ($error === null) {
            flash($changed > 0 ? count_ro($changed, 'O lucrare a fost schimbată', 'lucrări au fost schimbate') . '.' : 'Nimic de schimbat.');
            redirect(admin_url($back, $filters + ['medic' => (int) post('medic')]) . '#medic-' . (int) post('medic'));
        }
    }
    // The rules and the password.
    if ($op === 'reguli') {
        $tiers = [];
        foreach ((array) ($_POST['prag_de'] ?? []) as $i => $from) {
            $r = trim(str_replace(',', '.', (string) ($_POST['prag_procent'][$i] ?? '')));
            if (trim((string) $from) !== '' && $r !== '' && is_numeric(str_replace(['.', ' '], '', (string) $from)) && is_numeric($r)) {
                $tiers[] = [(int) str_replace(['.', ' '], '', (string) $from), (float) $r];
            }
        }
        $groups = [];
        foreach ((array) ($_POST['grup_serviciu'] ?? []) as $cat => $g) {
            if (isset(PAY_GROUPS[(string) $g])) {
                $groups[(int) $cat] = (string) $g;
            }
        }
        $categoryRates = [];
        foreach ((array) ($_POST['procent_serviciu'] ?? []) as $cat => $r) {
            if ($rateIn((string) $r) !== null) {
                $categoryRates[(int) $cat] = $rateIn((string) $r);
            }
        }
        $saved = ['tiers' => $tiers ?: [[0, 30], [30000, 45]], 'mode' => post('mod') === 'progresiv' ? 'progresiv' : 'tot', 'groups' => $groups, 'category_rates' => $categoryRates, 'rev' => 3,
            'defaults' => ['cas' => $rateIn(post('general_cas')), 'medoc' => $rateIn(post('general_medoc')), 'specialist' => $rateIn(post('general_specialist'))], 'special' => []];
        $newPin = trim(post('pin_nou'));
        if ($newPin !== '') {
            if (!preg_match('/^\S{4,32}$/', $newPin)) {
                $error = 'Parola nouă: cel puțin 4 caractere, fără spații.';
            } else {
                $saved['pin_hash'] = password_hash($newPin, PASSWORD_DEFAULT);
            }
        }
        if ($error === null) {
            $savePay($saved);
            audit('incasari-medici-reguli', 'praguri ' . implode(', ', array_map(static fn ($t) => 'de la ' . number_format($t[0], 0, ',', '.') . ' lei: ' . $t[1] . '%', $saved['tiers'])) . '; CAS ' . ($saved['defaults']['cas'] ?? '—') . '%, Medoc ' . ($saved['defaults']['medoc'] ?? '—') . '%, specialist ' . ($saved['defaults']['specialist'] === null ? 'pragul' : $saved['defaults']['specialist'] . '%') . ($newPin !== '' ? '; parolă nouă' : ''));
            flash('Regulile au fost salvate.' . ($newPin !== '' ? ' Parola secțiunii e schimbată.' : ''));
            redirect(admin_url($back, $filters) . '#reguli');
        }
    }
}

$rules = payout_settings();
$data = payout_month($month, $locIds, $ledger);
$labOptions = labs_list();
$money = static fn (int $b) => e(lei($b));
$pct = static fn (float $r) => rtrim(rtrim(number_format($r, 2, ',', ''), '0'), ',') . '%';
$num = static fn (?float $r) => $r === null ? '' : rtrim(rtrim(number_format($r, 2, ',', ''), '0'), ',');

// ── Filters ──
$clinicOptions = ['' => count($allowed) > 1 ? 'Ambele clinici' : ($names[$allowed[0] ?? 0] ?? '')];
foreach ($allowed as $l) {
    $clinicOptions[(string) $l] = $names[$l];
}
$ledgerOptions = ['comun' => 'Registrul comun', 'toate' => 'Toate registrele'] + array_combine(array_map('strval', array_keys($ledgers)), array_map(static fn ($id) => ledger_label((int) $id), array_keys($ledgers)));
$form = '<form method="get" class="mb-6 grid gap-4 rounded-panou border border-linie bg-suprafata p-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end print:hidden">'
    . text_field('luna', 'Luna', ['type' => 'month', 'value' => $month])
    . (count($allowed) > 1 ? select_field('clinica', 'Clinica', $clinicOptions, ['value' => (string) ($clinic ?? '')]) : '')
    . ($ledgers !== [] ? select_field('registru', 'Registrul', $ledgerOptions, ['value' => $ledgerPick, 'hint' => 'Un medic cu registru separat (care încasează singur) nu intră în cel comun.']) : '')
    . '<div class="flex gap-2"><button type="submit" class="' . e(btn('primary')) . '">' . icon('filter', 18) . 'Arătați</button>'
    . '<button type="button" data-tipareste class="' . e(btn('secondary')) . '">' . icon('printer', 18) . 'Tipăriți</button></div></form>';

// ── The doctors, side by side ──
$th = 'px-3 py-2 text-left text-mic font-semibold text-discret';
$sumRows = '';
$tot = ['share' => 0, 'paid' => 0, 'lab' => 0, 'base' => 0] + array_fill_keys(array_keys(PAY_GROUPS), 0);
foreach ($data as $d => $doc) {
    $paid = array_sum($doc['by_group']);
    $tot['share'] += $doc['share'];
    $tot['paid'] += $paid;
    $tot['lab'] += $doc['lab'];
    $tot['base'] += $doc['base'];
    $groupCells = '';
    foreach (PAY_GROUPS as $g => $label) {
        $tot[$g] += $doc['by_group'][$g];
        $groupCells .= '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . ($doc['by_group'][$g] > 0 ? $money($doc['by_group'][$g]) : '—') . '<span class="block text-mic text-discret">' . e($pct($doc['rates'][$g]['rate'])) . '</span></td>';
    }
    $sumRows .= '<tr class="border-t border-linie align-top">'
        . '<th scope="row" class="px-3 py-2 text-left"><a class="font-semibold text-link underline-offset-4 hover:underline" href="' . e(admin_url($back, $filters + ['medic' => $d])) . '#medic-' . $d . '">' . e($doc['doctor']) . '</a></th>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right text-h3 font-semibold">' . $money($doc['share']) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($paid) . '</td>'
        . $groupCells
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($doc['lab']) . '</td>'
        . '<td class="px-3 py-2 text-mic text-discret">' . ($doc['done'] ? count_ro($doc['done']['n'], 'o lucrare', 'lucrări') . ', de încasat ' . e(lei(max(0, $doc['done']['due'] - $doc['done']['paid']))) : '—') . '</td></tr>';
}
$summary = $data === [] ? '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Nicio încasare pe lucrările medicilor în această lună.</p>'
    : '<div class="relative overflow-x-auto rounded-panou border border-linie bg-suprafata"><table class="w-full min-w-[58rem] border-collapse text-corp"><thead class="bg-fundal"><tr>'
        . '<th scope="col" class="' . $th . '">Medicul</th><th scope="col" class="' . $th . ' text-right">De plată medicului</th><th scope="col" class="' . $th . ' text-right">Încasat</th>'
        . implode('', array_map(static fn ($l) => '<th scope="col" class="' . $th . ' text-right">' . e($l) . '</th>', PAY_GROUPS))
        . '<th scope="col" class="' . $th . ' text-right">Laborator</th><th scope="col" class="' . $th . '">Lucrări în lună</th></tr></thead><tbody>' . $sumRows . '</tbody>'
        . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td class="px-3 py-2">Total</td><td class="cifre px-3 py-2 text-right text-h3">' . $money($tot['share']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($tot['paid']) . '</td>'
        . implode('', array_map(static fn ($g) => '<td class="cifre px-3 py-2 text-right">' . $money($tot[$g]) . '</td>', array_keys(PAY_GROUPS)))
        . '<td class="cifre px-3 py-2 text-right">' . $money($tot['lab']) . '</td><td></td></tr></tfoot></table></div>'
        . '<p class="mt-2 text-mic text-discret">Sub fiecare sumă: procentul medicului pentru acel tip de lucrare în luna aleasă. „Lucrări în lună”: efectuate în lună și cât mai e de încasat din ele.</p>';

// ── Each doctor: the three percents and the works ──
$groupNames = PAY_GROUPS;
$details = '';
foreach ($data as $d => $doc) {
    $own = $rules['doctors'][$d] ?? [];
    $ratesForm = '<form method="post" class="flex flex-wrap items-end gap-4 border-t border-linie bg-fundal p-4 print:hidden">' . csrf_field() . '<input type="hidden" name="op" value="medic-procente"><input type="hidden" name="medic" value="' . $d . '">'
        . '<p class="w-full text-control font-medium">Procentele medicului</p>';
    foreach (PAY_GROUPS as $g => $label) {
        $fallback = $g === 'stomatologie' || $rules['defaults'][$g] === null ? 'pragul lunii (' . $pct($doc['tier_rate']) . ')' : 'general ' . $pct((float) $rules['defaults'][$g]);
        $ratesForm .= '<label class="flex flex-col gap-1"><span class="text-mic font-medium">' . e($label) . ' (%)</span>'
            . '<input name="procent_' . $g . '" value="' . e($num($own[$g] ?? null)) . '" inputmode="decimal" placeholder="' . e($fallback) . '" class="' . e(input_classes('h-control-s w-48 max-w-[12rem] flex-none cifre')) . '"></label>';
    }
    $ratesForm .= '<button type="submit" class="' . e(btn('secondary', 's')) . '">Salvați procentele</button>'
        . '<p class="w-full text-mic text-discret">Gol = după reguli (scris în câmp). Valabile pentru toate lunile.</p></form>';

    $lines = '';
    $seen = [];
    foreach ($doc['lines'] as $l) {
        $pid = (int) $l['procedure_id'];
        $first = !isset($seen[$pid]);
        $seen[$pid] = true;
        $groupSelect = '<select name="grup[' . $pid . ']" aria-label="Tipul lucrării ' . e($l['name']) . '" class="' . e(input_classes('h-control-s w-40 min-w-[10rem] flex-none text-mic')) . '"><option value="">auto: ' . e($groupNames[$l['group_auto']]) . '</option>'
            . implode('', array_map(static fn ($g, $n) => '<option value="' . $g . '"' . ((string) $l['pay_group'] === $g ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($groupNames), $groupNames)) . '</select>';
        $edit = $first
            ? '<td class="px-3 py-2"><div class="flex flex-col gap-1"><input name="lab[' . $pid . ']" value="' . e((int) $l['lab_cost'] > 0 ? lei_input((int) $l['lab_cost']) : '') . '" inputmode="decimal" aria-label="Laboratorul lucrării ' . e($l['name']) . ', lei" placeholder="0" class="' . e(input_classes('h-control-s w-28 max-w-[7rem] flex-none cifre')) . '">'
                . '<select name="lab_id[' . $pid . ']" aria-label="Laboratorul" class="' . e(input_classes('h-control-s w-36 max-w-[9rem] flex-none text-mic')) . '"><option value="">—</option>' . implode('', array_map(static fn ($id, $n) => '<option value="' . $id . '"' . ((int) $l['lab_id'] === (int) $id ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($labOptions), $labOptions)) . '</select></div></td>'
                . '<td class="px-3 py-2"><input name="rate[' . $pid . ']" value="' . e($num($l['doctor_rate'] !== null ? (float) $l['doctor_rate'] : null)) . '" inputmode="decimal" aria-label="Procentul medicului la ' . e($l['name']) . '" placeholder="' . e($num($l['rate_auto'])) . '" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"></td>'
            : '<td class="px-3 py-2 text-mic text-discret" colspan="2">ca mai sus</td>';
        $lines .= '<tr class="border-t border-linie align-top">'
            . '<td class="px-3 py-2"><a class="text-link underline-offset-4 hover:underline" href="/admin/pacienti/' . (int) $l['patient_id'] . '/proceduri">' . e(trim($l['last_name'] . ' ' . $l['first_name'])) . '</a><span class="cifre block text-mic text-discret">' . ((int) $l['from_insurer'] === 1 ? '<strong class="font-semibold text-cerneala">decontat ' . e(PROC_INSURERS[$l['method']] ?? (string) $l['method']) . '</strong>, lucrare din ' : 'încasat ') . e(date('d.m.Y', strtotime((string) $l['paid_on']))) . '</span></td>'
            . '<td class="px-3 py-2">' . e($l['name']) . ($l['tooth'] ? ' · ' . e((string) $l['tooth']) : '') . ($l['category'] ? '<span class="block text-mic text-discret">' . e((string) $l['category']) . '</span>' : '')
            . ($first ? '<span class="mt-1 block">' . $groupSelect . '</span>' : '') . '</td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($l['paid']) . ($l['lab'] > 0 ? '<span class="block text-mic text-discret">− laborator ' . $money($l['lab']) . '</span>' : '') . '</td>'
            . $edit
            . '<td class="cifre px-3 py-2 text-right"><span class="whitespace-nowrap">' . $money($l['base']) . '</span><span class="block text-mic text-discret">× ' . e($pct($l['rate'])) . '<br>' . e($groupNames[$l['group']]) . ', ' . e($l['rate_from']) . '</span></td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right font-semibold">' . $money($l['share']) . '</td></tr>';
    }
    $paid = array_sum($doc['by_group']);
    $details .= '<details id="medic-' . $d . '" class="rounded-panou border border-linie bg-suprafata"' . ((int) query('medic') === $d || count($data) === 1 ? ' open' : '') . '>'
        . '<summary class="flex cursor-pointer flex-wrap items-center justify-between gap-3 px-4 py-3"><span class="text-h3 font-semibold">' . e($doc['doctor']) . '</span>'
        . '<span class="text-corp">Încasat ' . $money($paid) . ' · laborator ' . $money($doc['lab']) . ' · <strong>de plată ' . $money($doc['share']) . '</strong></span></summary>'
        . $ratesForm
        . ($lines !== '' ? '<form method="post" class="border-t border-linie p-4">' . csrf_field() . '<input type="hidden" name="op" value="linii"><input type="hidden" name="medic" value="' . $d . '">'
            . '<p class="mb-3 text-mic text-discret">Pragul lunii: ' . $money($doc['gross']) . ' (încasat la Stomatologie și Specialist, fără CAS și Medoc, după scăderea laboratorului) → ' . e($pct($doc['tier_rate'])) . '. Tipul lucrării vine din serviciul ei; se poate schimba aici. Procentul gol = al medicului pentru acel tip; scris = doar pentru acea lucrare. Laboratorul e costul întreg al lucrării; în calcul intră partea plătită în lună.</p>'
            . '<div class="relative overflow-x-auto"><table class="w-full min-w-[48rem] border-collapse text-corp"><thead><tr><th scope="col" class="' . $th . '">Pacientul</th><th scope="col" class="' . $th . '">Lucrarea</th><th scope="col" class="' . $th . ' text-right">Încasat</th><th scope="col" class="' . $th . '">Laboratorul lucrării</th><th scope="col" class="' . $th . '">Procent</th><th scope="col" class="' . $th . ' text-right">Baza</th><th scope="col" class="' . $th . ' text-right">Medicului</th></tr></thead><tbody>' . $lines . '</tbody>'
            . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td colspan="2" class="px-3 py-2">Total</td><td class="cifre px-3 py-2 text-right">' . $money($paid) . '<span class="block text-mic font-normal text-discret">− laborator ' . $money($doc['lab']) . '</span></td><td colspan="2"></td><td class="cifre px-3 py-2 text-right">' . $money($doc['base']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($doc['share']) . '</td></tr></tfoot></table></div>'
            . '<p class="mt-3 print:hidden"><button type="submit" class="' . e(btn('primary')) . '">Salvați tipurile, procentele și laboratoarele</button></p></form>'
            : '<p class="border-t border-linie p-4 text-corp text-discret">Nicio încasare pe lucrările lui în această lună.</p>')
        . '</details>';
}

// ── The rules ──
$tierRows = '';
foreach (array_merge($rules['tiers'], [['', ''], ['', '']]) as $i => [$from, $r]) {
    $tierRows .= '<div class="flex flex-wrap items-center gap-2"><span class="text-corp">De la</span><input name="prag_de[' . $i . ']" value="' . e($from === '' ? '' : number_format((int) $from, 0, ',', '.')) . '" inputmode="numeric" aria-label="Pragul ' . ($i + 1) . ', de la (lei)" class="' . e(input_classes('h-control-s w-32 max-w-[8rem] flex-none cifre')) . '"><span class="text-corp">lei în lună (după laborator) →</span>'
        . '<input name="prag_procent[' . $i . ']" value="' . e($r === '' ? '' : $num((float) $r)) . '" inputmode="decimal" aria-label="Pragul ' . ($i + 1) . ', procent" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"><span class="text-corp">%</span></div>';
}
$serviceRows = '';
foreach (db_all('SELECT id, name FROM categories ORDER BY sort_order, name') as $c) {
    $g = $rules['groups'][(int) $c['id']] ?? 'stomatologie';
    $own = $rules['category_rates'][(int) $c['id']] ?? null;
    $serviceRows .= '<div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie py-1.5 first:border-t-0"><span class="min-w-0 flex-1 text-corp">' . e($c['name']) . '</span>'
        . '<span class="flex items-center gap-2"><input name="procent_serviciu[' . (int) $c['id'] . ']" value="' . e($num($own)) . '" inputmode="decimal" placeholder="—" aria-label="Procentul propriu pentru ' . e($c['name']) . '" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"><span class="text-corp">%</span></span>'
        . '<select name="grup_serviciu[' . (int) $c['id'] . ']" aria-label="Tipul pentru ' . e($c['name']) . '" class="' . e(input_classes('h-control-s w-44 max-w-[11rem] flex-none')) . '">'
        . implode('', array_map(static fn ($k, $n) => '<option value="' . $k . '"' . ($k === $g ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($groupNames), $groupNames)) . '</select></div>';
}
$rulesBox = '<details id="reguli" class="rounded-panou border border-linie bg-suprafata p-4 print:hidden"' . (post('op') === 'reguli' ? ' open' : '') . '><summary class="cursor-pointer text-h3 font-semibold">Regulile de calcul și parola</summary>'
    . '<form method="post" class="mt-4 flex flex-col gap-6">' . csrf_field() . '<input type="hidden" name="op" value="reguli">'
    . ($error !== null && post('op') === 'reguli' ? '<p role="alert" class="rounded-panou bg-carmin-pal p-3 font-medium text-carmin">' . e($error) . '</p>' : '')
    . '<fieldset class="flex flex-col gap-2"><legend class="mb-1 text-control font-medium">Pragurile lunii, pentru Stomatologie (și Specialist, dacă nu are procent general), după cât a încasat medicul în lună fără CAS și Medoc, după scăderea laboratorului</legend>' . $tierRows
    . '<p class="text-mic text-discret">Un rând gol nu se ia în seamă. Primul prag pornește de la 0.</p></fieldset>'
    . radio_group('mod', 'Cum se aplică pragul', ['tot' => ['label' => 'Pe toată suma lunii', 'description' => 'De exemplu 35.000 lei încasați: 45% din tot.'], 'progresiv' => ['label' => 'Pe tranșe', 'description' => 'De exemplu 35.000 lei: 30% din primii 30.000 și 45% din ultimii 5.000.']], ['value' => $rules['mode']])
    . '<div class="grid gap-4 sm:grid-cols-2">'
    . text_field('general_cas', 'CAS: procentul general (%)', ['value' => $num($rules['defaults']['cas']), 'inputmode' => 'decimal', 'hint' => 'Pentru medicii fără procent CAS propriu. Gol = pragul lunii.'])
    . text_field('general_medoc', 'Medoc: procentul general (%)', ['value' => $num($rules['defaults']['medoc']), 'inputmode' => 'decimal', 'hint' => 'Pentru medicii fără procent Medoc propriu. Gol = pragul lunii.'])
    . text_field('general_specialist', 'Specialist: procentul general (%)', ['value' => $num($rules['defaults']['specialist']), 'inputmode' => 'decimal', 'optional' => true, 'hint' => 'Pentru medicii fără procent de specialist propriu. Gol = pragul lunii.'])
    . '</div>'
    . '<fieldset><legend class="mb-1 text-control font-medium">Tipul fiecărui serviciu și procentul lui propriu</legend><p class="mb-2 text-mic text-discret">Procentul propriu (de exemplu Ortodonție 65%) se aplică tuturor medicilor, înaintea procentelor lor; gol = după tipul serviciului.</p><div class="rounded-panou border border-linie px-3">' . $serviceRows . '</div>'
    . '<p class="mt-1 text-mic text-discret">Lucrările fără serviciu (de exemplu din lista Luduș) sunt Stomatologie; tipul se poate schimba pe fiecare lucrare.</p></fieldset>'
    . text_field('pin_nou', 'Parola nouă a secțiunii', ['type' => 'password', 'optional' => true, 'autocomplete' => 'new-password', 'hint' => 'Gol = rămâne cea de acum.', 'class' => 'max-w-xs'])
    . '<div><button type="submit" class="' . e(btn('primary')) . '">Salvați regulile</button></div></form></details>';

$body = admin_header('Încasări medici: ' . RO_MONTHS[(int) substr($month, 5, 2) - 1] . ' ' . substr($month, 0, 4),
        'Din fiecare sumă încasată pe lucrarea unui medic se scade laboratorul; medicul primește procentul din rest, după tipul lucrării: Stomatologie, CAS, Medoc sau Specialist.',
        '<form method="post" class="print:hidden">' . csrf_field() . '<input type="hidden" name="op" value="inchide"><button type="submit" class="' . e(btn('secondary')) . '">' . icon('lock', 18) . 'Închideți secțiunea</button></form>')
    . ($error !== null && post('op') === 'linii' ? '<p role="alert" class="mb-4 rounded-panou bg-carmin-pal p-3 font-medium text-carmin">' . e($error) . '</p>' : '')
    . $form . $summary
    . '<div class="mt-8 flex flex-col gap-4">' . $details . $rulesBox . '</div>';
admin_page('Încasări medici', $body, $user);
