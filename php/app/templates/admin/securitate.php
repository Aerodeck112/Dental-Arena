<?php
/**
 * /admin/securitate: the account's two-factor login. Off: the QR code for the authenticator app
 * (or the key to type) and the first code to switch it on, then the recovery codes, shown once.
 * On: new recovery codes, the remembered computers, and switching it off (only when the rule does
 * not ask it for this account).
 */
declare(strict_types=1);

$u = db_one('SELECT * FROM users WHERE id = ?', [(int) $user['id']]);
$on = two_factor_on($u);
$required = two_factor_required($u);
$rules = security_settings();
$error = null;
session_begin();

// Switched off for this account by VITIM (Utilizatori): nothing to set up here.
if (two_factor_exempt($u)) {
    $body = admin_header('Securitate', 'Dubla autentificare a contului ' . $u['email'] . '.', '<a href="/admin/cont" class="' . e(btn('secondary')) . '">Contul meu</a>')
        . '<section class="max-w-3xl rounded-panou border border-linie bg-suprafata p-6"><h2 class="text-h3 font-semibold">Dubla autentificare e oprită pentru acest cont</h2>'
        . '<p class="mt-2 text-corp text-discret">Suportul tehnic a oprit-o: intrați doar cu e-mailul și parola, fără cod din telefon. Dacă vreți să o folosiți, cereți-i să o pornească din nou.</p></section>';
    admin_page('Securitate', $body, $user);
    return;
}

if (is_post()) {
    csrf_check();
    $op = post('op');
    if ($op === 'porneste' && !$on) {
        $secret = (string) ($_SESSION['totp_nou'] ?? '');
        $step = $secret !== '' ? totp_verify($secret, post('cod')) : null;
        if ($step === null) {
            $error = 'Codul nu este corect. Scrieți codul de acum din aplicație (se schimbă la 30 de secunde) și verificați că ora telefonului e potrivită automat.';
        } else {
            db_update('users', ['totp_secret' => secret_seal($secret), 'totp_enabled_at' => now_sql(), 'totp_last_step' => $step], 'id = :id', ['id' => (int) $u['id']]);
            unset($_SESSION['totp_nou']);
            $_SESSION['coduri_rezerva'] = recovery_codes_new((int) $u['id']);
            audit('doi-factori-pornit', (string) $u['email']);
            flash('Dubla autentificare e pornită. Păstrați codurile de rezervă de mai jos.');
            redirect('/admin/securitate#coduri');
        }
    } elseif ($on && in_array($op, ['coduri-noi', 'opreste'], true)) {
        $codeOk = totp_verify(secret_open((string) $u['totp_secret']), post('cod')) !== null;
        if (!$codeOk) {
            $error = 'Codul din aplicație nu este corect.';
        } elseif ($op === 'coduri-noi') {
            $_SESSION['coduri_rezerva'] = recovery_codes_new((int) $u['id']);
            audit('doi-factori-coduri-noi', (string) $u['email']);
            flash('Codurile de rezervă au fost schimbate; cele vechi nu mai merg.');
            redirect('/admin/securitate#coduri');
        } elseif (!$required && password_verify((string) ($_POST['parola'] ?? ''), (string) $u['password_hash'])) {
            two_factor_reset((int) $u['id']);
            audit('doi-factori-oprit', (string) $u['email']);
            flash('Dubla autentificare e oprită.', 'info');
            redirect('/admin/securitate');
        } else {
            $error = $required ? 'Pentru contul dumneavoastră dubla autentificare e obligatorie.' : 'Parola nu este corectă.';
        }
    } elseif ($op === 'uita-dispozitiv') {
        db_run('DELETE FROM user_devices WHERE id = ? AND user_id = ?', [(int) post('id'), (int) $u['id']]);
        flash('Calculatorul nu mai e ținut minte: la următoarea intrare cere codul.', 'info');
        redirect('/admin/securitate#calculatoare');
    } elseif ($op === 'uita-toate') {
        devices_forget((int) $u['id']);
        flash('Niciun calculator nu mai e ținut minte.', 'info');
        redirect('/admin/securitate#calculatoare');
    }
}

$box = static fn (string $title, string $inner, string $id = '') => '<section' . ($id !== '' ? ' id="' . $id . '"' : '') . ' class="rounded-panou border border-linie bg-suprafata p-6"><h2 class="text-h3 font-semibold">' . e($title) . '</h2>' . $inner . '</section>';
$errorHtml = $error !== null ? '<p role="alert" class="mt-4 rounded-panou border-2 border-carmin bg-carmin-pal p-3 text-corp">' . e($error) . '</p>' : '';
$codeField = static fn (string $id) => '<div class="flex flex-col gap-1.5"><label for="' . $id . '" class="text-control font-medium">Codul de acum din aplicație</label>'
    . '<input id="' . $id . '" name="cod" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" class="' . e(input_classes('h-control w-40 text-center font-display text-[1.25rem] tracking-[0.2em] cifre')) . '"></div>';

$sections = [];
// The recovery codes just made: once.
$fresh = $_SESSION['coduri_rezerva'] ?? null;
unset($_SESSION['coduri_rezerva']);
if (is_array($fresh)) {
    $sections[] = $box('Codurile de rezervă', '<p class="mt-2 text-corp">Notați-le pe hârtie sau tipăriți-le și păstrați-le într-un loc sigur. Fiecare merge <strong>o singură dată</strong>, în locul codului de pe telefon (de exemplu dacă pierdeți telefonul). <strong>Nu le mai vedeți după ce părăsiți pagina.</strong></p>'
        . '<ol class="mt-4 grid grid-cols-2 gap-2 font-mono text-[1.0625rem] sm:grid-cols-5">' . implode('', array_map(static fn ($c) => '<li class="rounded-control border border-linie bg-fundal px-3 py-2 text-center">' . e($c) . '</li>', $fresh)) . '</ol>'
        . '<p class="mt-4 print:hidden"><button type="button" data-tipareste class="' . e(btn('secondary')) . '">' . icon('printer', 18) . 'Tipăriți codurile</button></p>', 'coduri');
}

if (!$on) {
    $secret = (string) ($_SESSION['totp_nou'] ?? '');
    if ($secret === '') {
        $secret = totp_new_secret();
        $_SESSION['totp_nou'] = $secret;
    }
    $qr = qr_svg(totp_uri((string) $u['email'], $secret), 220) ?? '';
    $sections[] = $box('Porniți dubla autentificare',
        '<p class="mt-2 text-corp text-discret">' . ($required ? 'Pentru contul dumneavoastră e <strong class="text-cerneala">obligatorie</strong> (regula clinicii). ' : '') . 'După parolă, panoul vă va cere și un cod de 6 cifre din telefon. Cine află parola tot nu poate intra fără telefonul dumneavoastră.</p>'
        . $errorHtml
        . '<ol class="mt-5 flex flex-col gap-5 text-corp">'
        . '<li><strong>1. Instalați pe telefon o aplicație de autentificare</strong>, gratuită: Google Authenticator sau Microsoft Authenticator (din Google Play sau App Store).</li>'
        . '<li><strong>2. În aplicație: „+” → „Scanați un cod QR”</strong> și scanați codul de mai jos.'
        . '<div class="mt-3 flex flex-wrap items-center gap-6"><div class="size-[220px] rounded-panou border border-linie bg-white p-2 [&_svg]:size-full">' . $qr . '</div>'
        . '<div class="min-w-0 text-mic text-discret"><p>Nu puteți scana? Alegeți „Introduceți o cheie” și scrieți:</p><p class="mt-1 break-all font-mono text-[1rem] text-cerneala select-all">' . e(trim(chunk_split($secret, 4, ' '))) . '</p><p class="mt-1">Numele contului: Dental Arena, ' . e((string) $u['email']) . '; tipul: după timp.</p></div></div></li>'
        . '<li><strong>3. Scrieți codul de 6 cifre</strong> pe care îl arată acum aplicația:'
        . '<form method="post" novalidate class="mt-3 flex flex-wrap items-end gap-3">' . csrf_field() . '<input type="hidden" name="op" value="porneste">' . $codeField('cod-porneste')
        . '<button type="submit" class="' . e(btn('primary')) . '">' . icon('check', 18) . 'Porniți</button></form></li></ol>');
} else {
    $devices = db_all('SELECT * FROM user_devices WHERE user_id = ? AND expires_at > ? ORDER BY last_used_at DESC', [(int) $u['id'], now_sql()]);
    $left = recovery_codes_left($u);
    $sections[] = $box('Dubla autentificare e pornită',
        '<p class="mt-2 flex items-center gap-2 text-corp text-actiune">' . icon('check', 18) . 'Din ' . e(format_datetime((string) $u['totp_enabled_at'])) . '. La fiecare intrare, după parolă, se cere codul din aplicație' . ($rules['tine_minte_zile'] > 0 ? ' (pe un calculator ținut minte, o dată la ' . count_ro($rules['tine_minte_zile'], 'o zi', 'zile') . ')' : '') . '.</p>'
        . '<p class="mt-2 text-corp ' . ($left <= 2 ? 'font-semibold text-carmin' : 'text-discret') . '">Coduri de rezervă rămase: ' . $left . ' din 10.</p>'
        . $errorHtml
        . '<form method="post" novalidate class="mt-4 flex flex-wrap items-end gap-3">' . csrf_field() . '<input type="hidden" name="op" value="coduri-noi">' . $codeField('cod-coduri')
        . '<button type="submit" class="' . e(btn('secondary')) . '">Coduri de rezervă noi</button></form>'
        . ($required ? '<p class="mt-4 text-mic text-discret">Pentru contul dumneavoastră e obligatorie, nu se poate opri. Telefon nou sau pierdut: suportul tehnic (VITIM) o resetează și o porniți din nou.</p>'
            : '<details class="mt-6"><summary class="cursor-pointer text-mic text-link underline">Opriți dubla autentificare</summary>'
            . '<form method="post" novalidate class="mt-3 flex flex-wrap items-end gap-3">' . csrf_field() . '<input type="hidden" name="op" value="opreste">' . $codeField('cod-opreste')
            . text_field('parola', 'Parola', ['type' => 'password', 'autocomplete' => 'current-password', 'class' => 'w-56'])
            . '<button type="submit" class="' . e(btn('secondary')) . '">Opriți</button></form></details>'));
    $rows = '';
    foreach ($devices as $d) {
        $rows .= '<li class="flex flex-wrap items-center justify-between gap-3 border-t border-linie py-3 first:border-t-0"><div class="min-w-0"><p class="font-medium">' . e(device_label((string) $d['user_agent'])) . '</p>'
            . '<p class="text-mic text-discret">Ținut minte din ' . e(format_datetime((string) $d['created_at'])) . ' · folosit ' . e(format_datetime((string) $d['last_used_at'])) . ' · până pe ' . e(format_date(substr((string) $d['expires_at'], 0, 10))) . '</p></div>'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="op" value="uita-dispozitiv"><input type="hidden" name="id" value="' . (int) $d['id'] . '"><button type="submit" class="' . e(btn('text', 's')) . '">Uitați-l</button></form></li>';
    }
    $sections[] = $box('Calculatoarele ținute minte', $rows !== '' ? '<ul class="mt-3">' . $rows . '</ul><form method="post" class="mt-3">' . csrf_field() . '<input type="hidden" name="op" value="uita-toate"><button type="submit" class="' . e(btn('secondary', 's')) . '">Uitați-le pe toate</button></form>'
        : '<p class="mt-2 text-corp text-discret">Niciunul. La intrare, bifați „Țineți minte acest calculator” doar pe calculatorul clinicii.</p>', 'calculatoare');
}

$body = admin_header('Securitate', 'Dubla autentificare a contului ' . $u['email'] . ': parola și un cod din telefon.', '<a href="/admin/cont" class="' . e(btn('secondary')) . '">Contul meu</a>')
    . '<div class="flex max-w-3xl flex-col gap-6">' . implode('', $sections) . '</div>';
admin_page('Securitate', $body, $user);
