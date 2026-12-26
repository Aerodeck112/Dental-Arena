<?php
/**
 * The winter holidays on the site, every year from 1 December to 15 January (inclusive): a thin
 * greeting bar above the header, light snow and the molar in a Santa hat in the home page's hero,
 * and a home section with the wishes and each clinic's holiday hours. The closed days come by
 * themselves from the legal holidays and the clinic closures in Absențe și zile libere.
 */
declare(strict_types=1);

const WINTER_FROM = '12-01';
const WINTER_TO = '01-15';

function winter_on(): bool
{
    $md = date('m-d');
    return $md >= WINTER_FROM || $md <= WINTER_TO;
}

/** The last day of the season (15 January of the coming year). */
function winter_end(): DateTimeImmutable
{
    $y = (int) date('Y') + (date('m-d') >= WINTER_FROM ? 1 : 0);
    return new DateTimeImmutable($y . '-' . WINTER_TO);
}

/** The molar of the home page's drawing, in a Santa hat, beside the implant, with a few sparkles. */
function winter_art(string $class = ''): string
{
    static $n = 0;
    $id = 'da-caciula-' . ++$n;
    return '<svg viewBox="0 -30 220 150" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" class="' . e(cn('desen', $class)) . '">'
        . '<clipPath id="' . $id . '"><path d="M0 26H34C52 21 70 20 88 23H120V130H0Z"/></clipPath>'
        . '<g clip-path="url(#' . $id . ')"><path d="M32 34C30 20 40 14 48 18C53 21 56 24 60 22C64 24 67 21 72 18C80 14 90 20 88 34C87 46 84 54 82 62C80 76 80 90 76 102C74 108 68 107 67 101C66 90 64 80 60 76C56 80 54 90 53 101C52 107 46 108 44 102C40 90 40 76 38 62C36 54 33 46 32 34Z"/><path d="M44 34C50 38 55 36 60 32C65 36 70 38 76 34"/></g>'
        . '<path d="M30 20C28 15 31 11 36 10C52 6 72 5 86 8C91 9 93 13 91 18C90 21 87 22 84 21C70 18 52 19 37 23C34 24 31 23 30 20Z"/>'
        . '<path d="M37 9C38 -6 50 -18 66 -20C80 -22 92 -15 99 -3"/><path d="M85 7C86 -2 91 -8 97 -6"/><circle cx="101" cy="2" r="6"/>'
        . '<g transform="translate(100 0)"><path d="M42 20C42 10 78 10 78 20C80 30 78 37 74 41H46C42 37 40 30 42 20Z"/><path d="M50 41 52 50H68L70 41"/><path d="M52 50 53 94 57 102H63L67 94 68 50"/><path d="M48 60L72 56"/><path d="M48.6 68L71.4 64"/><path d="M49.2 76L70.8 72"/><path d="M49.8 84L70.2 80"/><path d="M50.4 92L69.6 88"/></g>'
        . '<path d="M2 68H36M84 68H148M172 68H218" stroke-dasharray="3 5"/>'
        . '<g class="text-mustar" stroke="currentColor"><path d="M196 -10v12M190 -4h12M191.8 -8.2l8.4 8.4M200.2 -8.2l-8.4 8.4"/><path d="M128 6v8M124 10h8"/><path d="M14 -6v8M10 -2h8"/></g>'
        . '</svg>';
}

/** A small snowflake, for the bar and the section. */
function winter_flake(string $class = ''): string
{
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true" focusable="false" class="' . e(cn('shrink-0', $class)) . '">'
        . '<path d="M12 2v20M3.3 7l17.4 10M3.3 17 20.7 7"/><path d="m9 4 3 2 3-2M9 20l3-2 3 2M4.2 10.5l2.6-1.6-.1-3.4M19.8 13.5l-2.6 1.6.1 3.4M4.2 13.5l2.6 1.6-.1 3.4M19.8 10.5l-2.6-1.6.1-3.4"/></svg>';
}

/** „31 decembrie – 2 ianuarie”, „1–2 ianuarie”, „6 ianuarie”. */
function winter_range(string $a, string $b): string
{
    [$ta, $tb] = [strtotime($a), strtotime($b)];
    $da = (int) date('j', $ta);
    $db = (int) date('j', $tb);
    $ma = MONTHS_RO[(int) date('n', $ta)];
    $mb = MONTHS_RO[(int) date('n', $tb)];
    if ($a === $b) {
        return "{$da} {$ma}";
    }
    return $ma === $mb ? "{$da}–{$db} {$ma}" : "{$da} {$ma} – {$db} {$mb}";
}

/**
 * Each clinic's days closed from today to 15 January: the legal holidays and the clinic's whole
 * days off (Absențe și zile libere → clinica), only on the days it is normally open (its hours in
 * Setări, or Monday–Friday when none are set), and the first normal day after them.
 *
 * @return list<array{clinic: array, closed: list<string>, back: ?string}>
 */
function winter_schedule(): array
{
    require_once APP_DIR . '/src/booking.php';
    $today = new DateTimeImmutable('today');
    $end = winter_end();
    $hours = location_hours();
    $holidays = array_flip(array_merge(ro_holidays((int) $today->format('Y')), ro_holidays((int) $end->format('Y'))));
    $out = [];
    foreach (clinics() as $c) {
        if ($c['id'] === null) {
            continue;
        }
        $id = (int) $c['id'];
        $open = static fn (DateTimeImmutable $d) => ($hours[$id] ?? []) !== [] ? isset($hours[$id][(int) $d->format('N')]) : (int) $d->format('N') <= 5;
        // Whole days the clinic is closed (a closure that covers the day from 00:00 to 24:00).
        $off = [];
        try {
            $rows = db_all('SELECT starts_at, ends_at FROM time_off WHERE doctor_id IS NULL AND location_id = ? AND starts_at < ? AND ends_at > ?', [$id, $end->modify('+1 day')->format('Y-m-d 00:00:00'), $today->format('Y-m-d 00:00:00')]);
        } catch (Throwable $e) {
            $rows = [];
        }
        $closed = static function (DateTimeImmutable $d) use ($holidays, $rows): bool {
            if (isset($holidays[$d->format('Y-m-d')])) {
                return true;
            }
            foreach ($rows as $r) {
                if ($r['starts_at'] <= $d->format('Y-m-d 00:00:00') && $r['ends_at'] >= $d->modify('+1 day')->format('Y-m-d 00:00:00')) {
                    return true;
                }
            }
            return false;
        };
        // Runs of closed days; the days the clinic is closed anyway (weekend) join two runs.
        $runs = [];
        $cur = null;
        for ($d = $today; $d <= $end; $d = $d->modify('+1 day')) {
            if (!$open($d)) {
                continue;
            }
            if ($closed($d)) {
                if ($cur !== null && $cur['next'] === $d->format('Y-m-d')) {
                    $cur['to'] = $d->format('Y-m-d');
                } else {
                    if ($cur !== null) {
                        $runs[] = $cur;
                    }
                    $cur = ['from' => $d->format('Y-m-d'), 'to' => $d->format('Y-m-d')];
                }
                // The next day it would be open: a closed one then continues the run.
                $n = $d->modify('+1 day');
                while (!$open($n) && $n <= $end) {
                    $n = $n->modify('+1 day');
                }
                $cur['next'] = $n->format('Y-m-d');
            } elseif ($cur !== null) {
                $runs[] = $cur;
                $cur = null;
            }
        }
        if ($cur !== null) {
            $runs[] = $cur;
        }
        $back = null;
        if ($runs !== []) {
            $d = new DateTimeImmutable(end($runs)['to']);
            for ($i = 0; $i < 30; $i++) {
                $d = $d->modify('+1 day');
                if ($open($d) && !$closed($d)) {
                    $back = $d->format('Y-m-d');
                    break;
                }
            }
        }
        $out[] = ['clinic' => $c, 'closed' => array_map(static fn ($r) => winter_range($r['from'], $r['to']), $runs), 'back' => $back];
    }
    return $out;
}

/** The thin greeting bar above the header (public pages, in season). */
function winter_bar(): void
{
    if (!winter_on()) {
        return;
    }
    $href = request_path() === '/' ? '#sarbatori' : '/#sarbatori';
    ?>
<div data-print="ascuns" class="bg-padure text-white">
  <p class="<?= CONTAINER ?> flex min-h-10 flex-wrap items-center justify-center gap-x-3 gap-y-0.5 py-2 text-center text-mic">
    <span class="inline-flex items-center gap-2"><?= winter_flake('size-4 text-menta') ?><span>Sărbători fericite de la echipa Dental Arena!</span></span>
    <a href="<?= e($href) ?>" class="font-medium text-menta underline underline-offset-[0.2em] hover:text-white hover:decoration-2 focus-visible:outline-white">Programul de sărbători</a>
  </p>
</div>
    <?php
}
