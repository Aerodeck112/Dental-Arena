<?php
/**
 * /admin/sterilizare/continuturi: what usually goes into a pouch (the buttons at „Ciclu nou”):
 * add one, rename it, move it up or down, delete it. The pouches made already keep their text.
 */
declare(strict_types=1);

require_once APP_DIR . '/src/admin/sterilization.php';

$s = steril_settings();
$list = steril_lines((string) $s['contents']);
$back = '/admin/sterilizare/continuturi';
$error = null;

if (is_post()) {
    csrf_check();
    $op = post('op');
    $i = (int) post('i');
    // The row is the one shown on the page (its old name is sent too: nobody changed the list meanwhile).
    $sameRow = isset($list[$i]) && $list[$i] === post('vechi');
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', post('nume')) ?? ''), 0, 120);
    $exists = static fn (string $n, ?int $skip = null) => array_filter($list, static fn ($x, $k) => $k !== $skip && mb_strtolower($x) === mb_strtolower($n), ARRAY_FILTER_USE_BOTH) !== [];
    $done = null;
    if ($op === 'adauga') {
        if ($name === '') {
            $error = 'Scrieți conținutul, de exemplu „Trusă endo”.';
        } elseif ($exists($name)) {
            $error = "„{$name}” e deja în listă.";
        } else {
            $list[] = $name;
            $done = "„{$name}” a fost adăugat.";
        }
    } elseif ($op === 'redenumeste' && $sameRow) {
        if ($name === '') {
            $error = 'Numele nu poate fi gol. Pentru a-l scoate, apăsați „Ștergeți”.';
        } elseif ($exists($name, $i)) {
            $error = "„{$name}” e deja în listă.";
        } elseif ($name !== $list[$i]) {
            $done = "„{$list[$i]}” se numește acum „{$name}”.";
            $list[$i] = $name;
        }
    } elseif ($op === 'sterge' && $sameRow) {
        $done = "„{$list[$i]}” a fost scos din listă.";
        array_splice($list, $i, 1);
    } elseif (in_array($op, ['sus', 'jos'], true) && $sameRow) {
        $j = $op === 'sus' ? $i - 1 : $i + 1;
        if (isset($list[$j])) {
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            $done = '';
        }
    } elseif ($op !== 'adauga') {
        $error = 'Lista s-a schimbat între timp. Încercați din nou.';
    }
    if ($error === null) {
        if ($done !== null) {
            $saved = setting('sterilizare');
            $saved = is_array($saved) ? $saved : [];
            $saved['contents'] = implode("\n", $list);
            setting_save('sterilizare', $saved);
            if ($done !== '') {
                audit('sterilizare-continuturi', $done);
                flash($done);
            }
        }
        redirect($back . (in_array($op, ['sus', 'jos'], true) ? '#rand-' . ($op === 'sus' ? $i - 1 : $i + 1) : ''));
    }
}

$rows = '';
foreach ($list as $k => $c) {
    $hidden = csrf_field() . '<input type="hidden" name="i" value="' . $k . '"><input type="hidden" name="vechi" value="' . e($c) . '">';
    $small = static fn (string $op, string $label, string $icon, bool $on, string $extra = '') => '<form method="post"' . $extra . '>' . $hidden . '<input type="hidden" name="op" value="' . $op . '">'
        . '<button type="submit"' . ($on ? '' : ' disabled') . ' class="' . e(btn('secondary', 's', 'px-2')) . '" aria-label="' . e($label . ': ' . $c) . '" title="' . e($label) . '">' . icon($icon, 16) . '</button></form>';
    $rows .= '<li id="rand-' . $k . '" class="flex flex-wrap items-center gap-2 border-t border-linie py-2 first:border-t-0">'
        . '<span class="w-7 text-right text-mic text-discret cifre">' . ($k + 1) . '.</span>'
        . '<form method="post" class="flex min-w-0 flex-1 items-center gap-2">' . $hidden . '<input type="hidden" name="op" value="redenumeste">'
        . '<label class="sr-only" for="nume-' . $k . '">Numele conținutului ' . ($k + 1) . '</label>'
        . '<input id="nume-' . $k . '" name="nume" value="' . e($c) . '" maxlength="120" class="' . e(input_classes('h-control-s min-w-0 flex-1')) . '">'
        . '<button type="submit" class="' . e(btn('secondary', 's')) . '">Salvați</button></form>'
        . $small('sus', 'Mutați în sus', 'chevron-up', $k > 0)
        . $small('jos', 'Mutați în jos', 'chevron-down', $k < count($list) - 1)
        . $small('sterge', 'Ștergeți', 'trash-2', true, ' data-confirma="Scoateți „' . e($c) . '” din listă? Plicurile făcute deja rămân cum sunt."')
        . '</li>';
}
$tabs = '<nav aria-label="Sterilizare" class="mb-6 flex border-b border-linie">'
    . '<a href="/admin/sterilizare" class="inline-flex min-h-control items-center border-b-2 border-transparent px-3 text-control text-discret hover:text-cerneala">Ciclurile</a>'
    . '<a href="' . $back . '" aria-current="page" class="inline-flex min-h-control items-center border-b-2 border-actiune px-3 text-control font-semibold text-cerneala">Conținutul plicurilor</a></nav>';
$body = admin_header('Sterilizare', 'Ce intră de obicei într-un plic: butoanele de la „Ciclu nou”, în ordinea de aici. Plicurile făcute deja își păstrează textul.')
    . $tabs
    . '<div class="max-w-2xl">'
    . '<form method="post" novalidate class="mb-6 flex flex-col gap-3 rounded-panou border border-linie bg-suprafata p-4 sm:flex-row sm:items-end">' . csrf_field() . '<input type="hidden" name="op" value="adauga">'
    . text_field('nume', 'Conținut nou', ['value' => post('op') === 'adauga' ? post('nume') : '', 'maxlength' => 120, 'error' => post('op') === 'adauga' ? $error : null, 'class' => 'min-w-0 sm:flex-1', 'placeholder' => 'de exemplu Trusă endo'])
    . '<button type="submit" class="' . e(btn('primary')) . '">' . icon('plus', 18) . 'Adăugați</button></form>'
    . ($error !== null && post('op') !== 'adauga' ? '<p role="alert" class="mb-4 rounded-panou bg-carmin-pal p-3 font-medium text-carmin">' . e($error) . '</p>' : '')
    . ($rows !== '' ? '<ol class="rounded-panou border border-linie bg-suprafata px-3">' . $rows . '</ol>' : '<p class="rounded-panou border border-dashed border-linie p-6 text-corp text-discret">Lista e goală. Adăugați primul conținut mai sus.</p>')
    . '<p class="mt-3 text-mic text-discret">' . count_ro(count($list), 'un conținut', 'conținuturi') . '.</p></div>';
admin_page('Conținutul plicurilor', $body, $user);
