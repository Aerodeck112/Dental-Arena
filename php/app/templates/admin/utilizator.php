<?php
/**
 * /admin/utilizatori/{id|nou}: name, e-mail, role, the clinics (Cristești / Luduș checkboxes),
 * active, a password, and whether the account goes without the second factor (code from the phone).
 * A new account must choose its own password at the first login.
 */
declare(strict_types=1);

$isNew = $param === 'nou';
$acc = $isNew ? null : db_one('SELECT * FROM users WHERE id = ?', [(int) $param]);
if (!$isNew && $acc === null) {
    admin_not_found($user);
}
$self = !$isNew && (int) $acc['id'] === (int) $user['id'];
$clinicNames = admin_clinic_names();
$errors = [];
$v = [
    'name' => $acc['name'] ?? '',
    'email' => $acc['email'] ?? '',
    'role' => $acc['role'] ?? 'receptie',
    'active' => (string) ($acc['active'] ?? 1),
    'doctor_id' => (string) ($acc['doctor_id'] ?? ''),
    'history_from' => (string) ($acc['history_from'] ?? ''),
    'own_ledger' => (string) ($acc['own_ledger'] ?? 0),
    'two_factor_exempt' => (string) ($acc['two_factor_exempt'] ?? 0),
    'locations' => $isNew ? [] : array_map('intval', array_column(db_all('SELECT location_id FROM user_locations WHERE user_id = ?', [$acc['id']]), 'location_id')),
];

if (is_post() && post('op') === 'sesiuni' && !$isNew) {
    csrf_check();
    end_all_sessions((int) $acc['id'], $self);
    audit('sesiuni-inchise', $acc['email']);
    flash('Contul a fost scos din toate sesiunile' . ($self ? ', mai puțin aceasta' : '') . '.');
    redirect("/admin/utilizatori/{$acc['id']}");
}
if (is_post()) {
    csrf_check();
    $v['name'] = post('name');
    $v['email'] = mb_strtolower(post('email'));
    $v['role'] = post('role');
    $v['active'] = post('active') === '1' ? '1' : '0';
    $v['doctor_id'] = (string) (admin_int(post('doctor_id')) ?? '');
    $v['history_from'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', post('history_from')) ? post('history_from') : '';
    $v['own_ledger'] = post('own_ledger') === '1' ? '1' : '0';
    // One does not switch off one's own second factor here (that is in Contul meu → Securitate).
    $v['two_factor_exempt'] = $self ? (string) ($acc['two_factor_exempt'] ?? 0) : (post('two_factor_exempt') === '1' ? '1' : '0');
    $v['locations'] = array_values(array_filter(array_map('intval', is_array($_POST['locations'] ?? null) ? $_POST['locations'] : []), static fn ($id) => isset($clinicNames[$id])));
    $password = (string) ($_POST['password'] ?? '');
    if ($self) {
        // Nobody locks themself out: one keeps their own role and stays active.
        $v['role'] = $acc['role'];
        $v['active'] = '1';
    }
    if (mb_strlen($v['name']) < 3) {
        $errors['name'] = 'Scrieți numele și prenumele.';
    }
    if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Scrieți o adresă de e-mail corectă.';
    } elseif (db_value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$v['email'], $acc['id'] ?? 0])) {
        $errors['email'] = 'Există deja un cont cu acest e-mail.';
    }
    if (!isset(ROLES[$v['role']])) {
        $errors['role'] = 'Alegeți rolul.';
    } elseif ((!in_array($v['role'], ADMIN_ROLES, true) || $v['role'] === 'admin-medic') && $v['locations'] === []) {
        $errors['locations'] = 'Bifați cel puțin o clinică.';
    } elseif ($v['role'] === 'admin-medic' && ($v['doctor_id'] === '' || !db_value('SELECT 1 FROM doctors WHERE id = ?', [(int) $v['doctor_id']]))) {
        $errors['doctor_id'] = 'Alegeți profilul de medic al administratorului: programările, planurile și notele lui se leagă de el.';
    }
    if ($isNew || $password !== '') {
        if (($p = password_problem($password)) !== null) {
            $errors['password'] = $p;
        }
    }
    if ($errors === []) {
        $takeHistory = post('ledger_history') === '1';
        $moved = 0;
        $id = db_tx(static function () use ($v, $isNew, $acc, $password, $takeHistory, &$moved) {
            $row = ['name' => mb_substr($v['name'], 0, 120), 'email' => $v['email'], 'role' => $v['role'], 'active' => (int) $v['active'],
                'doctor_id' => in_array($v['role'], ['medic', 'admin-medic'], true) && $v['doctor_id'] !== '' && db_value('SELECT 1 FROM doctors WHERE id = ?', [(int) $v['doctor_id']]) ? (int) $v['doctor_id'] : null,
                'history_from' => $v['history_from'] !== '' && !in_array($v['role'], ADMIN_ROLES, true) ? $v['history_from'] : null,
                'own_ledger' => $v['own_ledger'] === '1' && !in_array($v['role'], ADMIN_ROLES, true) ? 1 : 0,
                'two_factor_exempt' => $v['two_factor_exempt'] === '1' ? 1 : 0];
            if ($isNew) {
                $id = db_insert('users', $row + ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1, 'created_at' => now_sql()]);
            } else {
                $id = (int) $acc['id'];
                db_update('users', $row, 'id = :id', ['id' => $id]);
            }
            db_run('DELETE FROM user_locations WHERE user_id = ?', [$id]);
            // An administrator medic sees only his clinics (Cristești: both; Luduș: Luduș).
            $locs = in_array($v['role'], ADMIN_ROLES, true) && $v['role'] !== 'admin-medic' ? array_map('intval', array_column(db_all('SELECT id FROM locations'), 'id')) : $v['locations'];
            foreach ($locs as $lid) {
                db_run('INSERT INTO user_locations (user_id, location_id) VALUES (?, ?)', [$id, $lid]);
            }
            // A doctor's own ledger: their procedures until now (QDental's too) at their clinics.
            if ($takeHistory && $row['own_ledger'] === 1 && $row['doctor_id'] !== null) {
                require_once APP_DIR . '/src/admin/procedures.php';
                $moved = ledger_take_doctor_history($id, (int) $row['doctor_id'], array_map('intval', $locs));
            }
            return $id;
        });
        if (!$isNew && $password !== '') {
            set_password($id, $password, !$self);
        }
        // Switched off: the phone's key and the remembered computers go; switched on again, the
        // account sets it up anew if the rule asks it.
        $exemptBefore = !$isNew && (int) ($acc['two_factor_exempt'] ?? 0) === 1;
        if ($v['two_factor_exempt'] === '1' && !$exemptBefore) {
            two_factor_reset($id);
            audit('doi-factori-oprit', "{$v['email']}, de suportul tehnic");
        } elseif ($v['two_factor_exempt'] !== '1' && $exemptBefore) {
            audit('doi-factori-repornit', "{$v['email']}, de suportul tehnic");
        }
        audit($isNew ? 'utilizator-nou' : 'utilizator', "{$v['email']} ({$v['role']})" . ($v['own_ledger'] === '1' ? ', registru separat' : '') . ($moved > 0 ? ", {$moved} proceduri mutate în registrul lui" : '') . ($password !== '' && !$isNew ? ', parolă nouă' : ''));
        if ($moved > 0) {
            flash("În registrul contului au trecut {$moved} proceduri ale medicului, cu plățile lor.", 'info');
        }
        flash($isNew ? 'Contul a fost creat. Dați-i persoanei e-mailul și parola; la prima intrare își alege o parolă nouă.' : 'Contul a fost salvat.');
        redirect("/admin/utilizatori/{$id}");
    }
}

// A doctor's account with its own ledger: how many of the doctor's procedures are still common.
$ledgerDoctor = null;
if (!$isNew && $acc['doctor_id'] !== null && !in_array($acc['role'], ADMIN_ROLES, true) && $v['locations'] !== []) {
    $n = (int) db_value('SELECT COUNT(*) FROM procedures WHERE doctor_id = ? AND ledger_user_id IS NULL AND location_id IN (' . implode(',', array_map('intval', $v['locations'])) . ')', [(int) $acc['doctor_id']]);
    if ($n > 0) {
        $ledgerDoctor = ['name' => (string) db_value('SELECT public_name FROM doctors WHERE id = ?', [(int) $acc['doctor_id']]), 'n' => $n];
    }
}
$clinicBoxes = '';
foreach ($clinicNames as $id => $n) {
    $clinicBoxes .= checkbox_field('locations[]', e($n), ['id' => "field-locations-{$id}", 'value' => (string) $id, 'checked' => in_array($id, $v['locations'], true)]);
}
$body = '<p class="mb-4"><a href="/admin/utilizatori" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 18) . 'Utilizatori</a></p>'
    . admin_header($isNew ? 'Cont nou' : $acc['name'], $isNew ? '' : ($acc['last_login_at'] ? 'Ultima intrare: ' . format_datetime($acc['last_login_at']) : 'Nu a intrat încă.'))
    . '<form method="post" novalidate class="flex max-w-3xl flex-col gap-8" autocomplete="off">' . csrf_field() . error_summary($errors)
    . admin_section_open('Persoana', 'persoana')
    . '<div class="mt-4 grid gap-5 md:grid-cols-2">'
    . text_field('name', 'Nume și prenume', ['value' => $v['name'], 'required' => true, 'error' => $errors['name'] ?? null])
    . text_field('email', 'E-mail (cu el intră în panou)', ['type' => 'email', 'value' => $v['email'], 'required' => true, 'error' => $errors['email'] ?? null])
    . '</div></section>'
    . admin_section_open('Ce vede', 'acces')
    . '<div class="mt-4 flex flex-col gap-6">'
    . ($self ? '<p class="text-corp">Rolul dumneavoastră: ' . e(ROLES[$acc['role']] ?? $acc['role']) . '. Nu vă puteți schimba singur rolul.</p>' : radio_group('role', 'Rolul', [
        'receptie' => ['label' => 'Recepție', 'description' => 'Vede și rezolvă cererile și programările clinicilor bifate.'],
        'medic' => ['label' => 'Medic', 'description' => 'Vede programările și fișele clinicilor bifate; trece procedurile și încasările lui.'],
        'asistent' => ['label' => 'Asistent(ă) medical(ă)', 'description' => 'Calendarul, pacienții și fișa medicală (anamneză, alerte, odontogramă) la clinicile bifate, sterilizarea și etichetele plicurilor, notițele. Fără încasări și fără administrare.'],
        'admin' => ['label' => 'Administrator', 'description' => 'Vede tot ce ține de clinică: pacienți, rapoarte, prețuri, fotografii, echipa, marketing. Setările și conturile le face suportul tehnic.'],
        'admin-medic' => ['label' => 'Administrator medic', 'description' => 'Administratorul care este și medic: are tot ce are administratorul, plus partea de medic (consultații, anamneză, odontogramă, planuri, note, intervenții), dar doar la clinicile bifate. Se leagă de profilul lui de medic, mai jos.'],
        'tehnic' => ['label' => 'Suport tehnic (VITIM)', 'description' => 'Configurează: setările, conturile, mesajele, tabletele, actualizările. Administratorul primește un rezumat cu ce s-a schimbat.'],
    ], ['value' => $v['role'], 'error' => $errors['role'] ?? null]))
    . '<fieldset id="field-locations" tabindex="-1" class="flex flex-col gap-1"><legend class="mb-1.5 text-control font-medium">Clinica în care lucrează</legend>'
    . '<p class="-mt-1 mb-1 text-mic text-discret">Pentru recepție, medici și administratorul medic (vede doar clinicile bifate). Administratorii și suportul tehnic văd ambele clinici.</p>'
    . '<div class="flex flex-wrap gap-x-8">' . $clinicBoxes . '</div>' . field_error('field-locations-error', $errors['locations'] ?? null) . '</fieldset>'
    . select_field('doctor_id', 'Profilul de medic (pentru Medic și Administrator medic)', ['' => 'Niciunul'] + array_map(static fn ($n) => (string) $n, array_column(db_all('SELECT id, public_name FROM doctors ORDER BY sort_order'), 'public_name', 'id')), ['value' => $v['doctor_id'], 'error' => $errors['doctor_id'] ?? null, 'hint' => 'Programările noi făcute de acest cont se pun implicit la acest medic.'])
    . text_field('history_from', 'Procedurile și plățile vizibile de la (opțional)', ['type' => 'date', 'value' => $v['history_from'], 'optional' => true, 'class' => 'max-w-xs',
        'hint' => 'Pentru un cont care începe de la zero (de exemplu „Luduș 2”): vede pacienții (nume, telefon), dar procedurile, plățile și raportul de casă doar de la această zi. Gol = tot istoricul. Nu se aplică administratorilor.'])
    . checkbox_field('own_ledger', 'Registru separat: procedurile și încasările lui rămân doar în contul lui', ['checked' => $v['own_ledger'] === '1',
        'description' => 'Ce adaugă și ce încasează acest cont („Luduș 2”, sau un medic care facturează și încasează singur) nu se vede în celelalte conturi, iar el nu vede ce e în registrul comun sau al altora. Poate adăuga proceduri și încasa, are Casa lui. Administratorii văd toate registrele. Nu se aplică administratorilor.'])
    . ($ledgerDoctor !== null ? checkbox_field('ledger_history', 'Trec în registrul lui și procedurile de până acum ale medicului (' . e($ledgerDoctor['name']) . ', ' . count_ro($ledgerDoctor['n'], 'o procedură', 'proceduri') . ' la clinicile bifate, cu plățile lor)', ['checked' => false, 'description' => 'De exemplu cele aduse din QDental. Doar cu „Registru separat” bifat; o singură dată, la salvare.']) : '')
    . ($self ? '' : checkbox_field('active', 'Contul este activ', ['checked' => $v['active'] === '1', 'description' => 'Un cont dezactivat nu mai poate intra în panou.']))
    . '</div></section>'
    . ($self ? '' : admin_section_open('Dubla autentificare', 'doi-factori', 'Codul din telefon cerut la intrare, după parolă.')
        . '<div class="mt-4">' . checkbox_field('two_factor_exempt', 'Fără dubla autentificare: nu i se cere codul din telefon', ['checked' => $v['two_factor_exempt'] === '1',
            'description' => 'Pentru cine nu se descurcă cu aplicația de pe telefon. Contul intră doar cu e-mailul și parola, chiar dacă regula din Setări → Securitate cere codul. Codul configurat până acum se șterge. Debifat, contul îl configurează din nou la următoarea intrare, dacă regula îl cere.']) . '</div></section>')
    . admin_section_open($isNew ? 'Parola de început' : 'Parolă nouă', 'parola', $isNew ? 'O spuneți persoanei; la prima intrare își alege una nouă.' : 'Completați doar dacă persoana și-a uitat parola. Va fi rugată să-și aleagă una nouă.')
    . '<div class="mt-4 max-w-md">' . text_field('password', 'Parola', ['type' => 'text', 'required' => $isNew, 'optional' => !$isNew, 'autocomplete' => 'new-password', 'error' => $errors['password'] ?? null, 'hint' => 'Cel puțin 10 caractere.']) . '</div></section>'
    . '<div><button type="submit" class="' . e(btn('primary', 'l')) . '">' . ($isNew ? 'Creați contul' : 'Salvați') . '</button></div></form>';
if (!$isNew) {
    $body .= '<form method="post" class="mt-8 max-w-3xl rounded-panou border border-linie bg-suprafata p-6" data-confirma="Scoateți contul din toate sesiunile deschise?">' . csrf_field() . '<input type="hidden" name="op" value="sesiuni">'
        . '<h2 class="text-h3 font-semibold">Sesiunile deschise</h2><p class="mt-1 text-corp text-discret">De exemplu, după ce cineva pleacă din echipă sau și-a pierdut telefonul: trebuie să intre din nou cu parola.</p>'
        . '<div class="mt-4"><button type="submit" class="' . e(btn('secondary')) . '">' . icon('log-out', 18) . 'Închideți toate sesiunile contului</button></div></form>';
}
admin_page($isNew ? 'Cont nou' : $acc['name'], $body, $user);
