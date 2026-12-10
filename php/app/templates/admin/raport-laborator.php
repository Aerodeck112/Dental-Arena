<?php
/**
 * /admin/rapoarte/laborator: the laboratory works of a period, one row per work (a procedure with a
 * laboratory or a laboratory cost): the day, the patient, the work and its tooth, its kind (the
 * category of its service), the doctor, the laboratory, the laboratory's cost and the price of the
 * work. Filtered by clinic, laboratory, doctor, kind and state (done or not yet); grouped by
 * laboratory, kind, doctor or day, with a subtotal for each; the totals per laboratory, per kind and
 * per doctor below. Printed (or saved as PDF) with ?pdf=1, downloaded for Excel with ?excel=1.
 * A doctor sees their own works; the others, those of their clinics.
 */
declare(strict_types=1);

$names = admin_clinic_names();
$allowed = array_values(array_filter(allowed_location_ids($user), static fn ($l) => isset($names[$l])));
$today = date('Y-m-d');
$isDate = static fn (string $d) => DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false;

// The period: a month (default this one), a day, or from–to.
$kind = in_array(query('perioada'), ['zi', 'luna', 'interval'], true) ? query('perioada') : 'luna';
$day = $isDate(query('ziua')) ? query('ziua') : $today;
$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', query('luna')) ? query('luna') : date('Y-m');
[$from, $to] = match ($kind) {
    'zi' => [$day, $day],
    'interval' => [$isDate(query('de')) ? query('de') : date('Y-m-01'), $isDate(query('pana')) ? query('pana') : $today],
    default => ["{$month}-01", date('Y-m-t', strtotime("{$month}-01"))],
};
if ($to < $from) {
    [$from, $to] = [$to, $from];
}
$historyFrom = is_admin($user) ? null : history_from($user);
if ($historyFrom !== null && $from < $historyFrom) {
    $from = $historyFrom;
}

$clinic = admin_int(query('clinica'));
$clinicIds = $clinic !== null && in_array($clinic, $allowed, true) ? [$clinic] : $allowed;
$ownDoctor = $user['role'] === 'medic' ? (int) ($user['doctor_id'] ?? 0) : null;
$doctors = doctor_short_names();
$docName = static fn (?int $id) => $id !== null && $id > 0 ? ($doctors[$id] ?? '—') : '—';
$doctorFilter = admin_int(query('medic'));
$labs = array_map('strval', array_column(db_all('SELECT id, name FROM labs ORDER BY sort_order, name'), 'name', 'id'));
$labFilter = query('laborator') === 'fara' ? 'fara' : (isset($labs[(int) query('laborator')]) ? (string) (int) query('laborator') : '');
$categories = array_map('strval', array_column(db_all('SELECT id, name FROM categories ORDER BY sort_order, name'), 'name', 'id'));
$kindFilter = query('tip') === 'fara' ? 'fara' : (isset($categories[(int) query('tip')]) ? (string) (int) query('tip') : '');
$state = in_array(query('stare'), ['efectuate', 'neefectuate'], true) ? query('stare') : '';
// Grouped by laboratory unless asked otherwise („nu”: in the order of the days).
$group = query('grup') === 'nu' ? '' : (in_array(query('grup'), ['tip', 'medic', 'zi'], true) ? query('grup') : 'laborator');
$NO_LAB = 'Laborator nespecificat';
$NO_KIND = 'Fără serviciu din listă';

// The works: every procedure with a laboratory chosen or a laboratory cost.
$rows = [];
if ($clinicIds !== []) {
    $sql = 'SELECT p.id, p.patient_id, p.performed_on, p.name, p.tooth, p.price, p.discount, p.lab_cost, p.lab_id, p.done, p.doctor_id, p.location_id,
            p.insurer, p.insurer_amount, pt.last_name, pt.first_name, pt.file_number, c.id AS category_id, c.name AS category, lb.name AS lab_name
        FROM procedures p JOIN patients pt ON pt.id = p.patient_id
        LEFT JOIN services s ON s.id = p.service_id LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN labs lb ON lb.id = p.lab_id
        WHERE (p.lab_id IS NOT NULL OR p.lab_cost > 0) AND p.performed_on BETWEEN ? AND ? AND p.location_id IN (' . implode(',', array_map('intval', $clinicIds)) . ')';
    $params = [$from, $to];
    if ($ownDoctor !== null) {
        $sql .= ' AND p.doctor_id = ?';
        $params[] = $ownDoctor;
    } elseif ($doctorFilter !== null) {
        $sql .= ' AND p.doctor_id = ?';
        $params[] = $doctorFilter;
    }
    if ($labFilter === 'fara') {
        $sql .= ' AND p.lab_id IS NULL';
    } elseif ($labFilter !== '') {
        $sql .= ' AND p.lab_id = ?';
        $params[] = (int) $labFilter;
    }
    if ($kindFilter === 'fara') {
        $sql .= ' AND c.id IS NULL';
    } elseif ($kindFilter !== '') {
        $sql .= ' AND c.id = ?';
        $params[] = (int) $kindFilter;
    }
    if ($state !== '') {
        $sql .= ' AND p.done = ' . ($state === 'efectuate' ? 1 : 0);
    }
    foreach (db_all($sql . ' ORDER BY p.performed_on, p.id', $params) as $r) {
        $rows[] = [
            'id' => (int) $r['id'], 'patient_id' => (int) $r['patient_id'], 'day' => (string) $r['performed_on'],
            'patient' => trim($r['last_name'] . ' ' . $r['first_name']), 'file' => $r['file_number'] !== null ? (int) $r['file_number'] : null,
            'work' => (string) $r['name'], 'tooth' => (string) ($r['tooth'] ?? ''), 'kind' => $r['category'] !== null ? (string) $r['category'] : $NO_KIND,
            'doctor' => $docName($r['doctor_id'] !== null ? (int) $r['doctor_id'] : null), 'lab' => $r['lab_name'] !== null ? (string) $r['lab_name'] : $NO_LAB,
            'cost' => (int) $r['lab_cost'],
            // The work's whole value: what the patient pays and what CAS / Medoc settles.
            'value' => max(0, (int) $r['price'] - (int) $r['discount']) + ($r['insurer'] !== null ? (int) $r['insurer_amount'] : 0),
            'done' => (int) $r['done'] === 1, 'clinic' => $names[(int) $r['location_id']] ?? '',
        ];
    }
}

// Grouped (with a subtotal for each group) or in the order of the days.
$groupKey = static fn (array $r) => match ($group) {
    'laborator' => $r['lab'],
    'tip' => $r['kind'],
    'medic' => $r['doctor'],
    'zi' => format_date($r['day']),
    default => '',
};
if ($group !== '' && $group !== 'zi') {
    usort($rows, static fn ($a, $b) => [$groupKey($a) === $NO_LAB || $groupKey($a) === $NO_KIND, mb_strtolower($groupKey($a)), $a['day'], $a['id']] <=> [$groupKey($b) === $NO_LAB || $groupKey($b) === $NO_KIND, mb_strtolower($groupKey($b)), $b['day'], $b['id']]);
}
$groups = [];
foreach ($rows as $r) {
    $groups[$groupKey($r)][] = $r;
}

// The totals: all, per laboratory, per kind, per doctor (works, laboratory cost, value of the works).
$sum = static fn (array $list, string $k) => array_sum(array_column($list, $k));
$totalCost = $sum($rows, 'cost');
$totalValue = $sum($rows, 'value');
$tally = static function (array $rows, string $by): array {
    $out = [];
    foreach ($rows as $r) {
        $out[$r[$by]] ??= ['n' => 0, 'cost' => 0, 'value' => 0];
        $out[$r[$by]]['n']++;
        $out[$r[$by]]['cost'] += $r['cost'];
        $out[$r[$by]]['value'] += $r['value'];
    }
    uasort($out, static fn ($a, $b) => $b['cost'] <=> $a['cost']);
    return $out;
};
$byLab = $tally($rows, 'lab');
$byKind = $tally($rows, 'kind');
$byDoctor = $tally($rows, 'doctor');

$periodText = match (true) {
    $kind === 'luna' && $from === "{$month}-01" => RO_MONTHS[(int) substr($month, 5, 2) - 1] . ' ' . substr($month, 0, 4),
    $from === $to => format_date($from),
    default => format_date($from) . ' – ' . format_date($to),
};
$filterText = implode(', ', array_filter([
    $clinic !== null && isset($names[$clinic]) ? $names[$clinic] : (count($allowed) > 1 ? 'ambele clinici' : ($names[$allowed[0] ?? 0] ?? '')),
    $labFilter === 'fara' ? 'Laborator: nespecificat' : ($labFilter !== '' ? 'Laborator: ' . $labs[(int) $labFilter] : 'toate laboratoarele'),
    $ownDoctor !== null ? 'Medic: ' . $docName($ownDoctor) : ($doctorFilter !== null ? 'Medic: ' . $docName($doctorFilter) : 'toți medicii'),
    $kindFilter === 'fara' ? 'Tip: fără serviciu din listă' : ($kindFilter !== '' ? 'Tip: ' . $categories[(int) $kindFilter] : ''),
    $state === 'efectuate' ? 'doar efectuate' : ($state === 'neefectuate' ? 'doar neefectuate' : ''),
]));
$head = ['Data', 'Pacientul', 'Lucrarea', 'Dinte', 'Tipul', 'Medic', 'Laborator', 'Cost laborator (lei)', 'Valoarea lucrării (lei)'];

$filters = ['perioada' => $kind, 'ziua' => $kind === 'zi' ? $day : null, 'luna' => $kind === 'luna' ? $month : null, 'de' => $kind === 'interval' ? $from : null, 'pana' => $kind === 'interval' ? $to : null,
    'clinica' => $clinic, 'laborator' => $labFilter, 'medic' => $doctorFilter, 'tip' => $kindFilter, 'stare' => $state, 'grup' => $group === 'laborator' ? null : ($group === '' ? 'nu' : $group)];

// ── Excel ──
if (query('excel') === '1') {
    audit('export-raport', "Raport laborator, {$periodText}");
    $x = [[['v' => 'Raport laborator', 's' => 'b']], ["Perioada: {$periodText}"], [$filterText], [], array_map(static fn ($h) => ['v' => $h, 's' => 'b'], array_merge($head, ['Stare']))];
    foreach ($groups as $g => $list) {
        if ($group !== '') {
            $x[] = [['v' => $g, 's' => 'b']];
        }
        foreach ($list as $r) {
            $x[] = [['v' => $r['day'], 's' => 'data'], $r['patient'], $r['work'], $r['tooth'], $r['kind'], $r['doctor'], $r['lab'], ['v' => $r['cost'], 's' => 'lei'], ['v' => $r['value'], 's' => 'lei'], $r['done'] ? 'efectuată' : 'neefectuată'];
        }
        if ($group !== '') {
            $x[] = ['', '', '', '', '', '', ['v' => 'Total ' . $g, 's' => 'b'], ['v' => $sum($list, 'cost'), 's' => 'lei-b'], ['v' => $sum($list, 'value'), 's' => 'lei-b']];
        }
    }
    $x[] = [];
    $x[] = ['', '', '', '', '', '', ['v' => 'TOTAL (' . count($rows) . ' lucrări)', 's' => 'b'], ['v' => $totalCost, 's' => 'lei-b'], ['v' => $totalValue, 's' => 'lei-b']];
    foreach (['Pe laborator' => $byLab, 'Pe tip de lucrare' => $byKind, 'Pe medic' => $byDoctor] as $title => $list) {
        $x[] = [];
        $x[] = [['v' => $title, 's' => 'b'], ['v' => 'Lucrări', 's' => 'b'], ['v' => 'Cost laborator', 's' => 'b'], ['v' => 'Valoarea lucrărilor', 's' => 'b']];
        foreach ($list as $k => $t) {
            $x[] = [$k, $t['n'], ['v' => $t['cost'], 's' => 'lei'], ['v' => $t['value'], 's' => 'lei']];
        }
    }
    xlsx_download('raport-laborator-' . ($from === $to ? $from : "{$from}-{$to}") . '.xlsx', 'Laborator', $x, [11, 26, 34, 10, 22, 18, 20, 14, 14, 12]);
}

// ── The table (screen and print) ──
$th = 'px-2 py-2 text-left text-mic font-semibold text-discret';
$num = 'cifre whitespace-nowrap px-2 py-1.5 text-right';
$tableRows = '';
foreach ($groups as $g => $list) {
    if ($group !== '') {
        $tableRows .= '<tr class="bg-menta-pal print:bg-transparent"><th scope="colgroup" colspan="9" class="px-2 py-1.5 text-left font-semibold print:border-b print:border-cerneala">' . e($g) . ' <span class="font-normal text-discret">· ' . e(count_ro(count($list), 'o lucrare', 'lucrări')) . '</span></th></tr>';
    }
    foreach ($list as $r) {
        $tableRows .= '<tr class="border-t border-linie align-top">'
            . '<td class="cifre whitespace-nowrap px-2 py-1.5">' . e(date('d.m.Y', strtotime($r['day']))) . '</td>'
            . '<td class="px-2 py-1.5"><a class="text-link underline-offset-4 hover:underline print:text-cerneala print:no-underline" href="/admin/pacienti/' . $r['patient_id'] . '/proceduri">' . e($r['patient']) . '</a>' . ($r['file'] !== null ? '<span class="cifre block text-mic text-discret">fișa ' . $r['file'] . '</span>' : '') . '</td>'
            . '<td class="px-2 py-1.5">' . e($r['work']) . ($r['done'] ? '' : '<span class="block text-mic font-medium text-portocaliu">neefectuată</span>') . '</td>'
            . '<td class="cifre px-2 py-1.5">' . e($r['tooth'] !== '' ? $r['tooth'] : '—') . '</td>'
            . '<td class="px-2 py-1.5">' . e($r['kind']) . '</td>'
            . '<td class="px-2 py-1.5">' . e($r['doctor']) . '</td>'
            . '<td class="px-2 py-1.5' . ($r['lab'] === $NO_LAB ? ' text-discret' : '') . '">' . e($r['lab']) . '</td>'
            . '<td class="' . $num . '">' . e(amount_2d($r['cost'])) . '</td>'
            . '<td class="' . $num . '">' . e(amount_2d($r['value'])) . '</td></tr>';
    }
    if ($group !== '') {
        $tableRows .= '<tr class="border-t border-linie"><td colspan="7" class="px-2 py-1.5 text-right font-semibold">Total ' . e($g) . '</td><td class="' . $num . ' font-semibold">' . e(amount_2d($sum($list, 'cost'))) . '</td><td class="' . $num . ' font-semibold">' . e(amount_2d($sum($list, 'value'))) . '</td></tr>';
    }
}
$table = $rows === [] ? '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Nicio lucrare de laborator în perioada și cu filtrele alese. O lucrare intră aici când are ales laboratorul sau trecut costul laboratorului (la procedură sau în plan).</p>'
    : '<div class="relative overflow-x-auto rounded-panou border border-linie bg-suprafata print:overflow-visible print:rounded-none print:border-0"><table class="w-full min-w-[64rem] border-collapse text-corp print:min-w-0 print:text-[11px]"><thead class="bg-fundal print:bg-transparent"><tr>'
        . implode('', array_map(static fn ($h, $i) => '<th scope="col" class="' . $th . ($i >= 7 ? ' text-right' : '') . ' print:border-b-2 print:border-cerneala print:text-[11px] print:text-cerneala">' . e($h) . '</th>', $head, array_keys($head)))
        . '</tr></thead><tbody>' . $tableRows . '</tbody><tfoot><tr class="border-t-2 border-cerneala"><td colspan="7" class="px-2 py-2 text-right font-semibold">Total (' . count_ro(count($rows), 'o lucrare', 'lucrări') . ')</td>'
        . '<td class="cifre whitespace-nowrap px-2 py-2 text-right text-h3 font-semibold">' . e(amount_2d($totalCost)) . '</td><td class="cifre whitespace-nowrap px-2 py-2 text-right font-semibold">' . e(amount_2d($totalValue)) . '</td></tr></tfoot></table></div>';
$tallyBox = static fn (string $title, array $list) => '<div class="min-w-0"><h2 class="mb-2 font-semibold">' . e($title) . '</h2><table class="w-full border-collapse text-corp print:text-[11px]"><thead><tr>'
    . '<th scope="col" class="' . $th . ' pl-0"><span class="sr-only">' . e($title) . '</span></th><th scope="col" class="' . $th . ' text-right">Lucrări</th><th scope="col" class="' . $th . ' text-right">Cost lab.</th></tr></thead><tbody>'
    . implode('', array_map(static fn ($k, $t) => '<tr class="border-t border-linie"><td class="py-1 pr-2">' . e($k) . '</td><td class="cifre px-2 py-1 text-right">' . $t['n'] . '</td><td class="cifre whitespace-nowrap py-1 pl-2 text-right">' . e(lei($t['cost'])) . '</td></tr>', array_keys($list), $list))
    . '</tbody></table></div>';
$summary = $rows === [] ? '' : '<div class="mt-6 grid gap-6 md:grid-cols-3 print:grid-cols-3">' . $tallyBox('Pe laborator', $byLab) . $tallyBox('Pe tip de lucrare', $byKind) . $tallyBox('Pe medic', $byDoctor) . '</div>';

// ── PDF: the same report on A4 landscape, for printing or „Salvați ca PDF” ──
if (query('pdf') === '1') {
    audit('export-raport', "Raport laborator (tipar), {$periodText}");
    $seller = count($clinicIds) === 1 ? location_company($clinicIds[0]) : null;
    $pdf = '<div class="flex items-start justify-between gap-6 border-b-2 border-cerneala pb-3">'
        . '<p class="text-mic">Data: <span class="cifre">' . e(date('d.m.Y')) . '</span></p>'
        . '<div class="text-center"><h1 class="font-display text-[1.6rem] leading-tight">Raport laborator</h1>'
        . '<p class="text-mic font-semibold">' . e($seller !== null && $seller['legalName'] !== '' ? $seller['legalName'] : 'Dental Arena') . '</p></div>'
        . '<p class="text-mic">' . e(count_ro(count($rows), 'o lucrare', 'lucrări')) . '</p></div>'
        . '<div class="my-3 flex flex-wrap justify-between gap-3 text-mic"><p>' . e($filterText) . '</p><p class="font-semibold">Perioada: ' . e($periodText) . '</p></div>'
        . $table . $summary;
    print_page('Raport laborator ' . $periodText, $pdf, admin_url('/admin/rapoarte/laborator', $filters), true);
    exit;
}

// ── The page ──
$clinicOptions = ['' => count($allowed) > 1 ? 'Ambele clinici' : ($names[$allowed[0] ?? 0] ?? '')];
foreach ($allowed as $l) {
    $clinicOptions[(string) $l] = $names[$l];
}
$doctorOptions = ['' => 'Toți medicii'];
foreach (db_all('SELECT id FROM doctors ORDER BY sort_order, id') as $d) {
    $doctorOptions[(string) $d['id']] = $docName((int) $d['id']);
}
$form = '<form method="get" class="mb-3 grid gap-4 rounded-panou border border-linie bg-suprafata p-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">'
    . select_field('perioada', 'Perioada', ['luna' => 'O lună', 'zi' => 'O zi', 'interval' => 'De la … până la …'], ['value' => $kind])
    . '<div data-perioada="zi"' . ($kind === 'zi' ? '' : ' hidden') . '>' . text_field('ziua', 'Ziua', ['type' => 'date', 'value' => $day, 'max' => $today]) . '</div>'
    . '<div data-perioada="luna"' . ($kind === 'luna' ? '' : ' hidden') . '>' . text_field('luna', 'Luna', ['type' => 'month', 'value' => $month, 'max' => date('Y-m')]) . '</div>'
    . '<div data-perioada="interval" class="grid grid-cols-2 gap-3 lg:col-span-2"' . ($kind === 'interval' ? '' : ' hidden') . '>' . text_field('de', 'De la', ['type' => 'date', 'value' => $from]) . text_field('pana', 'Până la', ['type' => 'date', 'value' => $to]) . '</div>'
    . (count($allowed) > 1 ? select_field('clinica', 'Clinica', $clinicOptions, ['value' => (string) ($clinic ?? '')]) : '')
    . select_field('laborator', 'Laboratorul', ['' => 'Toate laboratoarele'] + $labs + ['fara' => $NO_LAB], ['value' => $labFilter])
    . ($ownDoctor === null ? select_field('medic', 'Medic', $doctorOptions, ['value' => (string) ($doctorFilter ?? '')]) : '')
    . select_field('tip', 'Tipul lucrării', ['' => 'Toate tipurile'] + $categories + ['fara' => $NO_KIND], ['value' => $kindFilter])
    . select_field('stare', 'Starea', ['' => 'Efectuate și neefectuate', 'efectuate' => 'Doar efectuate', 'neefectuate' => 'Doar neefectuate (de făcut)'], ['value' => $state])
    . select_field('grup', 'Grupat', ['laborator' => 'Pe laboratoare', 'tip' => 'Pe tipuri de lucrare', 'medic' => 'Pe medici', 'zi' => 'Pe zile', 'nu' => 'Nu (în ordinea zilelor)'], ['value' => $group === '' ? 'nu' : $group])
    . '<button type="submit" class="' . e(btn('primary', 'm', 'w-full')) . '">' . icon('filter', 18) . 'Arătați</button></form>';
$keep = ['clinica' => $clinic, 'laborator' => $labFilter, 'medic' => $doctorFilter, 'tip' => $kindFilter, 'stare' => $state, 'grup' => $filters['grup']];
$quickLink = static fn (string $label, array $p) => '<a class="' . e(btn('secondary', 's')) . '" href="' . e(admin_url('/admin/rapoarte/laborator', $p + $keep)) . '">' . e($label) . '</a>';
$quick = '<p class="mb-6 flex flex-wrap gap-2">'
    . $quickLink('Luna aceasta', ['perioada' => 'luna', 'luna' => date('Y-m')])
    . $quickLink('Luna trecută', ['perioada' => 'luna', 'luna' => date('Y-m', strtotime(date('Y-m-01') . ' -1 month'))])
    . $quickLink('Anul acesta', ['perioada' => 'interval', 'de' => date('Y-01-01'), 'pana' => $today]) . '</p>';
$actions = '<a href="' . e(admin_url('/admin/rapoarte/laborator', $filters + ['pdf' => 1])) . '" class="' . e(btn('primary')) . '">' . icon('printer', 18) . 'PDF / Tipăriți</a>'
    . '<a href="' . e(admin_url('/admin/rapoarte/laborator', $filters + ['excel' => 1])) . '" class="' . e(btn('secondary')) . '">' . icon('download', 18) . 'Excel</a>';
$tile = static fn (string $label, string $value, string $cls = '') => '<div class="' . e(cn('rounded-panou border border-linie bg-suprafata p-4', $cls)) . '"><p class="text-mic text-discret">' . e($label) . '</p><p class="mt-1 font-display text-[1.6rem] leading-tight cifre">' . e($value) . '</p></div>';
$notDone = count(array_filter($rows, static fn ($r) => !$r['done']));
$tiles = '<div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">'
    . $tile('Cost laborator', lei($totalCost), 'border-2 border-actiune bg-menta-pal')
    . $tile('Lucrări', (string) count($rows))
    . $tile('Valoarea lucrărilor', lei($totalValue))
    . $tile('Neefectuate încă', (string) $notDone) . '</div>';

$body = admin_header('Raport laborator: ' . $periodText, $filterText . '. Fiecare rând e o lucrare cu laborator (procedura din fișa pacientului), în ziua lucrării. Costul și laboratorul se trec la procedură sau în plan.', $actions)
    . '<p class="mb-4"><a href="/admin/rapoarte" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 16) . 'Rapoarte</a></p>'
    . $form . $quick . $tiles . $table . $summary
    . '<p class="mt-6 text-mic text-discret">„Valoarea lucrării” e prețul după reducere, plus ce decontează CAS / Medoc. „Laborator nespecificat”: lucrări cu cost de laborator, dar fără laboratorul ales; îl alegeți la procedură.</p>';
admin_page('Raport laborator', $body, $user);
