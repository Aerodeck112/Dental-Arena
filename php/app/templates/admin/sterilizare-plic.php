<?php
/**
 * /admin/sterilizare/plic/{code}: where the label's QR leads (scanned with the phone): the pouch,
 * its cycle, whether it is still good, and the patient it was used for; or the patient's file
 * number to note it now.
 */
declare(strict_types=1);

require_once APP_DIR . '/src/admin/sterilization.php';

$code = steril_code_from((string) $param) ?? '';
$k = $code !== '' ? steril_pack($code) : null;
if ($k === null || !in_array((int) $k['location_id'], allowed_location_ids($user), true)) {
    admin_not_found($user);
}
$error = null;
// The patient whose „Sterilizare” tab was opened in the last 3 hours in this browser: a label scanned
// with the phone's Camera app lands here, and one button notes the pouch on that patient.
session_begin();
$recent = $_SESSION['steril_pacient'] ?? null;
$current = is_array($recent) && time() - (int) ($recent['at'] ?? 0) < 3 * 3600 ? find_patient((int) ($recent['id'] ?? 0), $user) : null;
if ($current !== null && $current['anonymized_at'] !== null) {
    $current = null;
}
if (is_post() && $k['patient_id'] === null) {
    csrf_check();
    if (post('pacient') !== '') {
        $pid = (int) post('pacient');
    } else {
        $fn = admin_int(post('fisa'));
        $pid = $fn !== null ? db_value('SELECT id FROM patients WHERE file_number = ?', [$fn]) : null;
    }
    $patient = $pid ? find_patient((int) $pid, $user) : null;
    if ($patient === null) {
        $error = post('pacient') !== '' ? 'Nu găsesc pacientul.' : 'Nu găsesc pacientul cu fișa nr. ' . e(post('fisa')) . '.';
    } else {
        [$ok, $msg] = steril_use($code, $patient, $user);
        if ($ok) {
            flash($msg);
            redirect('/admin/pacienti/' . (int) $patient['id'] . '/sterilizare#plicuri');
        }
        $error = $msg;
    }
}
$expired = $k['expires_on'] < date('Y-m-d');
$patient = $k['patient_id'] !== null ? find_patient((int) $k['patient_id'], $user) : null;
$row = static fn (string $l, string $v) => '<div class="flex justify-between gap-4 border-t border-linie py-2 first:border-t-0"><dt class="text-discret">' . e($l) . '</dt><dd class="text-right font-medium">' . $v . '</dd></div>';
$state = $k['patient_id'] !== null
    ? '<p class="rounded-panou bg-adancit p-3 text-corp">Folosit pe ' . e(format_datetime((string) $k['used_at'])) . ($patient ? ', la <a class="font-semibold text-link underline" href="/admin/pacienti/' . (int) $patient['id'] . '/sterilizare#plicuri">' . e(patient_name($patient)) . '</a>' : '') . '.</p>'
    : ($expired ? '<p class="rounded-panou border-2 border-carmin bg-carmin-pal p-3 text-corp font-semibold">Expirat pe ' . e(format_date($k['expires_on'])) . ': nu se folosește, se resterilizează.</p>'
        : '<p class="rounded-panou bg-menta-pal p-3 text-corp font-semibold">Steril, bun de folosit până pe ' . e(format_date($k['expires_on'])) . '.</p>'
        . ($current !== null ? '<form method="post" class="mt-4">' . csrf_field() . '<input type="hidden" name="pacient" value="' . (int) $current['id'] . '">'
            . '<button type="submit" class="' . e(cn(btn('primary'), 'w-full sm:w-auto')) . '">' . icon('check', 18) . 'Treceți la ' . e(patient_name($current)) . ($current['file_number'] ? ' (fișa nr. ' . (int) $current['file_number'] . ')' : '') . '</button>'
            . '<p class="mt-2 text-mic text-discret">Pacientul deschis ultima dată la Sterilizare. Pentru altul, scrieți mai jos numărul fișei.</p></form>' : '')
        . '<form method="post" novalidate class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">' . csrf_field()
        . text_field('fisa', 'Folosit la pacientul cu fișa nr.', ['inputmode' => 'numeric', 'value' => post('fisa'), 'error' => $error, 'class' => 'min-w-0 sm:flex-1'])
        . '<button type="submit" class="' . e(btn('primary')) . '">Treceți la pacient</button></form>');
$body = '<p class="mb-4"><a href="/admin/sterilizare" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 18) . 'Sterilizare</a></p>'
    . admin_header($k['content'], 'Plicul ' . $code)
    . '<div class="max-w-xl">' . $state
    . '<dl class="mt-6 rounded-panou border border-linie bg-suprafata px-4 py-2 text-corp">'
    . $row('Sterilizat', e(format_date($k['sterilized_on'])))
    . $row('Expiră', e(format_date($k['expires_on'])))
    . $row('Ciclul', (string) (int) $k['cycle_no'] . ($k['autoclave'] !== '' ? ' · ' . e($k['autoclave']) : ''))
    . ($k['program'] !== '' ? $row('Programul', e($k['program'])) : '')
    . ($k['operator'] ? $row('Operator', e($k['operator'])) : '')
    . '</dl>'
    . '<p class="mt-4 flex flex-wrap gap-x-6 gap-y-2"><a class="text-link underline" href="/admin/sterilizare/' . (int) $k['cycle_id'] . '/etichete?plic=' . (int) $k['pack_no'] . '">Tipăriți din nou eticheta</a>'
    . '<a class="text-link underline" href="/admin/sterilizare/' . (int) $k['cycle_id'] . '/raport">' . ($k['report_text'] !== null ? 'Ciclul și raportul autoclavului' : 'Atașați raportul autoclavului') . '</a>'
    . '<a class="text-link underline" href="' . e(steril_public_url($k)) . '" target="_blank" rel="noopener">Pagina publică a plicului (ce vede pacientul)</a></p>'
    . steril_report_html(['report_text' => $k['report_text'], 'report_name' => $k['report_name'], 'report_at' => $k['report_at']]) . '</div>';
admin_page('Plicul ' . $code, $body, $user);
