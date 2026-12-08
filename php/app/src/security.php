<?php
/**
 * The panel's security: two-factor login with an authenticator app (TOTP, RFC 6238: Google or
 * Microsoft Authenticator and the like), the recovery codes, the computers that are remembered
 * for some days, and the rules VITIM sets in Setări → Securitate (who must use the second factor,
 * sign-out after inactivity, the password's length).
 */
declare(strict_types=1);

const SECURITY_DEFAULTS = [
    // Who must use the code from the phone: 'toti', 'administratori' (administrators and VITIM), 'optional'.
    'doi_factori' => 'administratori',
    // A computer that asks no code for so many days (0: the code at every login).
    'tine_minte_zile' => 30,
    // Signed out after so many minutes without any click (0: never, only when the browser closes):
    // a working day, so that a doctor at a long intervention finds the panel still open.
    'inactivitate_minute' => 480,
    'parola_min' => 10,
];
const TOTP_ISSUER = 'Dental Arena';
const DEVICE_COOKIE = 'da_dispozitiv';
/** Marker returned by attempt_login() when the password is right and the code is still needed. */
const LOGIN_NEEDS_CODE = "\0cod";

function security_settings(): array
{
    $s = setting('securitate');
    $s = array_merge(SECURITY_DEFAULTS, is_array($s) ? $s : []);
    $s['doi_factori'] = in_array($s['doi_factori'], ['toti', 'administratori', 'optional'], true) ? $s['doi_factori'] : 'administratori';
    $s['tine_minte_zile'] = in_array((int) $s['tine_minte_zile'], [0, 1, 7, 30], true) ? (int) $s['tine_minte_zile'] : 30;
    $s['inactivitate_minute'] = in_array((int) $s['inactivitate_minute'], [0, 15, 30, 60, 120, 240, 480], true) ? (int) $s['inactivitate_minute'] : 480;
    $s['parola_min'] = in_array((int) $s['parola_min'], [10, 12, 14, 16], true) ? (int) $s['parola_min'] : 10;
    return $s;
}

/** Whether VITIM switched the second factor off for this account (Utilizatori → cont). */
function two_factor_exempt(array $user): bool
{
    return !empty($user['two_factor_exempt']);
}

/** Whether the account must have the second factor (by the rule in Setări → Securitate). */
function two_factor_required(array $user): bool
{
    if (two_factor_exempt($user)) {
        return false;
    }
    $rule = security_settings()['doi_factori'];
    return $rule === 'toti' || ($rule === 'administratori' && in_array($user['role'], ADMIN_ROLES, true));
}

function two_factor_on(array $user): bool
{
    return !two_factor_exempt($user) && !empty($user['totp_secret']) && !empty($user['totp_enabled_at']);
}

// ── TOTP ────────────────────────────────────────────────────────────────────────────────────

function base32_encode(string $bin): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32_decode(string $text): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $text) ?? '')) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** A new secret for the app (160 bits, as the apps expect), in base32. */
function totp_new_secret(): string
{
    return base32_encode(random_bytes(20));
}

/** The 6-digit code of a 30-second step. */
function totp_code(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode($secret), true);
    $offset = ord($hash[19]) & 0x0F;
    $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/**
 * Checks a code: the step now, one before or after (a phone's clock a little off). A step already
 * used ($lastStep) does not count twice. Returns the step of the code, or null.
 */
function totp_verify(string $secret, string $code, ?int $lastStep = null): ?int
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) {
        return null;
    }
    $now = intdiv(time(), 30);
    foreach ([0, -1, 1] as $d) {
        $step = $now + $d;
        if (($lastStep === null || $step > $lastStep) && hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

/** The link the app reads from the QR code. */
function totp_uri(string $email, string $secret): string
{
    return 'otpauth://totp/' . rawurlencode(TOTP_ISSUER . ':' . $email) . '?secret=' . $secret . '&issuer=' . rawurlencode(TOTP_ISSUER) . '&algorithm=SHA1&digits=6&period=30';
}

// ── Recovery codes (for a lost phone) ─────────────────────────────────────────────────────

/** Ten new codes, shown once; only their hashes are kept. @return list<string> */
function recovery_codes_new(int $userId): array
{
    $codes = [];
    $hashes = [];
    for ($i = 0; $i < 10; $i++) {
        $c = substr(bin2hex(random_bytes(5)), 0, 5) . '-' . substr(bin2hex(random_bytes(5)), 0, 5);
        $codes[] = $c;
        $hashes[] = password_hash($c, PASSWORD_DEFAULT);
    }
    db_update('users', ['totp_recovery' => json_encode($hashes)], 'id = :id', ['id' => $userId]);
    return $codes;
}

/** A recovery code that matches is used up. */
function recovery_code_use(array $user, string $code): bool
{
    $code = strtolower(trim($code));
    $hashes = json_decode((string) ($user['totp_recovery'] ?? '[]'), true) ?: [];
    foreach ($hashes as $i => $h) {
        if (password_verify($code, (string) $h)) {
            unset($hashes[$i]);
            db_update('users', ['totp_recovery' => json_encode(array_values($hashes))], 'id = :id', ['id' => (int) $user['id']]);
            return true;
        }
    }
    return false;
}

function recovery_codes_left(array $user): int
{
    return count(json_decode((string) ($user['totp_recovery'] ?? '[]'), true) ?: []);
}

// ── Remembered computers ─────────────────────────────────────────────────────────────────

/**
 * The cookie of a remembered computer, one per account: a computer of the clinic is shared (the
 * reception, the doctors), and each account that ticks „Țineți minte” keeps its own.
 */
function device_cookie_name(int $userId): string
{
    return DEVICE_COOKIE . '_' . $userId;
}

/** The computer asks no code for the days of the rule: a random token in a cookie, its hash kept. */
function device_remember(int $userId): void
{
    $days = security_settings()['tine_minte_zile'];
    if ($days <= 0) {
        return;
    }
    $token = bin2hex(random_bytes(32));
    $id = db_insert('user_devices', [
        'user_id' => $userId, 'token_hash' => hash('sha256', $token), 'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190),
        'created_at' => now_sql(), 'last_used_at' => now_sql(), 'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400),
    ]);
    setcookie(device_cookie_name($userId), $id . '.' . $token, ['expires' => time() + $days * 86400, 'path' => '/admin', 'secure' => str_starts_with(site_url(), 'https://'), 'httponly' => true, 'samesite' => 'Lax']);
}

/** Whether this computer is remembered for the account (and the rule still allows it). */
function device_trusted(int $userId): bool
{
    if (security_settings()['tine_minte_zile'] <= 0) {
        return false;
    }
    // The account's own cookie; the one shared by all accounts before (December 2026) still counts.
    foreach ([device_cookie_name($userId), DEVICE_COOKIE] as $name) {
        if (!preg_match('/^(\d+)\.([a-f0-9]{64})$/', (string) ($_COOKIE[$name] ?? ''), $m)) {
            continue;
        }
        $d = db_one('SELECT * FROM user_devices WHERE id = ? AND user_id = ? AND expires_at > ?', [(int) $m[1], $userId, now_sql()]);
        if ($d !== null && hash_equals((string) $d['token_hash'], hash('sha256', $m[2]))) {
            db_update('user_devices', ['last_used_at' => now_sql()], 'id = :id', ['id' => (int) $d['id']]);
            return true;
        }
    }
    return false;
}

/** Every remembered computer of the account asks the code again. */
function devices_forget(int $userId): void
{
    db_run('DELETE FROM user_devices WHERE user_id = ?', [$userId]);
}

/** The second factor switched off for an account (lost phone: VITIM resets it; it is set up again at the next login). */
function two_factor_reset(int $userId): void
{
    db_update('users', ['totp_secret' => null, 'totp_enabled_at' => null, 'totp_last_step' => null, 'totp_recovery' => null], 'id = :id', ['id' => $userId]);
    devices_forget($userId);
}

/** „Chrome pe Windows”, from a browser's User-Agent. */
function device_label(string $ua): string
{
    $browser = match (true) {
        str_contains($ua, 'Edg/') => 'Edge',
        str_contains($ua, 'OPR/') => 'Opera',
        str_contains($ua, 'Firefox/') => 'Firefox',
        str_contains($ua, 'Chrome/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        default => 'Browser',
    };
    $os = match (true) {
        str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'iPhone') => 'iPhone',
        str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'Mac OS') => 'Mac',
        str_contains($ua, 'Linux') => 'Linux',
        default => '',
    };
    return $browser . ($os !== '' ? " pe {$os}" : '');
}
