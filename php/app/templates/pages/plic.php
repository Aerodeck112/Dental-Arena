<?php
/**
 * /plic/{code}/{token}: where the QR of a sterilization label leads, for anyone who scans it (the
 * patient too): the pouch, whether it is still good, its cycle and the autoclave's report. No
 * patient data and no staff names; the staff signed in to the panel get a link to the pouch there.
 * $m: [1] the code, [2] the pouch's token (so the codes cannot be tried one after the other).
 */
declare(strict_types=1);

require_once APP_DIR . '/src/admin/sterilization.php';

$k = steril_pack($m[1]);
if ($k === null || !hash_equals((string) ($k['public_token'] ?? ''), $m[2])) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    render_page('<div class="' . CONTAINER . ' py-sectiune"><div class="mx-auto max-w-[40rem]"><h1 class="font-display text-h1">Plicul nu a fost găsit</h1><p class="mt-4 text-lead text-discret">Verificați codul de pe etichetă sau întrebați la clinică.</p></div></div>',
        page_meta(['title' => 'Plic de sterilizare', 'description' => 'Plicul nu a fost găsit.', 'path' => '/plic', 'noindex' => true]));
    exit;
}
// Someone signed in to the panel who scans an unused label (with the phone's Camera app) goes to the
// pouch in the panel, to note it on the patient.
$staff = current_user();
if ($staff !== null && $k['patient_id'] === null && $k['expires_on'] >= date('Y-m-d') && in_array((int) $k['location_id'], allowed_location_ids($staff), true)) {
    redirect('/admin/sterilizare/plic/' . $k['code']);
}
$clinic = db_one('SELECT short_name, phone FROM locations WHERE id = ?', [(int) $k['location_id']]);
$expired = $k['expires_on'] < date('Y-m-d');
$state = match (true) {
    $k['patient_id'] !== null => ['bg-menta-pal text-actiune', 'check', 'Folosit pe ' . date('d.m.Y', strtotime((string) $k['used_at'])) . ', steril la deschidere.'],
    $expired => ['bg-carmin-pal text-carmin', 'alert-triangle', 'Expirat pe ' . format_date($k['expires_on']) . ': nu se mai folosește, se resterilizează.'],
    default => ['bg-menta-pal text-actiune', 'check', 'Steril, valabil până pe ' . format_date($k['expires_on']) . '.'],
};
$row = static fn (string $l, string $v) => '<div class="flex justify-between gap-4 border-t border-linie py-2 first:border-t-0"><dt class="text-discret">' . e($l) . '</dt><dd class="text-right font-medium">' . e($v) . '</dd></div>';
$body = '<div class="' . CONTAINER . ' py-sectiune"><div class="mx-auto max-w-[44rem]">'
    . '<p class="text-mic font-semibold uppercase tracking-wide text-discret">Sterilizare · Dental Arena ' . e((string) ($clinic['short_name'] ?? '')) . '</p>'
    . '<h1 class="mt-2 font-display text-h1">' . e($k['content']) . '</h1>'
    . '<p class="mt-1 text-corp text-discret">Plicul ' . e($k['code']) . '</p>'
    . '<p class="mt-6 flex items-start gap-2 rounded-panou p-4 text-lead font-semibold ' . $state[0] . '">' . icon($state[1], 22, 'mt-1 shrink-0') . e($state[2]) . '</p>'
    . '<dl class="mt-6 rounded-panou border border-linie bg-suprafata px-4 py-2 text-corp">'
    . $row('Sterilizat', format_date($k['sterilized_on']))
    . $row('Valabil până', format_date($k['expires_on']))
    . $row('Ciclul autoclavului', (string) (int) $k['cycle_no'])
    . ($k['autoclave'] !== '' ? $row('Autoclavul', $k['autoclave']) : '')
    . ($k['program'] !== '' ? $row('Programul', $k['program']) : '')
    . '</dl>'
    . (($k['report_text'] ?? null) !== null ? steril_report_html(['report_text' => $k['report_text'], 'report_name' => $k['report_name'], 'report_at' => $k['report_at']])
        : '<p class="mt-6 text-corp text-discret">Raportul autoclavului pentru acest ciclu nu e atașat încă.</p>')
    . '<p class="mt-8 text-mic text-discret">Instrumentele din acest plic au fost sterilizate la autoclav, în clinica Dental Arena. Pentru întrebări: '
    . e((string) ($clinic['short_name'] ?? 'clinica')) . ($clinic && $clinic['phone'] ? ', <a class="text-link underline" href="' . e(tel_href((string) $clinic['phone'])) . '">' . e((string) $clinic['phone']) . '</a>' : '') . '.</p>'
    . ($staff !== null ? '<p class="mt-4"><a class="' . e(btn('secondary')) . '" href="/admin/sterilizare/plic/' . e($k['code']) . '">Deschideți plicul în panou</a></p>' : '')
    . '</div></div>';
header('X-Robots-Tag: noindex');
render_page($body, page_meta(['title' => 'Plic de sterilizare ' . $k['code'], 'description' => 'Plicul de sterilizare ' . $k['code'] . ' și raportul autoclavului.', 'path' => '/plic/' . $k['code'], 'noindex' => true]));
