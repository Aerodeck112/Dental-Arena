<?php
/**
 * Sterilization labels (as in iStoma): a cycle of the autoclave makes a 62 mm label for each
 * pouch (clinic, content, sterilized and expiry day, cycle, autoclave, program, who ran it, a QR
 * code); a pouch opened for a patient is noted in the patient's „Sterilizare” tab by its code
 * (typed, read by a barcode reader, or the QR scanned with the phone).
 */
declare(strict_types=1);

const STERIL_DEFAULTS = [
    'autoclaves' => "Autoclav 1",
    'programs' => "134 °C, 4 min\n121 °C, 20 min",
    'contents' => "Set consultație\nSet consultație simplu\nInstrument chirurgie\nInstrument implanto\nTrusă implanto\nTrusă chirurgie\nClemă digă\nAnsă\nFreze\nFreză os\nFreză pivot\nAce endo\nClește extracție\nElevator\nComprese sterile\nLingura Black\nSondă paro\nSeringă anestezie\nFoarfecă\nPiesă dreaptă\nPiesă implanto\nChiuretă\nSistem digă\nCiocănitoare\nMatrici\nInstrument consult\nBont scanare",
    'days' => 180,
    'label_height' => 40,
];

function steril_settings(): array
{
    $s = setting('sterilizare');
    $s = array_merge(STERIL_DEFAULTS, is_array($s) ? $s : []);
    $s['days'] = max(1, min(730, (int) $s['days']));
    $s['label_height'] = in_array((int) $s['label_height'], [29, 40, 50, 62], true) ? (int) $s['label_height'] : 40;
    return $s;
}

/** The lines of a setting („Autoclav 1”, „Autoclav 2”…). @return list<string> */
function steril_lines(string $text): array
{
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static fn ($l) => $l !== '')));
}

/** The code on a pouch: the clinic's letter, the year, the cycle and the pouch, e.g. C26-0034-03. */
function steril_code(string $clinicSlug, string $day, int $cycleNo, int $packNo): string
{
    return strtoupper(substr($clinicSlug, 0, 1)) . substr($day, 2, 2) . '-' . sprintf('%04d', $cycleNo) . '-' . sprintf('%02d', $packNo);
}

/** The code inside what a reader or the phone gives (the code, or the link of the QR). */
function steril_code_from(string $input): ?string
{
    return preg_match('/([A-Z]\d{2}-\d{4}-\d{2})/', strtoupper(trim($input)), $m) ? $m[1] : null;
}

/** A pouch with its cycle, by code. */
function steril_pack(string $code): ?array
{
    return db_one('SELECT k.*, c.sterilized_on, c.expires_on, c.cycle_no, c.autoclave, c.program, c.location_id, c.notes AS cycle_notes, c.report_text, c.report_name, c.report_at, u.name AS operator FROM sterilization_packs k JOIN sterilization_cycles c ON c.id = k.cycle_id LEFT JOIN users u ON u.id = c.operator_id WHERE k.code = ?', [$code]);
}

/**
 * Makes a cycle and its pouches. $packs: [content => how many]. Returns the cycle's id.
 */
function steril_new_cycle(int $locationId, string $day, string $autoclave, string $program, array $packs, int $operatorId, ?string $notes): int
{
    $s = steril_settings();
    $slug = (string) db_value('SELECT slug FROM locations WHERE id = ?', [$locationId]);
    return db_tx(static function () use ($locationId, $day, $autoclave, $program, $packs, $operatorId, $notes, $s, $slug): int {
        $no = 1 + (int) db_value('SELECT COALESCE(MAX(cycle_no), 0) FROM sterilization_cycles WHERE location_id = ? AND YEAR(sterilized_on) = ? FOR UPDATE', [$locationId, (int) substr($day, 0, 4)]);
        $id = db_insert('sterilization_cycles', [
            'location_id' => $locationId, 'cycle_no' => $no, 'sterilized_on' => $day,
            'expires_on' => (new DateTimeImmutable($day))->modify('+' . $s['days'] . ' days')->format('Y-m-d'),
            'autoclave' => mb_substr($autoclave, 0, 80), 'program' => mb_substr($program, 0, 80), 'operator_id' => $operatorId,
            'notes' => $notes, 'created_at' => now_sql(),
        ]);
        $n = 0;
        foreach ($packs as $content => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $n++;
                db_insert('sterilization_packs', ['cycle_id' => $id, 'pack_no' => $n, 'code' => steril_code($slug, $day, $no, $n), 'content' => mb_substr((string) $content, 0, 120), 'public_token' => bin2hex(random_bytes(5))]);
            }
        }
        return $id;
    });
}

/**
 * A pouch opened for a patient: noted on the patient, once. An expired pouch, or one used for
 * someone else already, is refused. @return array{0:bool,1:string}
 */
function steril_use(string $input, array $patient, array $user): array
{
    $code = steril_code_from($input);
    $k = $code !== null ? steril_pack($code) : null;
    if ($k === null || !in_array((int) $k['location_id'], allowed_location_ids($user), true)) {
        return [false, 'Nu există un plic cu acest cod' . ($code !== null ? " ({$code})" : '') . '.'];
    }
    if ($k['patient_id'] !== null) {
        return (int) $k['patient_id'] === (int) $patient['id']
            ? [true, "Plicul {$code} era deja trecut la acest pacient."]
            : [false, "Plicul {$code} a fost folosit deja, la alt pacient, pe " . format_datetime((string) $k['used_at']) . '.'];
    }
    if ($k['expires_on'] < date('Y-m-d')) {
        return [false, "Plicul {$code} a expirat pe " . format_date($k['expires_on']) . ': nu se folosește, se resterilizează.'];
    }
    db_run('UPDATE sterilization_packs SET patient_id = ?, used_at = ?, used_by = ? WHERE id = ? AND patient_id IS NULL', [(int) $patient['id'], now_sql(), (int) $user['id'], (int) $k['id']]);
    audit('sterilizare-plic', "{$code} · {$k['content']}", null, (int) $patient['id']);
    return [true, "Plicul {$code} ({$k['content']}, sterilizat " . format_date($k['sterilized_on']) . ') a fost trecut la pacient.'];
}

/** The pouches used for a patient, newest first. */
function steril_patient_packs(int $patientId): array
{
    return db_all('SELECT k.*, c.sterilized_on, c.expires_on, c.cycle_no, c.autoclave, c.program, u.name AS who FROM sterilization_packs k JOIN sterilization_cycles c ON c.id = k.cycle_id LEFT JOIN users u ON u.id = k.used_by WHERE k.patient_id = ? ORDER BY k.used_at DESC', [$patientId]);
}

/** The public page of a pouch, where the label's QR leads (anyone who scans it, without patient data). */
function steril_public_url(array $pack): string
{
    $token = (string) ($pack['public_token'] ?? '');
    if (!preg_match('/^[a-f0-9]{10}$/', $token)) {
        $token = bin2hex(random_bytes(5));
        db_run('UPDATE sterilization_packs SET public_token = ? WHERE id = ? AND public_token IS NULL', [$token, (int) $pack['id']]);
        $token = (string) db_value('SELECT public_token FROM sterilization_packs WHERE id = ?', [(int) $pack['id']]);
    }
    return absolute_url('/plic/' . $pack['code'] . '/' . $token);
}

const STERIL_REPORT_MAX_BYTES = 1024 * 1024;

/**
 * The text of the autoclave's report as UTF-8, whatever the autoclave wrote (UTF-8, UTF-16 or the
 * Windows code page of Central Europe), with Unix line ends and no control characters.
 */
function steril_report_decode(string $raw): string
{
    if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
        $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
    } elseif (($utf16 = steril_utf16_guess($raw)) !== null) {
        // UTF-16 without its mark (a NUL byte beside each letter).
        $raw = (string) mb_convert_encoding($raw, 'UTF-8', $utf16);
    } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    } elseif (!mb_check_encoding($raw, 'UTF-8')) {
        $win = function_exists('iconv') ? @iconv('CP1250', 'UTF-8//IGNORE', $raw) : false;
        $raw = $win !== false ? $win : (string) mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-2');
    }
    // NUL bytes some autoclaves pad their files with, and the other control characters, go.
    $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $raw);
    $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? '';
    return rtrim(preg_replace("/\n{4,}/", "\n\n\n", $text) ?? $text);
}

/** 'UTF-16LE' / 'UTF-16BE' when the text is UTF-16 without its mark (NUL every other byte), else null. */
function steril_utf16_guess(string $raw): ?string
{
    $n = min(strlen($raw) - strlen($raw) % 2, 4000);
    if ($n < 4) {
        return null;
    }
    $even = $odd = 0;
    for ($i = 0; $i < $n; $i += 2) {
        $even += $raw[$i] === "\0" ? 1 : 0;
        $odd += $raw[$i + 1] === "\0" ? 1 : 0;
    }
    $half = $n / 2;
    return match (true) {
        $odd > $half * 0.4 && $even < $half * 0.05 => 'UTF-16LE',
        $even > $half * 0.4 && $odd < $half * 0.05 => 'UTF-16BE',
        default => null,
    };
}

/**
 * Attaches the autoclave's report (.txt) to a cycle (replaces an earlier one).
 *
 * @throws DomainException when the file is not a text report
 */
function steril_attach_report(int $cycleId, array $file, array $user): void
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new DomainException(($file['error'] ?? null) === UPLOAD_ERR_NO_FILE ? 'Alegeți fișierul raportului (.txt).' : 'Fișierul nu s-a încărcat. Încercați din nou.');
    }
    $raw = (string) file_get_contents($file['tmp_name']);
    if ($raw === '' || strlen($raw) > STERIL_REPORT_MAX_BYTES) {
        throw new DomainException('Raportul trebuie să fie un fișier text (.txt) de cel mult 1 MB.');
    }
    // Not an image, a PDF or an archive; then, once read, mostly letters, digits and signs (whatever
    // the autoclave's encoding, UTF-16 and NUL padding included).
    if (preg_match('/^(%PDF|\x89PNG|\xFF\xD8\xFF|GIF8|PK\x03\x04|Rar!|7z\xBC\xAF)/', $raw)) {
        throw new DomainException('Fișierul ales e o poză, un PDF sau o arhivă, nu raportul text al autoclavului (.txt).');
    }
    // A program or a binary log has many control bytes; a text has almost none (UTF-16 aside).
    $isUtf16 = str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF") || steril_utf16_guess($raw) !== null;
    if (!$isUtf16 && preg_match_all('/[\x01-\x08\x0E-\x19\x1C-\x1F\x7F]/', $raw) > max(8, strlen(rtrim($raw, "\0")) * 0.02)) {
        throw new DomainException('Fișierul nu se poate citi ca text. Trimiteți-ne fișierul, să vedem cum îl scrie autoclavul.');
    }
    $text = steril_report_decode($raw);
    $chars = mb_strlen($text);
    if (trim($text) === '') {
        throw new DomainException('Fișierul e gol.');
    }
    $readable = preg_match_all('/[\p{L}\p{N}\p{P}\p{S}\s]/u', $text);
    if ($chars > 0 && $readable / $chars < 0.8) {
        throw new DomainException('Fișierul nu se poate citi ca text. Trimiteți-ne fișierul, să vedem cum îl scrie autoclavul.');
    }
    $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', (string) ($file['name'] ?? 'raport.txt')) ?? 'raport.txt', 0, 190);
    db_update('sterilization_cycles', ['report_text' => $text, 'report_name' => $name, 'report_at' => now_sql(), 'report_by' => (int) $user['id']], 'id = :id', ['id' => $cycleId]);
    audit('sterilizare-raport', "ciclul #{$cycleId}: {$name}");
}

/**
 * What can be read at a glance in the report: the result of the cycle (when the autoclave writes
 * one), the highest temperature and pressure, and its „name: value” lines.
 *
 * @return array{result:?string,temperature:?string,pressure:?string,pairs:list<array{0:string,1:string}>}
 */
function steril_report_summary(string $text): array
{
    $lines = preg_split('/\n/', $text) ?: [];
    $result = null;
    $pairs = [];
    $temps = [];
    $pressures = [];
    foreach ($lines as $line) {
        $l = trim($line);
        if ($l === '') {
            continue;
        }
        // The result: a line about the result / the end of the cycle.
        // (English, Romanian, German and Italian, as the autoclaves write them.)
        if (preg_match('/\b(result|rezultat|status|stare|cycle|ciclu|ciclul|program|programm|ergebnis|charge|esito|ciclo)\b/iu', $l)) {
            if (preg_match('/\b(fail(ed|ure)?|error|eroare|abort(ed)?|alarm[aă]?|e[sș]uat|ne ?reu[sș]it|interrupted|întrerupt|fehler|abbruch|abgebrochen|errore|allarme|fallito|interrotto)\b/iu', $l)) {
                $result = 'fail';
            } elseif ($result === null && preg_match('/\b(passed|pass|ok|success(ful)?|completed?|correct|corect|reu[sș]it|terminat cu succes|end of cycle|erfolgreich|superato|positivo|completato|concluso)\b/iu', $l)) {
                $result = 'ok';
            }
        }
        if (preg_match_all('/(-?\d{2,3}(?:[.,]\d+)?)\s*°\s*C\b/u', $l, $m)) {
            foreach ($m[1] as $t) {
                $temps[] = (float) str_replace(',', '.', $t);
            }
        }
        if (preg_match_all('/(-?\d+(?:[.,]\d+)?)\s*(bar|kPa|mbar)\b/iu', $l, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $v = (float) str_replace(',', '.', $x[1]);
                $pressures[] = match (strtolower($x[2])) { 'kpa' => $v / 100, 'mbar' => $v / 1000, default => $v };
            }
        }
        // „Name: value” lines; not a time („00:03”) or a table row of the phases.
        if (count($pairs) < 40 && preg_match('/^([^:=]{2,40}?)\s*[:=]\s*(\S.{0,120})$/u', $l, $m)
            && preg_match('/\p{L}/u', $m[1]) && !(preg_match('/\d$/', trim($m[1])) && preg_match('/^\d/', $m[2]))) {
            $pairs[] = [trim($m[1]), trim($m[2])];
        }
    }
    $num = static fn (float $v, int $d) => number_format($v, $d, ',', '.');
    return [
        'result' => $result,
        'temperature' => $temps !== [] ? $num(max($temps), 1) . ' °C' : null,
        'pressure' => $pressures !== [] ? $num(max($pressures), 2) . ' bar' : null,
        'pairs' => $pairs,
    ];
}

/** The report of a cycle for a page: the result, the highest values, the lines and the whole text. */
function steril_report_html(array $cycle, bool $open = false): string
{
    if (($cycle['report_text'] ?? null) === null || trim((string) $cycle['report_text']) === '') {
        return '';
    }
    $r = steril_report_summary((string) $cycle['report_text']);
    $chip = match ($r['result']) {
        'ok' => '<span class="inline-flex items-center gap-1 rounded-chip bg-menta-pal px-3 py-1 font-semibold text-actiune">' . icon('check', 16) . 'Ciclu reușit (după raport)</span>',
        'fail' => '<span class="inline-flex items-center gap-1 rounded-chip bg-carmin-pal px-3 py-1 font-semibold text-carmin">' . icon('alert-triangle', 16) . 'Raportul arată o eroare</span>',
        default => '',
    };
    $facts = implode('', array_map(static fn ($x) => '<span class="rounded-chip bg-adancit px-3 py-1">' . e($x) . '</span>', array_filter([
        $r['temperature'] !== null ? 'Temperatura maximă ' . $r['temperature'] : null,
        $r['pressure'] !== null ? 'Presiunea maximă ' . $r['pressure'] : null,
    ])));
    $pairs = '';
    foreach (array_slice($r['pairs'], 0, 24) as [$k, $v]) {
        $pairs .= '<div class="flex justify-between gap-4 border-t border-linie py-1.5 first:border-t-0"><dt class="text-discret">' . e($k) . '</dt><dd class="text-right font-medium">' . e($v) . '</dd></div>';
    }
    return '<section class="mt-6" aria-labelledby="raport-autoclav"><h2 id="raport-autoclav" class="text-h3 font-semibold">Raportul autoclavului</h2>'
        . '<p class="mt-1 text-mic text-discret">' . e((string) $cycle['report_name']) . ($cycle['report_at'] ? ', încărcat ' . e(format_datetime((string) $cycle['report_at'])) : '') . '</p>'
        . ($chip . $facts !== '' ? '<p class="mt-3 flex flex-wrap gap-2 text-mic">' . $chip . $facts . '</p>' : '')
        . ($pairs !== '' ? '<dl class="mt-4 rounded-panou border border-linie bg-suprafata px-4 py-2 text-corp">' . $pairs . '</dl>' : '')
        . '<details class="mt-4 rounded-panou border border-linie bg-suprafata"' . ($open || $pairs === '' ? ' open' : '') . '><summary class="cursor-pointer px-4 py-3 font-semibold">Raportul complet</summary>'
        . '<pre class="max-h-[32rem] overflow-auto whitespace-pre-wrap break-words border-t border-linie px-4 py-3 font-mono text-[0.8125rem] leading-snug">' . e((string) $cycle['report_text']) . '</pre></details></section>';
}
