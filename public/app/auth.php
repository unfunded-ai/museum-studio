<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/request_security.php';
require_once __DIR__ . '/studio_identity.php';
require_once __DIR__ . '/sample_benchmark.php';

function current_user(): ?array
{
    static $loaded = false;
    static $user = null;

    if ($loaded) {
        return $user;
    }
    $loaded = true;

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId < 1 || !installed()) {
        return null;
    }

    $identity = db()->prepare(
        "SELECT id,security_version FROM users WHERE id = :id AND status = 'active' LIMIT 1"
    );
    $identity->execute(['id' => $userId]);
    $identityRow = $identity->fetch();
    if (!$identityRow || !security_session_is_current($_SESSION, $identityRow)) {
        unset($_SESSION['user_id'], $_SESSION['security_version'], $_SESSION['authenticated_at']);
        clear_active_studio();
        return null;
    }

    $memberships = studio_memberships_for_user($userId);
    if ($memberships === []) {
        unset($_SESSION['user_id']);
        clear_active_studio();
        return null;
    }

    $studioId = active_studio_id();
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if ((int) $membership['studio_id'] === $studioId) {
            $activeMembership = $membership;
            break;
        }
    }

    if ($activeMembership === null && count($memberships) === 1) {
        $activeMembership = $memberships[0];
        $studioId = (int) $activeMembership['studio_id'];
        select_active_studio($userId, $studioId);
    }

    if ($activeMembership === null) {
        clear_active_studio();
        return null;
    }

    if(($activeMembership['account_kind']??'artist')==='artist')account_lifecycle_request_lock(db(),$studioId);

    $query = db()->prepare(
        "SELECT u.id, u.email, u.display_name, u.status, u.security_version, u.email_verified_at,
                s.id AS studio_id, s.name AS studio_name, s.slug AS studio_slug,
                s.account_kind, s.country_code, s.currency_code,
                m.role AS studio_role, m.version AS membership_version
         FROM users u
         INNER JOIN studio_memberships m ON m.user_id = u.id
         INNER JOIN studios s ON s.id = m.studio_id
         WHERE u.id = :id
           AND s.id = :studio_id
           AND u.status = 'active'
           AND m.status = 'active'
           AND s.status = 'active'
         LIMIT 1"
    );
    $query->execute(['id' => $userId, 'studio_id' => $studioId]);
    $row = $query->fetch();

    if (!$row) {
        clear_active_studio();
        return null;
    }

    $row['display_name'] = account_scoped_display_name($row);
    $user = $row;
    return $user;
}

function require_auth(): array
{
    $user = current_user();
    if ($user === null) {
        if ((int) ($_SESSION['user_id'] ?? 0) > 0) {
            redirect(url('choose-studio'));
        }
        redirect(url('login'));
    }
    return $user;
}

/** The first artist Studio this login can open, so a direct sign-in lands there; null when there is none. */
function login_membership(PDO $pdo, int $userId): ?array
{
    $query = $pdo->prepare(
        "SELECT s.id AS studio_id
         FROM studio_memberships m
         INNER JOIN studios s ON s.id=m.studio_id
         WHERE m.user_id=:user_id AND m.status='active' AND s.status='active' AND s.account_kind='artist'
         ORDER BY s.id"
    );
    $query->execute(['user_id' => $userId]);
    $memberships = $query->fetchAll();
    if(function_exists('account_emergency_access_denied'))$memberships=array_values(array_filter($memberships,static fn(array $membership):bool=>!account_emergency_access_denied($pdo,(int)$membership['studio_id'])));
    return $memberships === [] ? null : $memberships[0];
}

function complete_authenticated_login(PDO $pdo, array $identity, ?int $studioId = null): void
{
    session_regenerate_id(true);
    foreach (security_authenticated_session($identity) as $key => $value) $_SESSION[$key] = $value;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    clear_active_studio();
    $memberships = studio_memberships_for_user((int) $identity['id']);
    // A direct sign-in never lands in a protected showcase or benchmark
    // Studio: landing there would immediately end the fresh session again.
    $isProtected = static fn(int $id): bool => function_exists('protected_account_info') && protected_account_info($id) !== null;
    if ($studioId !== null && $isProtected($studioId)) $studioId = null;
    $open = array_values(array_filter($memberships, static fn(array $m): bool => !$isProtected((int) $m['studio_id'])));
    if ($studioId !== null) {
        select_active_studio((int) $identity['id'], $studioId);
    } elseif (count($open) === 1) {
        select_active_studio((int) $identity['id'], (int) $open[0]['studio_id']);
    }
    $update = $pdo->prepare('UPDATE users SET last_login_at=:last_login_at WHERE id=:id');
    $update->execute(['last_login_at' => gmdate('Y-m-d H:i:s'), 'id' => (int) $identity['id']]);
}

function attempt_login(string $email, string $password): bool
{
    $email = strtolower(trim($email));
    $pdo = db();
    $attemptId = security_begin_attempt($pdo, 'login', $email);
    if ($attemptId === null) {
        flash('error', 'Too many attempts. Wait a few minutes and try again.');
        audit_event('login.throttled', null, null, ['subject' => substr(security_attempt_hash(security_application_key(), 'login', $email), 0, 16)]);
        return false;
    }

    $query = $pdo->prepare(
        "SELECT id, password_hash, security_version FROM users
         WHERE email = :email AND status = 'active'
         LIMIT 1"
    );
    $query->execute(['email' => $email]);
    $row = $query->fetch();

    if (!$row || !password_verify($password, (string) $row['password_hash'])) {
        security_finish_attempt($pdo, $attemptId, 'failure');
        audit_event('login.failed', null, null, ['subject' => substr(security_attempt_hash(security_application_key(), 'login', $email), 0, 16)]);
        return false;
    }

    security_finish_attempt($pdo, $attemptId, 'success');
    $membership = login_membership($pdo, (int) $row['id']);
    complete_authenticated_login($pdo, $row, is_array($membership) ? (int) $membership['studio_id'] : null);
    audit_event('login.succeeded', (int) $row['id']);
    return true;
}

function logout_user(): void
{
    $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    if ($userId) {
        audit_event('logout', $userId);
    }

    clear_active_studio();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

/** New signup passwords are checked before any database lookup. */
function assert_signup_password(string $password): void
{
    if (!security_password_policy_is_valid($password)) {
        throw new InvalidArgumentException('Choose a password of at least 12 characters, including one symbol such as $ # ? !');
    }
}

/**
 * Everything that can be judged about a new account before anything is saved.
 */
function assert_artist_account_details(string $email, string $password, string $displayName, string $studioName): void
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    assert_signup_password($password);
    if (trim($displayName) === '' || trim($studioName) === '') throw new InvalidArgumentException('Add your name and studio name.');

    $exists = db()->prepare('SELECT id FROM users WHERE email=:email LIMIT 1');
    $exists->execute(['email' => strtolower(trim($email))]);
    if ($exists->fetchColumn()) throw new InvalidArgumentException('An account already uses that email address. Try signing in or reset its password.');
}

function available_studio_slug(PDO $pdo, string $studioName): string
{
    $baseSlug = studio_slug($studioName);
    $slug = $baseSlug;
    $suffix = 1;
    $slugQuery = $pdo->prepare('SELECT id FROM studios WHERE slug=:slug LIMIT 1');
    while (true) {
        $slugQuery->execute(['slug' => $slug]);
        if (!$slugQuery->fetchColumn()) return $slug;
        $suffix++;
        $slug = substr($baseSlug, 0, 150) . '-' . $suffix;
    }
}

function create_artist_account(string $email, string $password, string $displayName, string $studioName, ?array $signupOptions = null, bool $passwordRequired = false): int
{
    $email = strtolower(trim($email));
    $displayName = trim($displayName);
    $studioName = trim($studioName);
    assert_artist_account_details($email, $password, $displayName, $studioName);

    $pdo = db();
    $slug = available_studio_slug($pdo, $studioName);

    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (:email,:hash,:name,:status,:created,:updated)')->execute([
            'email' => $email, 'hash' => password_hash($password, PASSWORD_DEFAULT),
            'name' => $displayName, 'status' => 'active', 'created' => $now, 'updated' => $now,
        ]);
        $userId = (int) $pdo->lastInsertId();
        if ($passwordRequired) $pdo->prepare('UPDATE users SET password_required=1 WHERE id=?')->execute([$userId]);
        $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (:owner,:name,:slug,:country,:currency,:status,:created,:updated)')->execute([
            'owner' => $userId, 'name' => $studioName, 'slug' => $slug,
            'country' => 'US', 'currency' => 'USD', 'status' => 'active', 'created' => $now, 'updated' => $now,
        ]);
        $studioId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO studio_memberships (studio_id,user_id,role,status,version,created_at,updated_at) VALUES (:studio,:user,:role,:status,1,:created,:updated)')->execute([
            'studio' => $studioId, 'user' => $userId, 'role' => 'owner', 'status' => 'active', 'created' => $now, 'updated' => $now,
        ]);
        if ($signupOptions !== null) signup_initialize($pdo, $studioId, $signupOptions);
        // Account and private website are one signup operation; either both persist or neither does.
        microsite_ensure($pdo, $studioId, ['artist_name' => $displayName]);
        account_lifecycle_identity($pdo,$studioId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    audit_event('account.created', $userId, $studioId);
    return $userId;
}

/** The request time in the studio's own time zone (Settings, Studio), UTC when none is set. */
function password_reset_request_time(int $studioId = 0): string
{
    $zone = new DateTimeZone('UTC');
    if ($studioId > 0 && function_exists('studio_setting')) {
        require_once __DIR__ . '/studio_time.php';
        $zone = studio_timezone($studioId);
    }
    return (new DateTimeImmutable('now', $zone))->format('M j, Y, g:i A T');
}

/** A plain "Browser on system" label for the reset email. Never the raw user agent. */
function password_reset_request_device(string $agent): string
{
    $browser = match (true) {
        str_contains($agent, 'Edg/') => 'Edge',
        str_contains($agent, 'Firefox/') => 'Firefox',
        str_contains($agent, 'Chrome/') => 'Chrome',
        str_contains($agent, 'Safari/') => 'Safari',
        default => 'A browser',
    };
    $system = match (true) {
        str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iPhone or iPad',
        str_contains($agent, 'Android') => 'Android',
        str_contains($agent, 'Windows') => 'Windows',
        str_contains($agent, 'Mac OS') => 'Mac',
        str_contains($agent, 'Linux') => 'Linux',
        default => 'an unknown device',
    };
    return $browser . ' on ' . $system;
}

function password_reset_email_content(array $user, string $link): array
{
    $artist = (string) $user['display_name'];
    $studio = (string) $user['studio_name'];
    return [
        'text' => "Hello {$artist},\n\nUse this link within one hour to choose a new password for {$studio}:\n\n{$link}\n\nIf you did not ask for this, you can ignore this email.",
        'html' => mail_render_template('password_reset', [
            'action_url' => $link,
            'site_url' => studio_canonical_origin() . (function_exists('website_url') ? website_url('home') : '/'),
            'requested_at' => password_reset_request_time((int) ($user['studio_id'] ?? 0)),
            'request_device' => password_reset_request_device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            'request_location' => 'Not recorded',
            'recipient_email' => (string) $user['email'],
            'artist_name' => $artist,
            'studio_name' => $studio,
        ]) ?? '',
    ];
}

/**
 * Returns 'sent' when the email was handed over, 'failed' when it was not, and
 * 'unknown' when nothing was attempted (no such account, or too many tries).
 * When the web host has email switched off the answer is 'failed' for every
 * address, so the answer never reveals whether an account exists. When mail is
 * on but the host refuses one message, 'failed' can only follow a real account
 * (a message is only attempted for one); on this one-owner copy that is
 * acceptable, because the owner locked out by a broken mail setup must be told.
 */
function request_password_reset(string $email): string
{
    $email = strtolower(trim($email));
    $pdo = db();
    $mailOff = function_exists('mail_configured') && !mail_configured();
    $attemptId = security_begin_attempt($pdo, 'password_reset', $email);
    if ($attemptId === null) return $mailOff ? 'failed' : 'unknown';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        security_finish_attempt($pdo, $attemptId, 'success');
        return $mailOff ? 'failed' : 'unknown';
    }
    $query = $pdo->prepare("SELECT u.id,u.email,u.display_name,m.studio_id,s.name AS studio_name FROM users u LEFT JOIN studio_memberships m ON m.user_id=u.id AND m.status='active' LEFT JOIN studios s ON s.id=m.studio_id WHERE u.email=:email AND u.status='active' ORDER BY m.created_at LIMIT 1");
    $query->execute(['email' => $email]);
    $user = $query->fetch();
    if (!$user || empty($user['studio_id'])) {
        security_finish_attempt($pdo, $attemptId, 'success');
        return $mailOff ? 'failed' : 'unknown';
    }

    $token = bin2hex(random_bytes(32));
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=:used WHERE user_id=:user_id AND used_at IS NULL')->execute(['used' => $now, 'user_id' => (int) $user['id']]);
        $pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,created_at) VALUES (:user,:hash,:expires,:created)')->execute([
            'user' => (int) $user['id'], 'hash' => hash('sha256', $token),
            'expires' => gmdate('Y-m-d H:i:s', time() + 3600), 'created' => $now,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        security_finish_attempt($pdo, $attemptId, 'failure');
        throw $exception;
    }
    $link = canonical_studio_url(url('reset-password', ['token' => $token]));
    // Owner decision 23 Sep 2026: the approved designed reset email, with the plain text as fallback.
    $message = password_reset_email_content($user, $link);
    $result = send_email((int) $user['studio_id'], (string) $user['email'], (string) $user['display_name'], 'Reset your password', $message['text'], 'password-reset:' . (int) $user['id'], mail_from_address(), $message['html']); // no-reply, owner decision 23 Sep 2026
    security_finish_attempt($pdo, $attemptId, 'success');
    audit_event('password_reset.requested', (int) $user['id'], (int) $user['studio_id']);
    return $result === 'sent' ? 'sent' : 'failed';
}

function reset_password_with_token(string $token, string $password): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !security_password_policy_is_valid($password)) return false;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT id,user_id FROM password_reset_tokens WHERE token_hash=:hash AND used_at IS NULL AND expires_at>=:now FOR UPDATE');
        $query->execute(['hash' => hash('sha256', $token), 'now' => gmdate('Y-m-d H:i:s')]);
        $reset = $query->fetch();
        if (!$reset) {
            $pdo->rollBack();
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
       
        $pdo->prepare('UPDATE users SET password_hash=:hash,password_required=0,security_version=security_version+1,updated_at=:updated WHERE id=:id')->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'updated' => $now, 'id' => (int) $reset['user_id']]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=:used WHERE user_id=:user')->execute(['used' => $now, 'user' => (int) $reset['user_id']]);
        $pdo->commit();
        audit_event('password_reset.completed', (int) $reset['user_id']);
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function assert_current_password(PDO $pdo, int $userId, string $password): array
{
    $attemptId = security_begin_attempt($pdo, 'account_step_up', (string) $userId);
    if ($attemptId === null) throw new InvalidArgumentException('Too many password attempts. Wait a few minutes and try again.');
    $query = $pdo->prepare("SELECT id,email,display_name,password_hash,security_version FROM users WHERE id=? AND status='active' LIMIT 1");
    $query->execute([$userId]);
    $user = $query->fetch();
    if (!is_array($user) || !password_verify($password, (string) $user['password_hash'])) {
        security_finish_attempt($pdo, $attemptId, 'failure');
        throw new InvalidArgumentException('Enter your current password to make that account change.');
    }
    security_finish_attempt($pdo, $attemptId, 'success');
    return $user;
}

function require_recent_sensitive_action(array $user): void
{
    if (security_step_up_is_recent($_SESSION)) return;
    $password = (string) ($_POST['current_password'] ?? '');
    try {
        if ($password === '') throw new InvalidArgumentException('Enter your Studio password before changing a payment connection.');
        assert_current_password(db(), (int) ($user['id'] ?? 0), $password);
        $_SESSION['authenticated_at'] = time();
        audit_event('account.step_up_succeeded', (int) ($user['id'] ?? 0), (int) ($user['studio_id'] ?? 0));
    } catch (InvalidArgumentException $exception) {
        audit_event('account.step_up_failed', (int) ($user['id'] ?? 0), (int) ($user['studio_id'] ?? 0));
        flash('error', $exception->getMessage());
        redirect(url('getting-paid'));
    }
}

function request_account_email_change(PDO $pdo, array $sessionUser, string $newEmail, string $currentPassword): bool
{
    $userId = (int) ($sessionUser['id'] ?? 0);
    $studioId = (int) ($sessionUser['studio_id'] ?? 0);
    $newEmail = strtolower(trim($newEmail));
    if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid new sign-in email address.');
    $user = assert_current_password($pdo, $userId, $currentPassword);
    if (hash_equals(strtolower((string) $user['email']), $newEmail)) return false;
    $occupied = $pdo->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1');
    $occupied->execute([$newEmail, $userId]);
    if ($occupied->fetchColumn()) throw new InvalidArgumentException('That email address is already in use.');

    $token = bin2hex(random_bytes(32));
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE account_email_changes SET used_at=? WHERE user_id=? AND used_at IS NULL')->execute([$now, $userId]);
        $pdo->prepare('INSERT INTO account_email_changes (user_id,new_email,token_hash,expires_at,created_at) VALUES (?,?,?,?,?)')->execute([
            $userId, $newEmail, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600), $now,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }

    $link = canonical_studio_url(url('confirm-email-change', ['token' => $token]));
    send_email($studioId, $newEmail, (string) $user['display_name'], 'Confirm your new Museum.Studio email', "Use this link within one hour to confirm your new sign-in email:\n\n{$link}\n\nIf you did not request this, do not use the link.", 'account-email-change:' . $userId);
    send_email($studioId, (string) $user['email'], (string) $user['display_name'], 'A change to your Museum.Studio email was requested', "Someone requested a new sign-in email for your Museum.Studio account. Your current email still works until the new address is confirmed.\n\nIf this was not you, reset your password now.", 'account-email-change-alert:' . $userId);
    audit_event('account.email_change_requested', $userId, $studioId);
    return true;
}

function pending_account_email_change(PDO $pdo, int $userId): ?array
{
    $query = $pdo->prepare('SELECT new_email,expires_at FROM account_email_changes WHERE user_id=? AND used_at IS NULL AND expires_at>=? ORDER BY id DESC LIMIT 1');
    $query->execute([$userId, gmdate('Y-m-d H:i:s')]);
    $row = $query->fetch();
    return is_array($row) ? $row : null;
}

function confirm_account_email_change(string $token): bool
{
    if (!security_email_change_token_is_valid($token)) return false;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT c.id,c.user_id,c.new_email,u.display_name
            FROM account_email_changes c
            JOIN users u ON u.id=c.user_id AND u.status='active'
            WHERE c.token_hash=? AND c.used_at IS NULL AND c.expires_at>=?
            LIMIT 1 FOR UPDATE");
        $query->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
        $change = $query->fetch();
        if (!is_array($change)) {
            $pdo->rollBack();
            return false;
        }
        $occupied = $pdo->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1 FOR UPDATE');
        $occupied->execute([(string) $change['new_email'], (int) $change['user_id']]);
        if ($occupied->fetchColumn()) {
            $pdo->rollBack();
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $updated = $pdo->prepare('UPDATE users SET email=?,email_verified_at=?,security_version=security_version+1,updated_at=? WHERE id=?');
        $updated->execute([(string) $change['new_email'], $now, $now, (int) $change['user_id']]);
        $pdo->prepare('UPDATE account_email_changes SET used_at=? WHERE user_id=? AND used_at IS NULL')->execute([$now, (int) $change['user_id']]);
        $studio = $pdo->prepare("SELECT studio_id FROM studio_memberships WHERE user_id=? AND status='active' ORDER BY created_at LIMIT 1");
        $studio->execute([(int) $change['user_id']]);
        $studioId = $studio->fetchColumn();
        $pdo->commit();
        audit_event('account.email_changed', (int) $change['user_id'], $studioId === false ? null : (int) $studioId);
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function audit_event(string $type, ?int $userId = null, ?int $studioId = null, array $data = []): void
{
    if (!installed()) {
        return;
    }

    try {
        audit_event_required(db(), $type, $userId, $studioId, $data);
    } catch (Throwable) {
        // Auditing must never take down the application.
    }
}

/** Record a security-significant event on the caller's transaction. */
function audit_event_required(PDO $pdo, string $type, ?int $userId = null, ?int $studioId = null, array $data = []): void
{
    insert_activity_event(
        $pdo,
        $type,
        $userId ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null),
        $studioId ?? (function_exists('active_studio_id') ? (active_studio_id() ?: null) : null),
        $data
    );
}
