<?php
/**
 * /admin/sterilizare/{id}/raport: a cycle of the autoclave and its report (the .txt file the
 * autoclave gives): the result, the highest temperature and pressure, the lines and the whole
 * text; the file downloaded as it was read, or replaced with another.
 */
declare(strict_types=1);

require_once APP_DIR . '/src/admin/sterilization.php';

$c = db_one('SELECT c.*, u.name AS operator, r.name AS report_who FROM sterilization_cycles c LEFT JOIN users u ON u.id = c.operator_id LEFT JOIN users r ON r.id = c.report_by WHERE c.id = ?', [(int) $param]);
if ($c === null || !in_array((int) $c['location_id'], allowed_location_ids($user), true)) {
    admin_not_found($user);
}
if (query('descarca') === '1' && $c['report_text'] !== null) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($c['report_name'] ?: 'raport.txt')) . '"');
    header('Cache-Control: no-store');
    echo $c['report_text'];
    exit;
}
$names = admin_clinic_names();
$packs = db_all('SELECT code, content, patient_id FROM sterilization_packs WHERE cycle_id = ? ORDER BY pack_no', [(int) $c['id']]);
$row = static fn (string $l, string $v) => '<div class="flex justify-between gap-4 border-t border-linie py-2 first:border-t-0"><dt class="text-discret">' . e($l) . '</dt><dd class="text-right font-medium">' . $v . '</dd></div>';
$upload = '<form method="post" action="/admin/sterilizare" enctype="multipart/form-data" class="mt-6 flex flex-col gap-2 rounded-panou border border-dashed border-linie-control p-4">' . csrf_field()
    . '<input type="hidden" name="op" value="raport"><input type="hidden" name="id" value="' . (int) $c['id'] . '"><input type="hidden" name="inapoi" value="raport">'
    . field_label('field-raport', $c['report_text'] !== null ? 'Înlocuiți raportul cu alt fișier .txt' : 'Atașați raportul autoclavului (.txt)')
    . '<input id="field-raport" type="file" name="raport" accept=".txt,text/plain" required class="w-full min-w-0 max-w-full text-corp file:mr-3 file:rounded-control file:border file:border-linie-control file:bg-suprafata file:px-3 file:py-2">'
    . '<div><button type="submit" class="' . e(btn('secondary')) . '">' . icon('upload', 18) . 'Atașați</button></div></form>';
$body = '<p class="mb-4"><a href="/admin/sterilizare" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 18) . 'Sterilizare</a></p>'
    . admin_header('Ciclul ' . (int) $c['cycle_no'] . ', ' . format_date($c['sterilized_on']), ($names[(int) $c['location_id']] ?? '') . ($c['autoclave'] !== '' ? ' · ' . $c['autoclave'] : '') . ($c['program'] !== '' ? ' · ' . $c['program'] : ''),
        ($c['report_text'] !== null ? '<a href="?descarca=1" class="' . e(btn('secondary')) . '">' . icon('download', 18) . 'Descărcați .txt</a>' : '') . '<a href="/admin/sterilizare/' . (int) $c['id'] . '/etichete" class="' . e(btn('secondary')) . '">' . icon('printer', 18) . 'Etichetele</a>')
    . '<div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]"><div>'
    . '<dl class="rounded-panou border border-linie bg-suprafata px-4 py-2 text-corp">'
    . $row('Sterilizat', e(format_date($c['sterilized_on'])))
    . $row('Expiră', e(format_date($c['expires_on'])))
    . ($c['operator'] ? $row('Operator', e($c['operator'])) : '')
    . ($c['notes'] ? $row('Observații', e($c['notes'])) : '')
    . $row('Plicuri', count($packs) . ' (folosite ' . count(array_filter($packs, static fn ($k) => $k['patient_id'] !== null)) . ')')
    . '</dl>'
    . '<ul class="mt-4 flex flex-col gap-1 text-corp">' . implode('', array_map(static fn ($k) => '<li><a class="text-link underline" href="/admin/sterilizare/plic/' . e($k['code']) . '">' . e($k['code']) . '</a> · ' . e($k['content']) . '</li>', $packs)) . '</ul>'
    . $upload . '</div><div class="min-w-0">'
    . ($c['report_text'] !== null ? str_replace('<section class="mt-6"', '<section', steril_report_html($c, true)) . ($c['report_who'] ? '<p class="mt-2 text-mic text-discret">Încărcat de ' . e($c['report_who']) . '.</p>' : '')
        : '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Raportul autoclavului nu e atașat încă. Alegeți fișierul .txt al ciclului în stânga.</p>')
    . '</div></div>';
admin_page('Ciclul ' . (int) $c['cycle_no'], $body, $user);
