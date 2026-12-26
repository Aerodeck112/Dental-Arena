<?php
/**
 * /admin/intrare/cod: after the right password, the 6-digit code from the authenticator app (or a
 * recovery code); „Țineți minte acest calculator” for the days of the rule.
 */
declare(strict_types=1);

$back = admin_safe_return(query('inapoi')) ?? '/admin';
if (current_user() !== null) {
    redirect($back);
}
$pending = login_pending_user();
if ($pending === null) {
    flash('Intrați cu e-mailul și parola.', 'info');
    redirect('/admin/intrare');
}
$days = security_settings()['tine_minte_zile'];
$error = null;
if (is_post()) {
    csrf_check();
    $back = admin_safe_return(post('inapoi')) ?? '/admin';
    $error = trim(post('cod')) === '' ? 'Scrieți codul din aplicație.' : login_with_code(post('cod'), $days > 0 && post('tine_minte') === '1');
    if ($error === null) {
        redirect($back);
    }
}
$body = '<div class="mx-auto mt-6 max-w-md lg:mt-16">'
    . '<a href="/" aria-label="Dental Arena, site-ul">' . logo('h-12 w-auto', true, '150px') . '</a>'
    . '<h1 class="mt-10 font-display text-h1">Codul de pe telefon</h1>'
    . '<p class="mt-2 text-corp text-discret">Deschideți aplicația de autentificare (Google Authenticator, Microsoft Authenticator…) și scrieți codul de 6 cifre de la „Dental Arena”, pentru ' . e((string) $pending['email']) . '.</p>'
    . '<form method="post" action="/admin/intrare/cod" novalidate class="mt-8 flex flex-col gap-5 rounded-panou border border-linie bg-suprafata p-6">'
    . csrf_field()
    . '<input type="hidden" name="inapoi" value="' . e($back) . '">'
    . ($error !== null ? '<p role="alert" data-autofocus tabindex="-1" class="flex items-start gap-2 rounded-panou border-2 border-carmin bg-carmin-pal p-3 text-corp">' . icon('alert-triangle', 20, 'mt-0.5 text-carmin') . e($error) . '</p>' : '')
    . '<div class="flex flex-col gap-1.5"><label for="field-cod" class="text-control font-medium">Codul</label>'
    . '<input id="field-cod" name="cod" inputmode="numeric" autocomplete="one-time-code" autofocus maxlength="11" placeholder="123 456" class="' . e(input_classes('h-control-l text-center font-display text-[1.75rem] tracking-[0.3em] cifre')) . '"></div>'
    . ($days > 0 ? checkbox_field('tine_minte', 'Țineți minte acest calculator ' . count_ro($days, 'o zi', 'zile'), ['value' => '1', 'description' => 'Doar pe calculatorul clinicii, nu pe unul străin. Pe el nu se mai cere codul în acest timp.']) : '')
    . '<button type="submit" class="' . e(btn('primary', 'l', 'w-full')) . '">' . icon('log-in', 20) . 'Intrați</button>'
    . '</form>'
    . '<details class="mt-6 text-corp"><summary class="cursor-pointer text-link underline">Nu aveți telefonul la dumneavoastră?</summary>'
    . '<p class="mt-2 text-discret">Scrieți în câmpul de mai sus unul dintre <strong>codurile de rezervă</strong> primite când ați pornit dubla autentificare (de forma a1b2c-3d4e5); fiecare merge o singură dată. Dacă nu le aveți, cereți suportului tehnic (VITIM) să vă reseteze dubla autentificare.</p></details>'
    . '<p class="mt-4"><a class="text-mic text-link underline" href="/admin/intrare">Înapoi la e-mail și parolă</a></p>'
    . '</div>';
admin_page('Codul de pe telefon', $body);
