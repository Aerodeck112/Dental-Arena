<?php
/**
 * The panel's accounts. Five roles: suport tehnic (VITIM, the IT who configures: everything, with
 * the settings and the accounts), administrator (everything else; the settings and the accounts too
 * while there is no technical account), administrator medic (an administrator who is also one of
 * the doctors: both at once), recepție and medic (the clinics ticked on their account). Passwords are stored with
 * password_hash; ten wrong passwords in 15 minutes lock the login for that address and network.
 */
declare(strict_types=1);

require_once __DIR__ . '/security.php';

const ROLES = ['admin' => 'Administrator', 'admin-medic' => 'Administrator medic', 'receptie' => 'Recepție', 'medic' => 'Medic', 'asistent' => 'Asistent(ă) medical(ă)', 'tehnic' => 'Suport tehnic (VITIM)'];
/** The roles that administer (see everything, both clinics). */
const ADMIN_ROLES = ['admin', 'admin-medic', 'tehnic'];
/** What each role may do beyond the clinics ticked on the account. */
const PERMISSIONS = [
    'medical' => ['admin', 'medic', 'asistent'],  // anamneza, odontograma, note clinice (asistentele le văd și le completează)
    'plans.manage' => ['admin', 'medic'],     // planuri de tratament (recepția le vede, pentru facturare)
    'procedures' => ['admin', 'medic', 'receptie'],  // procedurile efectuate (fiecare medic le trece pe ale lui)
    'procedures.pay' => ['admin', 'receptie', 'medic'],  // plățile pentru proceduri (medicii le trec și ei)
    'billing' => ['admin', 'receptie'],       // facturi și încasări
    'billing.cancel' => ['admin'],
    'documents.delete' => ['admin'],
    'reports.finance' => ['admin'],
    'gdpr' => ['admin'],
    'audit' => ['admin'],
];

/** The money part (invoices, payments, balances) waits for stage 2: off until VITIM turns it on. */
const FINANCE_PERMISSIONS = ['billing', 'billing.cancel', 'reports.finance'];

function can(string $permission, ?array $user = null): bool
{
    $user ??= current_user();
    if ($user === null || (in_array($permission, FINANCE_PERMISSIONS, true) && !finance_on())) {
        return false;
    }
    // An account with its own ledger (Utilizatori → „Registru separat”) adds procedures and takes
    // the payments itself, a doctor too.
    if (in_array($permission, ['procedures', 'procedures.pay'], true) && (int) ($user['own_ledger'] ?? 0) === 1) {
        return true;
    }
    // The administrator medic has what the administrator has and what the doctor has.
    $roles = $user['role'] === 'admin-medic' ? ['admin', 'medic'] : [$user['role']];
    return $user['role'] === 'tehnic' || array_intersect($roles, PERMISSIONS[$permission] ?? ['admin']) !== [];
}

function finance_on(): bool
{
    return (bool) setting('modul_financiar');
}

const LOGIN_MAX_ATTEMPTS = 10;
const LOGIN_WINDOW_MINUTES = 15;

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    session_begin();
    $id = $_SESSION['user_id'] ?? null;
    $user = null;
    if ($id) {
        $row = db_one('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
        // A password change ends the other sessions of the account.
        $idle = security_settings()['inactivitate_minute'];
        if ($row && hash_equals((string) ($_SESSION['pw'] ?? ''), substr($row['password_hash'], -16)) && (int) ($_SESSION['sv'] ?? 0) === (int) ($row['session_version'] ?? 0)) {
            // Signed out after the minutes of inactivity of the rule (Setări → Securitate).
            if ($idle > 0 && isset($_SESSION['seen']) && time() - (int) $_SESSION['seen'] > $idle * 60) {
                unset($_SESSION['user_id'], $_SESSION['pw'], $_SESSION['sv'], $_SESSION['seen']);
                flash('Ați fost scos din panou după ' . count_ro($idle, 'un minut', 'minute') . ' fără activitate. Intrați din nou.', 'info');
                return $user = null;
            }
            $_SESSION['seen'] = time();
            $row['locationIds'] = array_map('intval', array_column(db_all('SELECT location_id FROM user_locations WHERE user_id = ?', [$row['id']]), 'location_id'));
            $user = $row;
        } else {
            unset($_SESSION['user_id'], $_SESSION['pw'], $_SESSION['sv'], $_SESSION['seen']);
        }
    }
    return $user;
}

/** An administrator, or the technical account (which sees everything an administrator sees). */
function is_admin(?array $u = null): bool
{
    $u ??= current_user();
    return $u !== null && in_array($u['role'], ADMIN_ROLES, true);
}

/** A doctor's account: the doctor, or the administrator who is also a doctor. */
function is_doctor(?array $u = null): bool
{
    $u ??= current_user();
    return $u !== null && in_array($u['role'], ['medic', 'admin-medic'], true);
}

function is_tech(?array $u = null): bool
{
    $u ??= current_user();
    return $u !== null && $u['role'] === 'tehnic';
}

function tech_account_exists(): bool
{
    static $yes = null;
    return $yes ??= (bool) db_value("SELECT 1 FROM users WHERE role = 'tehnic' AND active = 1 LIMIT 1");
}

/** Settings, accounts, tablets, updates: VITIM's; the administrator's only while VITIM has no account. */
function can_configure(?array $u = null): bool
{
    $u ??= current_user();
    return is_tech($u) || (is_admin($u) && !tech_account_exists());
}

/**
 * Whether a user sees every clinic: an administrator and the technical account do; an
 * „Administrator medic” only the clinics ticked on his account (one is the doctor-administrator
 * of Cristești and sees both, another of Luduș and sees Luduș), all when none is ticked.
 */
function all_clinics(?array $u = null): bool
{
    $u ??= current_user();
    if ($u === null || !is_admin($u)) {
        return false;
    }
    if ($u['role'] !== 'admin-medic' || ($u['locationIds'] ?? []) === []) {
        return true;
    }
    return array_diff(array_map('intval', array_column(db_all('SELECT id FROM locations'), 'id')), $u['locationIds']) === [];
}

/** The day an account's procedures and payments begin („Luduș 2” starts from zero), or null. */
function history_from(?array $u = null): ?string
{
    $u ??= current_user();
    return $u !== null && !is_admin($u) && !empty($u['history_from']) ? (string) $u['history_from'] : null;
}

/** The clinic ids a user may see: all for an administrator, else the ticked ones. */
function allowed_location_ids(?array $u = null): array
{
    $u ??= current_user();
    if ($u === null) {
        return [];
    }
    if (all_clinics($u)) {
        return array_map('intval', array_column(db_all('SELECT id FROM locations'), 'id'));
    }
    return $u['locationIds'];
}

/** Sends a visitor without an account to the login page; a user without the right role to the panel's start. */
function require_login(bool $adminOnly = false): array
{
    $u = current_user();
    if ($u === null) {
        redirect('/admin/intrare?inapoi=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '/admin'));
    }
    if ((int) $u['must_change_password'] === 1 && request_path() !== '/admin/cont' && request_path() !== '/admin/iesire') {
        flash('Alegeți o parolă nouă înainte de a continua.', 'info');
        redirect('/admin/cont');
    }
    // The rule asks the second factor of this account and it is not set up yet: it is set up now.
    if (two_factor_required($u) && !two_factor_on($u) && !in_array(request_path(), ['/admin/securitate', '/admin/iesire'], true)) {
        flash('Pentru siguranță, contul dumneavoastră are nevoie de dubla autentificare. Configurați-o acum (durează un minut).', 'info');
        redirect('/admin/securitate');
    }
    if ($adminOnly && !is_admin($u)) {
        flash('Pagina este doar pentru administratori.', 'eroare');
        redirect('/admin');
    }
    return $u;
}

/** @return string|null an error message, or null when logged in */
function attempt_login(string $email, string $password): ?string
{
    $email = mb_strtolower(trim($email));
    $ip = client_ip_hash();
    $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_MINUTES * 60);
    $tries = (int) db_value('SELECT COUNT(*) FROM login_attempts WHERE (ip_hash = ? OR email = ?) AND created_at > ?', [$ip, $email, $since]);
    if ($tries >= LOGIN_MAX_ATTEMPTS) {
        return 'Prea multe încercări. Așteptați ' . LOGIN_WINDOW_MINUTES . ' minute și încercați din nou.';
    }
    $user = db_one('SELECT * FROM users WHERE email = ? AND active = 1', [$email]);
    if ($user === null || !password_verify($password, $user['password_hash'])) {
        db_insert('login_attempts', ['email' => $email, 'ip_hash' => $ip, 'created_at' => now_sql()]);
        // The same work whether or not the account exists.
        if ($user === null) {
            password_verify($password, password_hash('fara-cont', PASSWORD_DEFAULT));
        }
        return 'E-mailul sau parola nu sunt corecte.';
    }
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $user['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        db_update('users', ['password_hash' => $user['password_hash']], 'id = :id', ['id' => $user['id']]);
    }
    // The second factor: the code from the phone, unless this computer is remembered.
    if (two_factor_on($user) && !device_trusted((int) $user['id'])) {
        session_begin();
        session_regenerate_id(true);
        $_SESSION['2fa'] = ['uid' => (int) $user['id'], 'at' => time()];
        return LOGIN_NEEDS_CODE;
    }
    login_finish($user, two_factor_on($user) ? 'parolă, calculator ținut minte' : 'parolă');
    return null;
}

/** The account waiting for its code (the password was right, at most 10 minutes ago), or null. */
function login_pending_user(): ?array
{
    session_begin();
    $p = $_SESSION['2fa'] ?? null;
    if (!is_array($p) || (int) ($p['at'] ?? 0) < time() - 600) {
        unset($_SESSION['2fa']);
        return null;
    }
    $u = db_one('SELECT * FROM users WHERE id = ? AND active = 1', [(int) $p['uid']]);
    return $u !== null && two_factor_on($u) ? $u : null;
}

/**
 * The code from the phone (or a recovery code) after the password. Wrong codes count as wrong
 * passwords (the same lock after too many).
 *
 * @return string|null an error message, or null when logged in
 */
function login_with_code(string $code, bool $remember): ?string
{
    $user = login_pending_user();
    if ($user === null) {
        return 'Au trecut mai mult de 10 minute. Intrați din nou cu e-mailul și parola.';
    }
    $email = (string) $user['email'];
    $ip = client_ip_hash();
    $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_MINUTES * 60);
    if ((int) db_value('SELECT COUNT(*) FROM login_attempts WHERE (ip_hash = ? OR email = ?) AND created_at > ?', [$ip, $email, $since]) >= LOGIN_MAX_ATTEMPTS) {
        return 'Prea multe încercări. Așteptați ' . LOGIN_WINDOW_MINUTES . ' minute și încercați din nou.';
    }
    $secret = secret_open((string) $user['totp_secret']);
    $digits = preg_replace('/\D/', '', $code) ?? '';
    $how = null;
    if (strlen($digits) === 6 && ($step = totp_verify($secret, $digits, $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null)) !== null) {
        db_update('users', ['totp_last_step' => $step], 'id = :id', ['id' => (int) $user['id']]);
        $how = 'cod din aplicație';
    } elseif (strlen($digits) !== 6 && recovery_code_use($user, $code)) {
        $how = 'cod de rezervă (au rămas ' . recovery_codes_left(db_one('SELECT * FROM users WHERE id = ?', [(int) $user['id']])) . ')';
    }
    if ($how === null) {
        db_insert('login_attempts', ['email' => $email, 'ip_hash' => $ip, 'created_at' => now_sql()]);
        audit('cod-gresit', $email, (int) $user['id']);
        return 'Codul nu este corect. Scrieți codul de acum din aplicație (se schimbă la 30 de secunde).';
    }
    unset($_SESSION['2fa']);
    login_finish($user, $how);
    if ($remember) {
        device_remember((int) $user['id']);
    }
    return null;
}

/** Signs the account in (after the password, and the code when it has one). */
function login_finish(array $user, string $how = ''): void
{
    $email = (string) $user['email'];
    session_begin();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['pw'] = substr($user['password_hash'], -16);
    $_SESSION['sv'] = (int) ($user['session_version'] ?? 0);
    $_SESSION['seen'] = time();
    db_update('users', ['last_login_at' => now_sql()], 'id = :id', ['id' => $user['id']]);
    db_run('DELETE FROM login_attempts WHERE email = ? OR created_at < ?', [$email, date('Y-m-d H:i:s', time() - LOGIN_WINDOW_MINUTES * 60)]);
    audit('autentificare', $email . ($how !== '' ? " · {$how}" : ''), (int) $user['id']);
}

function logout(): void
{
    session_begin();
    $_SESSION = [];
    session_regenerate_id(true);
}

/**
 * „Închideți toate sesiunile”: every browser where the account is signed in is signed out at its
 * next click. With $keepThis, the browser that asked stays signed in.
 */
function end_all_sessions(int $userId, bool $keepThis = false): void
{
    db_run('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
    // The remembered computers ask the code again too.
    devices_forget($userId);
    session_begin();
    if ($keepThis && (int) ($_SESSION['user_id'] ?? 0) === $userId) {
        $_SESSION['sv'] = (int) db_value('SELECT session_version FROM users WHERE id = ?', [$userId]);
    }
}

/** Sets a password and keeps the current session (other sessions of the account end). */
function set_password(int $userId, string $password, bool $mustChange = false): void
{
    $hash = password_hash($password, PASSWORD_DEFAULT);
    db_update('users', ['password_hash' => $hash, 'must_change_password' => $mustChange ? 1 : 0], 'id = :id', ['id' => $userId]);
    session_begin();
    if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
        $_SESSION['pw'] = substr($hash, -16);
    }
}

function password_problem(string $password): ?string
{
    $min = security_settings()['parola_min'];
    if (mb_strlen($password) < $min) {
        return "Parola trebuie să aibă cel puțin {$min} caractere.";
    }
    if (in_array(mb_strtolower($password), ['parola-demo-2026', 'dentalarena', '1234567890', 'parola1234'], true)) {
        return 'Alegeți o parolă mai greu de ghicit.';
    }
    return null;
}

function audit(string $action, string $detail = '', ?int $userId = null, ?int $patientId = null): void
{
    try {
        $row = ['user_id' => $userId ?? (current_user()['id'] ?? null), 'action' => $action, 'detail' => mb_substr($detail, 0, 2000), 'created_at' => now_sql()];
        if ($patientId !== null) {
            $row['patient_id'] = $patientId;
        }
        db_insert('audit_log', $row);
    } catch (Throwable $e) {
        app_log('warning', 'audit: ' . $e->getMessage());
    }
}
