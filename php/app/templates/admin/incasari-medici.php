<?php
/**
 * /admin/incasari-medici (administrators, behind its own password, 010203 at first): for a month,
 * what each doctor's works brought in, the laboratory taken off, the percent and what the doctor
 * gets. The percent and the laboratory of each work can be changed here; so can the rules (the
 * thresholds of the month, the services with their own percent, such as CAS) and the password.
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

if (is_post()) {
    csrf_check();
    $op = post('op');
    if ($op === 'inchide') {
        unset($_SESSION['plata_medici']);
        redirect('/admin');
    }
    // The percent and the laboratory of the works of a doctor.
    if ($op === 'linii') {
        $changed = 0;
        foreach ((array) ($_POST['rate'] ?? []) as $pid => $rate) {
            $proc = db_one('SELECT * FROM procedures WHERE id = ?', [(int) $pid]);
            if ($proc === null || !in_array((int) $proc['location_id'], $allowed, true)) {
                continue;
            }
            $rate = trim(str_replace(',', '.', (string) $rate));
            $row = ['doctor_rate' => $rate === '' ? null : max(0, min(100, round((float) $rate, 2)))];
            try {
                $lab = parse_lei((string) ($_POST['lab'][$pid] ?? ''));
                $row['lab_cost'] = max(0, (int) ($lab ?? 0));
            } catch (InvalidArgumentException $e) {
                $error = 'Laboratorul la „' . $proc['name'] . '”: ' . $e->getMessage();
                continue;
            }
            $row['lab_id'] = lab_resolve((string) ($_POST['lab_id'][$pid] ?? ''), (string) ($_POST['lab_new'][$pid] ?? ''));
            $old = ['doctor_rate' => $proc['doctor_rate'] !== null ? (float) $proc['doctor_rate'] : null, 'lab_cost' => (int) $proc['lab_cost'], 'lab_id' => $proc['lab_id'] !== null ? (int) $proc['lab_id'] : null];
            if ($row != $old) {
                db_update('procedures', $row + ['updated_at' => now_sql()], 'id = :id', ['id' => (int) $proc['id']]);
                audit('incasari-medici-lucrare', $proc['name'] . ': procent ' . ($row['doctor_rate'] === null ? 'după reguli' : $row['doctor_rate'] . '%') . ', laborator ' . lei($row['lab_cost']), null, (int) $proc['patient_id']);
                $changed++;
            }
        }
        if ($error === null) {
            flash($changed > 0 ? count_ro($changed, 'O lucrare a fost schimbată', 'lucrări au fost schimbate') . '.' : 'Nimic de schimbat.');
            redirect(admin_url($back, $filters) . '#medic-' . (int) post('medic'));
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
        $special = [];
        foreach ((array) ($_POST['special_cat'] ?? []) as $i => $cat) {
            $r = trim(str_replace(',', '.', (string) ($_POST['special_procent'][$i] ?? '')));
            if ((int) $cat > 0 && is_numeric($r)) {
                $special[] = ['category_id' => (int) $cat, 'rate' => (float) $r];
            }
        }
        $saved = setting('plata_medici');
        $saved = is_array($saved) ? $saved : [];
        $saved = ['tiers' => $tiers ?: [[0, 30], [30000, 45]], 'mode' => post('mod') === 'progresiv' ? 'progresiv' : 'tot', 'special' => $special] + $saved;
        $newPin = trim(post('pin_nou'));
        if ($newPin !== '') {
            if (!preg_match('/^\S{4,32}$/', $newPin)) {
                $error = 'Parola nouă: cel puțin 4 caractere, fără spații.';
            } else {
                $saved['pin_hash'] = password_hash($newPin, PASSWORD_DEFAULT);
            }
        }
        if ($error === null) {
            setting_save('plata_medici', $saved);
            audit('incasari-medici-reguli', 'praguri ' . implode(', ', array_map(static fn ($t) => 'de la ' . number_format($t[0], 0, ',', '.') . ' lei: ' . $t[1] . '%', $saved['tiers'])) . ($newPin !== '' ? '; parolă nouă' : ''));
            flash('Regulile au fost salvate.' . ($newPin !== '' ? ' Parola secțiunii e schimbată.' : ''));
            redirect(admin_url($back, $filters) . '#reguli');
        }
    }
}

$rules = payout_settings();
$data = payout_month($month, $locIds, $ledger);
$labOptions = labs_list();
$specialNames = array_column(db_all('SELECT id, name FROM categories'), 'name', 'id');
$money = static fn (int $b) => e(lei($b));
$pct = static fn (float $r) => rtrim(rtrim(number_format($r, 2, ',', ''), '0'), ',') . '%';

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
$tot = ['gross' => 0, 'special' => 0, 'lab' => 0, 'base' => 0, 'share' => 0];
foreach ($data as $d => $doc) {
    $tot['gross'] += $doc['gross'];
    $tot['special'] += $doc['special_gross'];
    $tot['lab'] += $doc['lab'];
    $tot['base'] += $doc['base'];
    $tot['share'] += $doc['share'];
    $sumRows .= '<tr class="border-t border-linie">'
        . '<th scope="row" class="px-3 py-2 text-left"><a class="font-semibold text-link underline-offset-4 hover:underline" href="#medic-' . $d . '">' . e($doc['doctor']) . '</a></th>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right text-h3 font-semibold">' . $money($doc['share']) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($doc['gross'] + $doc['special_gross']) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . ($doc['special_gross'] > 0 ? $money($doc['special_gross']) : '—') . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($doc['lab']) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($doc['base']) . '</td>'
        . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . e($pct($doc['tier_rate'])) . '</td>'
        . '<td class="px-3 py-2 text-mic text-discret">' . ($doc['done'] ? count_ro($doc['done']['n'], 'o lucrare', 'lucrări') . ', de încasat ' . e(lei(max(0, $doc['done']['due'] - $doc['done']['paid']))) : '—') . '</td></tr>';
}
$summary = $data === [] ? '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Nicio încasare pe lucrările medicilor în această lună.</p>'
    : '<div class="relative overflow-x-auto rounded-panou border border-linie bg-suprafata"><table class="w-full min-w-[54rem] border-collapse text-corp"><thead class="bg-fundal"><tr>'
        . '<th scope="col" class="' . $th . '">Medicul</th><th scope="col" class="' . $th . ' text-right">De plată medicului</th><th scope="col" class="' . $th . ' text-right">Încasat</th><th scope="col" class="' . $th . ' text-right">Din care CAS</th><th scope="col" class="' . $th . ' text-right">Laborator</th><th scope="col" class="' . $th . ' text-right">Baza</th><th scope="col" class="' . $th . ' text-right">Pragul</th><th scope="col" class="' . $th . '">Lucrări în lună</th></tr></thead><tbody>' . $sumRows . '</tbody>'
        . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td class="px-3 py-2">Total</td><td class="cifre px-3 py-2 text-right text-h3">' . $money($tot['share']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($tot['gross'] + $tot['special']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($tot['special']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($tot['lab']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($tot['base']) . '</td><td></td><td></td></tr></tfoot></table></div>'
        . '<p class="mt-2 text-mic text-discret">„Din care CAS”: lucrările serviciilor cu procent propriu. „Pragul”: procentul lunii, după încasatul fără ele. „Lucrări în lună”: efectuate în lună și cât mai e de încasat din ele.</p>';

// ── Each doctor's works ──
$details = '';
foreach ($data as $d => $doc) {
    $lines = '';
    $seen = [];
    foreach ($doc['lines'] as $l) {
        $pid = (int) $l['procedure_id'];
        $first = !isset($seen[$pid]);
        $seen[$pid] = true;
        $from = match ($l['rate_from']) { 'lucrare' => 'pe lucrare', 'special' => 'special', default => 'prag' };
        $edit = $first
            ? '<td class="px-3 py-2"><div class="flex flex-col gap-1"><input name="lab[' . $pid . ']" value="' . e((int) $l['lab_cost'] > 0 ? lei_input((int) $l['lab_cost']) : '') . '" inputmode="decimal" aria-label="Laboratorul lucrării ' . e($l['name']) . ', lei" placeholder="0" class="' . e(input_classes('h-control-s w-28 max-w-[7rem] flex-none cifre')) . '">'
                . '<select name="lab_id[' . $pid . ']" aria-label="Laboratorul" class="' . e(input_classes('h-control-s w-36 max-w-[9rem] flex-none text-mic')) . '"><option value="">—</option>' . implode('', array_map(static fn ($id, $n) => '<option value="' . $id . '"' . ((int) $l['lab_id'] === (int) $id ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($labOptions), $labOptions)) . '</select></div></td>'
                . '<td class="px-3 py-2"><input name="rate[' . $pid . ']" value="' . e($l['doctor_rate'] !== null ? rtrim(rtrim(number_format((float) $l['doctor_rate'], 2, ',', ''), '0'), ',') : '') . '" inputmode="decimal" aria-label="Procentul medicului la ' . e($l['name']) . '" placeholder="' . e(rtrim(rtrim(number_format($l['special'] ?? $doc['tier_rate'], 2, ',', ''), '0'), ',')) . '" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"></td>'
            : '<td class="px-3 py-2 text-mic text-discret" colspan="2">ca mai sus</td>';
        $lines .= '<tr class="border-t border-linie align-top">'
            . '<td class="cifre whitespace-nowrap px-3 py-2">' . e(date('d.m.Y', strtotime((string) $l['paid_on']))) . '</td>'
            . '<td class="px-3 py-2"><a class="text-link underline-offset-4 hover:underline" href="/admin/pacienti/' . (int) $l['patient_id'] . '/proceduri">' . e(trim($l['last_name'] . ' ' . $l['first_name'])) . '</a></td>'
            . '<td class="px-3 py-2">' . e($l['name']) . ($l['tooth'] ? ' · ' . e((string) $l['tooth']) : '') . ($l['category'] ? '<span class="block text-mic text-discret">' . e((string) $l['category']) . '</span>' : '') . '</td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($l['paid']) . ($l['lab'] > 0 ? '<span class="block text-mic text-discret">− laborator ' . $money($l['lab']) . '</span>' : '') . '</td>'
            . $edit
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right">' . $money($l['base']) . '<span class="block text-mic text-discret">× ' . e($pct($l['rate'])) . ' (' . $from . ')</span></td>'
            . '<td class="cifre whitespace-nowrap px-3 py-2 text-right font-semibold">' . $money($l['share']) . '</td></tr>';
    }
    $details .= '<details id="medic-' . $d . '" class="rounded-panou border border-linie bg-suprafata"' . ((int) query('medic') === $d || count($data) === 1 ? ' open' : '') . '>'
        . '<summary class="flex cursor-pointer flex-wrap items-center justify-between gap-3 px-4 py-3"><span class="text-h3 font-semibold">' . e($doc['doctor']) . '</span>'
        . '<span class="text-corp">Încasat ' . $money($doc['gross'] + $doc['special_gross']) . ' · laborator ' . $money($doc['lab']) . ' · <strong>de plată ' . $money($doc['share']) . '</strong></span></summary>'
        . ($lines !== '' ? '<form method="post" class="border-t border-linie p-4">' . csrf_field() . '<input type="hidden" name="op" value="linii"><input type="hidden" name="medic" value="' . $d . '">'
            . '<p class="mb-3 text-mic text-discret">Pragul lunii: încasat ' . $money($doc['gross']) . ' (fără lucrările cu procent special) → ' . e($pct($doc['tier_rate'])) . '. Procentul gol = după reguli; scris = doar pentru acea lucrare. Laboratorul e costul întreg al lucrării; în calcul intră partea plătită în lună.</p>'
            . '<div class="relative overflow-x-auto"><table class="w-full min-w-[56rem] border-collapse text-corp"><thead><tr><th scope="col" class="' . $th . '">Încasat pe</th><th scope="col" class="' . $th . '">Pacientul</th><th scope="col" class="' . $th . '">Lucrarea</th><th scope="col" class="' . $th . ' text-right">Încasat</th><th scope="col" class="' . $th . '">Laboratorul lucrării</th><th scope="col" class="' . $th . '">Procent</th><th scope="col" class="' . $th . ' text-right">Baza</th><th scope="col" class="' . $th . ' text-right">Medicului</th></tr></thead><tbody>' . $lines . '</tbody>'
            . '<tfoot><tr class="border-t-2 border-cerneala font-semibold"><td colspan="3" class="px-3 py-2">Total</td><td class="cifre px-3 py-2 text-right">' . $money($doc['gross'] + $doc['special_gross']) . '<span class="block text-mic font-normal text-discret">− laborator ' . $money($doc['lab']) . '</span></td><td colspan="2"></td><td class="cifre px-3 py-2 text-right">' . $money($doc['base']) . '</td><td class="cifre px-3 py-2 text-right">' . $money($doc['share']) . '</td></tr></tfoot></table></div>'
            . '<p class="mt-3 print:hidden"><button type="submit" class="' . e(btn('primary')) . '">Salvați procentele și laboratoarele</button></p></form>'
            : '<p class="border-t border-linie p-4 text-corp text-discret">Nicio încasare pe lucrările lui în această lună.</p>')
        . '</details>';
}

// ── The rules ──
$tierRows = '';
foreach (array_merge($rules['tiers'], [['', ''], ['', '']]) as $i => [$from, $r]) {
    $tierRows .= '<div class="flex flex-wrap items-center gap-2"><span class="text-corp">De la</span><input name="prag_de[' . $i . ']" value="' . e($from === '' ? '' : number_format((int) $from, 0, ',', '.')) . '" inputmode="numeric" aria-label="Pragul ' . ($i + 1) . ', de la (lei)" class="' . e(input_classes('h-control-s w-32 max-w-[8rem] flex-none cifre')) . '"><span class="text-corp">lei încasați în lună →</span>'
        . '<input name="prag_procent[' . $i . ']" value="' . e($r === '' ? '' : rtrim(rtrim(number_format((float) $r, 2, ',', ''), '0'), ',')) . '" inputmode="decimal" aria-label="Pragul ' . ($i + 1) . ', procent" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"><span class="text-corp">%</span></div>';
}
$catOptions = '<option value="">—</option>' . implode('', array_map(static fn ($c) => '<option value="' . (int) $c['id'] . '">' . e($c['name']) . '</option>', db_all('SELECT id, name FROM categories ORDER BY sort_order, name')));
$specialRows = '';
foreach (array_merge($rules['special'], [['category_id' => 0, 'rate' => ''], ['category_id' => 0, 'rate' => '']]) as $i => $x) {
    $specialRows .= '<div class="flex flex-wrap items-center gap-2"><select name="special_cat[' . $i . ']" aria-label="Serviciul ' . ($i + 1) . '" class="' . e(input_classes('h-control-s w-80 max-w-[20rem] flex-none')) . '">' . str_replace('value="' . (int) $x['category_id'] . '"', 'value="' . (int) $x['category_id'] . '" selected', $catOptions) . '</select>'
        . '<input name="special_procent[' . $i . ']" value="' . e($x['rate'] === '' ? '' : rtrim(rtrim(number_format((float) $x['rate'], 2, ',', ''), '0'), ',')) . '" inputmode="decimal" aria-label="Procentul serviciului ' . ($i + 1) . '" class="' . e(input_classes('h-control-s w-20 max-w-[5rem] flex-none cifre')) . '"><span class="text-corp">%</span></div>';
}
$rulesBox = '<details id="reguli" class="rounded-panou border border-linie bg-suprafata p-4 print:hidden"' . (post('op') === 'reguli' ? ' open' : '') . '><summary class="cursor-pointer text-h3 font-semibold">Regulile de calcul și parola</summary>'
    . '<form method="post" class="mt-4 flex flex-col gap-6">' . csrf_field() . '<input type="hidden" name="op" value="reguli">'
    . ($error !== null && post('op') === 'reguli' ? '<p role="alert" class="rounded-panou bg-carmin-pal p-3 font-medium text-carmin">' . e($error) . '</p>' : '')
    . '<fieldset class="flex flex-col gap-2"><legend class="mb-1 text-control font-medium">Pragurile lunii (după cât a încasat medicul în lună, fără lucrările cu procent special)</legend>' . $tierRows
    . '<p class="text-mic text-discret">Un rând gol nu se ia în seamă. Primul prag pornește de la 0.</p></fieldset>'
    . radio_group('mod', 'Cum se aplică pragul', ['tot' => ['label' => 'Pe toată suma lunii', 'description' => 'De exemplu 35.000 lei încasați: 45% din tot.'], 'progresiv' => ['label' => 'Pe tranșe', 'description' => 'De exemplu 35.000 lei: 30% din primii 30.000 și 45% din ultimii 5.000.']], ['value' => $rules['mode']])
    . '<fieldset class="flex flex-col gap-2"><legend class="mb-1 text-control font-medium">Servicii cu procent propriu (de exemplu CAS: 40%)</legend>' . $specialRows . '</fieldset>'
    . text_field('pin_nou', 'Parola nouă a secțiunii', ['type' => 'password', 'optional' => true, 'autocomplete' => 'new-password', 'hint' => 'Gol = rămâne cea de acum.', 'class' => 'max-w-xs'])
    . '<div><button type="submit" class="' . e(btn('primary')) . '">Salvați regulile</button></div></form></details>';

$body = admin_header('Încasări medici: ' . RO_MONTHS[(int) substr($month, 5, 2) - 1] . ' ' . substr($month, 0, 4),
        'Din fiecare sumă încasată pe lucrarea unui medic se scade laboratorul; medicul primește procentul din rest: cel scris pe lucrare, al serviciului (CAS) sau al pragului lunii.',
        '<form method="post" class="print:hidden">' . csrf_field() . '<input type="hidden" name="op" value="inchide"><button type="submit" class="' . e(btn('secondary')) . '">' . icon('lock', 18) . 'Închideți secțiunea</button></form>')
    . ($error !== null && post('op') === 'linii' ? '<p role="alert" class="mb-4 rounded-panou bg-carmin-pal p-3 font-medium text-carmin">' . e($error) . '</p>' : '')
    . $form . $summary
    . '<div class="mt-8 flex flex-col gap-4">' . $details . $rulesBox . '</div>';
admin_page('Încasări medici', $body, $user);
