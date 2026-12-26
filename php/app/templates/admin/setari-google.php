<?php
/**
 * /admin/setari/google (administrators): the Google codes of the site and its SEO. Search Console
 * and Bing (the verification <meta>), Google Analytics 4, Tag Manager, Google Ads and the
 * conversion of a booking; the home page's title and description on Google. Each field takes the
 * ID or the whole snippet Google gives: the ID is taken out of it. Analytics, Tag Manager and Ads
 * load on the site only after the visitor agrees in the cookie banner (site.js).
 */
declare(strict_types=1);

$g = google_settings();
$before = $g;
$errors = [];
$values = $g;
$fields = [
    'search_console' => 'Codul Search Console',
    'bing' => 'Codul Bing Webmaster',
    'ga4' => 'Google Analytics 4',
    'gtm' => 'Google Tag Manager',
    'ads' => 'Google Ads',
    'ads_label' => 'Conversia Google Ads la programare',
];
if (is_post()) {
    csrf_check();
    foreach ($fields as $k => $label) {
        $values[$k] = trim(post($k));
        $id = google_extract($k, $values[$k]);
        if ($id === null) {
            $errors[$k] = [
                'search_console' => 'Nu găsim codul. Lipiți eticheta <meta name="google-site-verification" …> din Search Console (metoda „Etichetă HTML”) sau doar codul din ea.',
                'bing' => 'Nu găsim codul. Lipiți eticheta <meta name="msvalidate.01" …> sau doar codul din ea.',
                'ga4' => 'Nu găsim un ID Google Analytics 4. Arată așa: G-XXXXXXXXXX.',
                'gtm' => 'Nu găsim un ID Tag Manager. Arată așa: GTM-XXXXXXX.',
                'ads' => 'Nu găsim un ID Google Ads. Arată așa: AW-123456789.',
                'ads_label' => 'Nu găsim eticheta conversiei. Arată așa: AW-123456789/AbCdEfGhIj (în cod, la „send_to”).',
            ][$k];
        } else {
            $g[$k] = $id;
        }
    }
    // The conversion's own Ads account, when the Ads ID was left empty.
    if (!isset($errors['ads']) && !isset($errors['ads_label']) && $g['ads'] === '' && $g['ads_label'] !== '') {
        $g['ads'] = explode('/', $g['ads_label'])[0];
    }
    $values['home_title'] = trim(post('home_title'));
    $values['home_description'] = trim(preg_replace('/\s+/', ' ', post('home_description')) ?? '');
    if (mb_strlen($values['home_title']) > 70) {
        $errors['home_title'] = 'Cel mult 70 de caractere: Google taie titlurile mai lungi.';
    }
    if (mb_strlen($values['home_description']) > 170) {
        $errors['home_description'] = 'Cel mult 170 de caractere: Google taie descrierile mai lungi.';
    }
    $g['home_title'] = $values['home_title'];
    $g['home_description'] = $values['home_description'];
    if ($errors === []) {
        setting_save('google', $g);
        audit('setari-google', changes_text($before, $g, $fields + ['home_title' => 'titlul pe Google', 'home_description' => 'descrierea pe Google']));
        flash('Setările Google și SEO au fost salvate. Sunt deja pe site.');
        redirect('/admin/setari/google');
    }
}

$home = content('home');
$title = $g['home_title'] !== '' ? $g['home_title'] : (string) $home['title'];
$desc = $g['home_description'] !== '' ? $g['home_description'] : (string) $home['description'];
$on = static fn (string $v) => $v !== ''
    ? '<span class="inline-flex self-start items-center gap-1 rounded-full bg-menta-pal px-2.5 py-0.5 text-mic font-semibold text-actiune">' . icon('check', 14) . 'Pus pe site: ' . e($v) . '</span>'
    : '<span class="text-mic text-discret">Nepus</span>';
$field = static fn (string $k, string $label, string $hint, string $placeholder) => '<div class="flex flex-col gap-1.5">'
    . text_field($k, $label, ['value' => $values[$k], 'optional' => true, 'hint' => $hint, 'placeholder' => $placeholder, 'error' => $errors[$k] ?? null, 'attrs' => ['autocomplete' => 'off', 'spellcheck' => 'false']])
    . ($errors[$k] ?? null ? '' : $on($g[$k])) . '</div>';
$section = static fn (string $title, string $intro, string $inner) => '<fieldset class="flex flex-col gap-5 rounded-panou border border-linie bg-suprafata p-6"><legend class="sr-only">' . e($title) . '</legend>'
    . '<div><h2 class="text-h3 font-semibold">' . e($title) . '</h2><p class="mt-1 text-mic text-discret">' . $intro . '</p></div>' . $inner . '</fieldset>';

$form = '<form method="post" novalidate class="flex flex-col gap-6">' . csrf_field() . error_summary($errors)
    . $section('Verificarea site-ului', 'Ca să vedeți site-ul în <a class="text-link underline" href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a>: adăugați proprietatea <strong>dentalarena.ro</strong>, alegeți metoda „Etichetă HTML” și lipiți aici eticheta primită, apoi apăsați „Verificați” în Search Console.',
        $field('search_console', 'Google Search Console', 'Eticheta <meta name="google-site-verification" …> sau doar codul din ea.', '<meta name="google-site-verification" content="…">')
        . $field('bing', 'Bing Webmaster Tools', 'Pentru Bing (opțional), la fel: eticheta <meta name="msvalidate.01" …>.', '<meta name="msvalidate.01" content="…">'))
    . $section('Statistici și reclame', 'Se încarcă pe site <strong>doar după ce vizitatorul acceptă</strong> în bannerul de cookie-uri („Statistici” pentru Analytics, „Marketing” pentru Ads), cum cere GDPR. Puneți fie Analytics și Ads direct, fie doar Tag Manager (dacă cineva vă administrează etichetele acolo), nu pe amândouă pentru același lucru.',
        $field('ga4', 'Google Analytics 4', 'ID-ul de măsurare (Admin → Fluxuri de date) sau tot codul gtag.js.', 'G-XXXXXXXXXX')
        . $field('gtm', 'Google Tag Manager', 'ID-ul containerului sau tot codul primit.', 'GTM-XXXXXXX')
        . $field('ads', 'Google Ads', 'ID-ul contului de reclame (eticheta Google) sau tot codul.', 'AW-123456789')
        . $field('ads_label', 'Conversia Google Ads la programare', 'Opțional: eticheta conversiei („send_to” din codul evenimentului). Se trimite după o programare făcută pe site.', 'AW-123456789/AbCdEfGhIj'))
    . $section('Pagina principală pe Google', 'Titlul și descrierea care apar în rezultatele Google pentru dentalarena.ro. Gol = textele de acum ale site-ului.',
        text_field('home_title', 'Titlul', ['value' => $values['home_title'], 'optional' => true, 'maxlength' => 70, 'placeholder' => (string) $home['title'], 'hint' => 'Până la 60–70 de caractere. Puneți ce caută oamenii: „clinică stomatologică”, orașele.', 'error' => $errors['home_title'] ?? null])
        . text_area('home_description', 'Descrierea', ['value' => $values['home_description'], 'optional' => true, 'rows' => 3, 'maxlength' => 170, 'hint' => 'Până la 150–160 de caractere: ce oferiți și de ce să vă aleagă cineva.', 'error' => $errors['home_description'] ?? null])
        . '<div class="rounded-control border border-linie bg-fundal p-4"><p class="mb-2 text-mic font-medium text-discret">Cum arată pe Google (aproximativ)</p>'
        . '<p class="text-mic text-discret">dentalarena.ro</p><p class="text-[1.2rem] leading-snug text-[#1a0dab]">' . e(mb_strimwidth($title, 0, 64, '…')) . '</p><p class="text-mic text-[#4d5156]">' . e(mb_strimwidth($desc, 0, 160, '…')) . '</p></div>')
    . '<div><button type="submit" class="' . e(btn('primary')) . '">Salvați</button></div></form>';

$help = '<aside class="flex flex-col gap-4 rounded-panou border border-linie bg-suprafata p-6 text-corp"><h2 class="text-h3 font-semibold">De știut</h2>'
    . '<p><strong>Harta site-ului</strong> pentru Search Console (Indexare → Sitemapuri):<br><code class="break-all rounded bg-adancit px-1.5 py-0.5 text-mic">' . e(absolute_url('/sitemap.xml')) . '</code></p>'
    . '<p>Se actualizează singură: serviciile, medicii și paginile noi intră în ea. Panoul (/admin) nu apare pe Google.</p>'
    . '<p>Fiecare pagină are deja titlu, descriere, adresă canonică, imagine pentru Facebook și date structurate pentru Google (clinicile, adresele, telefoanele, medicii).</p>'
    . '<p><strong>Conversii:</strong> după o programare făcută pe site, Analytics primește evenimentul <code class="rounded bg-adancit px-1 text-mic">generate_lead</code>, iar Tag Manager <code class="rounded bg-adancit px-1 text-mic">programare_trimisa</code> (sau <code class="rounded bg-adancit px-1 text-mic">mesaj_trimis</code> la formularul de contact).</p>'
    . '<p class="text-mic text-discret">Codurile funcționează pe site-ul public, nu pe cel de test. Datele apar în Google Analytics după câteva ore, doar pentru vizitatorii care au acceptat statisticile.</p></aside>';

$body = '<p class="mb-4"><a href="/admin/setari" class="inline-flex min-h-control items-center gap-1 text-link underline underline-offset-4">' . icon('chevron-left', 18) . 'Setări</a></p>'
    . admin_header('Google și SEO', 'Codurile Google ale site-ului (Search Console, Analytics, Tag Manager, Ads) și cum apare pagina principală în căutări. Lipiți codul primit de la Google: îl recunoaștem singuri.')
    . '<div class="grid max-w-6xl gap-8 lg:grid-cols-12"><div class="min-w-0 lg:col-span-7">' . $form . '</div><div class="lg:col-span-5">' . $help . '</div></div>';

admin_page('Google și SEO', $body, $user);
