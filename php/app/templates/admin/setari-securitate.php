<?php
/**
 * /admin/setari/securitate (VITIM): the security rules (who must use the second factor, signing
 * out after inactivity, remembered computers, the password's length), every account's state with
 * a reset for a lost phone, and the latest sign-ins and wrong codes.
 */
declare(strict_types=1);

$s = security_settings();
if (is_post()) {
    csrf_check();
    if (post('op') === 'reguli') {
        $new = [
            'doi_factori' => post('doi_factori'), 'tine_minte_zile' => (int) post('tine_minte_zile'),
            'inactivitate_minute' => (int) post('inactivitate_minute'), 'parola_min' => (int) post('parola_min'),
        ];
        setting_save('securitate', $new);
        // Fewer days (or none): the computers remembered for longer ask the code again.
        if ((int) post('tine_minte_zile') < $s['tine_minte_zile']) {
            db_run('DELETE FROM user_devices WHERE ' . ((int) post('tine_minte_zile') === 0 ? '1 = 1' : 'created_at < ?'), (int) post('tine_minte_zile') === 0 ? [] : [date('Y-m-d H:i:s', time() - (int) post('tine_minte_zile') * 86400)]);
        }
        $saved = security_settings();
        audit('securitate-reguli', "doi factori: {$saved['doi_factori']}, ținut minte {$saved['tine_minte_zile']} zile, inactivitate {$saved['inactivitate_minute']} min, parola min. {$saved['parola_min']}");
        flash('Regulile de securitate au fost salvate.');
        redirect('/admin/setari/securitate');
    }
    if (post('op') === 'reseteaza') {
        $target = db_one('SELECT id, email FROM users WHERE id = ?', [(int) post('id')]);
        if ($target !== null) {
            two_factor_reset((int) $target['id']);
            end_all_sessions((int) $target['id'], (int) $target['id'] === (int) $user['id']);
            audit('doi-factori-resetat', (string) $target['email']);
            flash('Dubla autentificare a contului ' . $target['email'] . ' a fost resetată. La următoarea intrare o configurează din nou (cu telefonul nou).');
        }
        redirect('/admin/setari/securitate#conturi');
    }
}

$form = '<form method="post" class="mt-4 grid gap-5 md:grid-cols-2">' . csrf_field() . '<input type="hidden" name="op" value="reguli">'
    . radio_group('doi_factori', 'Dubla autentificare (codul din telefon) este obligatorie pentru', [
        'toti' => ['label' => 'Toate conturile', 'description' => 'Recomandat: fiecare om al echipei are nevoie de telefon cu aplicația de autentificare.'],
        'administratori' => ['label' => 'Administratori și suportul tehnic (VITIM)', 'description' => 'Ceilalți o pot porni din Contul meu → Securitate.'],
        'optional' => ['label' => 'Nimeni (fiecare alege)', 'description' => 'Nu e recomandat pentru datele medicale.'],
    ], ['value' => $s['doi_factori'], 'class' => 'md:col-span-2'])
    . select_field('tine_minte_zile', 'Calculatoarele ținute minte (fără cod)', ['0' => 'Niciunul: codul la fiecare intrare', '1' => 'O zi', '7' => '7 zile', '30' => '30 de zile'], ['value' => (string) $s['tine_minte_zile'], 'hint' => 'La intrare se bifează „Țineți minte acest calculator”, doar pe calculatoarele clinicii.'])
    . select_field('inactivitate_minute', 'Ieșire automată după inactivitate', ['15' => '15 minute', '30' => '30 de minute', '60' => 'O oră', '120' => '2 ore', '240' => '4 ore', '480' => '8 ore', '0' => 'Niciodată (doar la închiderea browserului)'], ['value' => (string) $s['inactivitate_minute'], 'hint' => 'Recomandat 8 ore (o zi de lucru): un calculator lăsat deschis nu rămâne în panou peste noapte. Pe un calculator ținut minte se intră din nou doar cu parola.'])
    . select_field('parola_min', 'Lungimea minimă a parolei', ['10' => '10 caractere', '12' => '12 caractere', '14' => '14 caractere', '16' => '16 caractere'], ['value' => (string) $s['parola_min'], 'hint' => 'Pentru parolele noi; cele de acum rămân valabile.'])
    . '<div class="md:col-span-2"><button type="submit" class="' . e(btn('primary')) . '">Salvați regulile</button></div></form>';

// Every account: the second factor's state.
$rows = '';
foreach (db_all('SELECT * FROM users ORDER BY active DESC, name') as $a) {
    $on = two_factor_on($a);
    $must = two_factor_required($a);
    $state = two_factor_exempt($a) ? '<span class="text-discret">Oprită pentru acest cont</span><span class="block text-mic text-discret">Utilizatori → <a class="text-link underline" href="/admin/utilizatori/' . (int) $a['id'] . '#doi-factori">contul</a></span>' : ($on ? '<span class="text-actiune">' . icon('check', 16, 'inline') . ' Pornită</span><span class="block text-mic text-discret">din ' . e(format_date(substr((string) $a['totp_enabled_at'], 0, 10))) . ', ' . recovery_codes_left($a) . ' coduri de rezervă</span>'
        : ($must ? '<span class="font-semibold text-carmin">Se configurează la următoarea intrare</span>' : '<span class="text-discret">Oprită (opțională)</span>'));
    $rows .= '<tr class="border-t border-linie align-top' . ((int) $a['active'] === 1 ? '' : ' text-discret') . '">'
        . '<td class="px-3 py-2"><span class="font-medium">' . e($a['name']) . '</span><span class="block text-mic text-discret">' . e($a['email']) . ((int) $a['active'] === 1 ? '' : ' · inactiv') . '</span></td>'
        . '<td class="whitespace-nowrap px-3 py-2">' . e(ROLES[$a['role']] ?? $a['role']) . '</td>'
        . '<td class="px-3 py-2">' . $state . '</td>'
        . '<td class="whitespace-nowrap px-3 py-2 text-mic">' . ($a['last_login_at'] ? e(format_datetime((string) $a['last_login_at'])) : '—') . '</td>'
        . '<td class="px-3 py-2">' . ($on ? '<form method="post" data-confirma="Resetați dubla autentificare pentru ' . e($a['email']) . '? (telefon pierdut sau schimbat) Contul o configurează din nou la următoarea intrare.">' . csrf_field() . '<input type="hidden" name="op" value="reseteaza"><input type="hidden" name="id" value="' . (int) $a['id'] . '"><button type="submit" class="' . e(btn('text', 's')) . '">Resetați</button></form>' : '') . '</td></tr>';
}
$th = 'px-3 py-2 text-left text-mic font-semibold text-discret';
$accounts = '<div class="relative mt-4 overflow-x-auto rounded-panou border border-linie bg-suprafata"><table class="w-full min-w-[46rem] border-collapse text-corp"><thead class="bg-fundal"><tr><th scope="col" class="' . $th . '">Contul</th><th scope="col" class="' . $th . '">Rolul</th><th scope="col" class="' . $th . '">Dubla autentificare</th><th scope="col" class="' . $th . '">Ultima intrare</th><th scope="col" class="' . $th . '"></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';

// The latest sign-ins and the wrong codes; the wrong passwords of the last 24 hours.
$events = db_all("SELECT a.created_at, a.action, a.detail, u.name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.action IN ('autentificare', 'cod-gresit', 'iesire', 'doi-factori-pornit', 'doi-factori-oprit', 'doi-factori-repornit', 'doi-factori-resetat', 'doi-factori-coduri-noi', 'securitate-reguli') ORDER BY a.id DESC LIMIT 40");
$labels = ['autentificare' => 'Intrare', 'cod-gresit' => 'Cod greșit', 'iesire' => 'Ieșire', 'doi-factori-pornit' => 'Dubla autentificare pornită', 'doi-factori-oprit' => 'Dubla autentificare oprită', 'doi-factori-repornit' => 'Dubla autentificare cerută din nou', 'doi-factori-resetat' => 'Dubla autentificare resetată', 'doi-factori-coduri-noi' => 'Coduri de rezervă noi', 'securitate-reguli' => 'Reguli schimbate'];
$log = '';
foreach ($events as $ev) {
    $log .= '<li class="flex flex-wrap gap-x-3 border-t border-linie py-2 text-corp first:border-t-0"><span class="w-36 shrink-0 text-mic text-discret cifre">' . e(format_datetime((string) $ev['created_at'])) . '</span>'
        . '<span class="' . ($ev['action'] === 'cod-gresit' ? 'font-semibold text-carmin' : 'font-medium') . '">' . e($labels[$ev['action']] ?? $ev['action']) . '</span>'
        . '<span class="min-w-0 text-discret">' . e(trim(($ev['name'] ?? '') . ' · ' . $ev['detail'], ' ·')) . '</span></li>';
}
$wrong = (int) db_value('SELECT COUNT(*) FROM login_attempts WHERE created_at > ?', [date('Y-m-d H:i:s', time() - 86400)]);

$section = static fn (string $title, string $lead, string $inner, string $id) => '<section id="' . $id . '" class="rounded-panou border border-linie bg-suprafata p-6"><h2 class="text-h3 font-semibold">' . e($title) . '</h2>' . ($lead !== '' ? '<p class="mt-1 text-corp text-discret">' . $lead . '</p>' : '') . $inner . '</section>';
$body = '<p class="mb-4"><a href="/admin/setari" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 18) . 'Setări</a></p>'
    . admin_header('Securitate', 'Regulile de intrare în panou. Ce se schimbă aici ajunge la administrator, ca toate setările.')
    . '<div class="flex max-w-5xl flex-col gap-6">'
    . $section('Regulile', '', $form, 'reguli')
    . $section('Conturile', 'Telefon pierdut sau schimbat: „Resetați” (contul iese din panou și configurează dubla autentificare din nou, la următoarea intrare).', $accounts, 'conturi')
    . $section('Intrările recente', 'Parole greșite în ultimele 24 de ore: ' . $wrong . '. După ' . LOGIN_MAX_ATTEMPTS . ' greșeli (parolă sau cod) în ' . LOGIN_WINDOW_MINUTES . ' minute, intrarea se blochează ' . LOGIN_WINDOW_MINUTES . ' minute pentru acel e-mail și acea rețea.', $log !== '' ? '<ul class="mt-3">' . $log . '</ul>' : '<p class="mt-3 text-corp text-discret">Nimic încă.</p>', 'jurnal')
    . $section('Ce mai protejează panoul', '', '<ul class="mt-3 flex list-disc flex-col gap-1.5 pl-5 text-corp">'
        . '<li>Parolele se păstrează doar ca amprentă (bcrypt), nu se pot citi; cheia aplicației de autentificare e criptată (AES-256).</li>'
        . '<li>Schimbarea parolei sau „Închideți toate sesiunile” scoate contul din panou de pe toate dispozitivele și uită calculatoarele ținute minte.</li>'
        . '<li>Fiecare deschidere a unei fișe și fiecare modificare se trece în Jurnal, cu cine și când.</li>'
        . '<li>Documentele pacienților se păstrează în afara site-ului și se deschid doar din panou.</li>'
        . '<li>Panoul nu apare în Google și nu se poate deschide în alt site (protecție anti-clickjacking).</li></ul>', 'masuri')
    . '</div>';
admin_page('Securitate', $body, $user);
