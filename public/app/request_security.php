<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/studio_hosts.php';

/** Current Cloudflare HTTP proxy ranges: https://www.cloudflare.com/ips/ */
function cloudflare_proxy_cidrs(): array
{
    return [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
}

function request_trusted_proxy_cidrs(): array
{
    if (!function_exists('config')) return cloudflare_proxy_cidrs();
    $configured = config('security.trusted_proxy_cidrs', null);
    return is_array($configured) ? array_values(array_filter($configured, 'is_string')) : cloudflare_proxy_cidrs();
}

function request_address_in_cidr(string $address, string $cidr): bool
{
    [$network, $prefixText] = array_pad(explode('/', trim($cidr), 2), 2, '');
    $addressBytes = @inet_pton($address);
    $networkBytes = @inet_pton($network);
    if ($addressBytes === false || $networkBytes === false || strlen($addressBytes) !== strlen($networkBytes)) return false;
    $prefix = filter_var($prefixText, FILTER_VALIDATE_INT);
    $maximum = strlen($addressBytes) * 8;
    if ($prefix === false || $prefix < 0 || $prefix > $maximum) return false;
    $wholeBytes = intdiv($prefix, 8);
    $remainingBits = $prefix % 8;
    if ($wholeBytes > 0 && substr($addressBytes, 0, $wholeBytes) !== substr($networkBytes, 0, $wholeBytes)) return false;
    if ($remainingBits === 0) return true;
    $mask = (0xff << (8 - $remainingBits)) & 0xff;
    return (ord($addressBytes[$wholeBytes]) & $mask) === (ord($networkBytes[$wholeBytes]) & $mask);
}

function request_from_trusted_proxy(array $server, array $trustedProxyCidrs): bool
{
    $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
    foreach ($trustedProxyCidrs as $cidr) {
        if (is_string($cidr) && request_address_in_cidr($remote, $cidr)) return true;
    }
    return false;
}

function request_is_local_server(array $server): bool
{
    $host = strtolower(trim(explode(':', (string) ($server['HTTP_HOST'] ?? ''))[0], '[]'));
    $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        && in_array($remote, ['127.0.0.1', '::1'], true);
}

function request_is_https_server(array $server, array $trustedProxyCidrs = []): bool
{
    $native = strtolower(trim((string) ($server['HTTPS'] ?? '')));
    if ($native !== '' && $native !== 'off' && $native !== '0') return true;
    if ((int) ($server['SERVER_PORT'] ?? 0) === 443) return true;
    if (!request_from_trusted_proxy($server, $trustedProxyCidrs)) return false;
    $forwarded = strtolower(trim(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($forwarded === 'https') return true;
    $cfVisitor = json_decode((string) ($server['HTTP_CF_VISITOR'] ?? ''), true);
    return is_array($cfVisitor) && strtolower((string) ($cfVisitor['scheme'] ?? '')) === 'https';
}

/**
 * An address on this install's studio, for links that leave the site (emails).
 * Built on the install's own address only. When no address is known at all
 * (a command-line run on a copy with nothing recorded) the plain path is returned.
 */
function canonical_studio_url(string $relative = ''): string
{
    $origin = studio_canonical_origin();
    $relative = trim($relative);
    // An address from url() (./?page=...) is a studio address and lives under the studio folder;
    // an address from the site root already says where it is.
    if ($relative !== '' && ($relative[0] === '?' || str_starts_with($relative, './'))) {
        $relative = (function_exists('studio_base_path') ? studio_base_path() : '/studio') . '/' . ltrim(preg_replace('#^\./#', '', $relative) ?? $relative, '/');
    } elseif ($relative === '' || $relative[0] !== '/') {
        $relative = '/' . $relative;
    }
    return $origin . $relative;
}

/**
 * $ownOrigin is this install's recorded address (null: read it from the configuration).
 *
 * Plain http is never sent to another host. A request is redirected only when the install
 * was recorded on https AND the request is for that very host: it then goes to the https
 * form of the same address. A copy installed on plain http, or an older copy with no
 * recorded address, simply keeps working on http.
 */
function request_security_policy(array $server, array $trustedProxyCidrs, ?string $ownOrigin = null): array
{
    $local = request_is_local_server($server);
    $https = request_is_https_server($server, $trustedProxyCidrs);
    $uri = (string) ($server['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') $uri = '/';
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $script = "script-src 'self' 'nonce-{$nonce}'";
    $style = "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com";
    $directives = [
        "default-src 'self'",
        $script,
        "script-src-elem 'self' 'nonce-{$nonce}'",
        "script-src-attr 'none'",
        $style,
        "font-src 'self' https://fonts.gstatic.com data:",
        "img-src 'self' data: blob: https:",
        "connect-src 'self' https:",
        // Chrome checks form-action on every redirect after a form is sent, so each
        // payment company's sign-in and checkout hop must be listed exactly:
        // Connect on Payments (PayPal, live and test) and the
        // collector's Buy button (PayPal payment links).
        "form-action 'self' https://www.paypal.com",
        "object-src 'none'",
        "base-uri 'self'",
        "frame-ancestors 'self'",
    ];
    $headers = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=()',
        'Content-Security-Policy' => implode('; ', $directives),
        'X-Frame-Options' => 'SAMEORIGIN',
    ];
    if ($https && !$local) $headers['Strict-Transport-Security'] = 'max-age=31536000';
    $redirect = null;
    $own = $ownOrigin ?? studio_stored_origin();
    if (!$local && !$https && $own !== '' && str_starts_with($own, 'https://')) {
        $requestHost = strtolower(trim((string) preg_replace('/:\d{1,5}\z/', '', (string) ($server['HTTP_HOST'] ?? ''))));
        if ($requestHost !== '' && hash_equals((string) parse_url($own, PHP_URL_HOST), $requestHost)) $redirect = $own . $uri;
    }
    return [
        'redirect' => $redirect,
        'start_session' => $redirect === null,
        // The cookie is marked Secure only when this request really is https; a Secure cookie
        // on a plain-http copy would never come back and nobody could sign in.
        'secure_cookie' => $https,
        'nonce' => $nonce,
        'headers' => $headers,
    ];
}

function csp_nonce(): string
{
    return (string) ($GLOBALS['studio_security_nonce'] ?? '');
}

function csp_nonce_attr(): string
{
    $nonce = csp_nonce();
    return $nonce === '' ? '' : ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
}

function security_attempt_window_allows(int $subjectCount, int $requesterCount, int $globalCount, array $limits): bool
{
    // For sign-in, the site-wide breaker only stops visitors who have already
    // failed recently. Otherwise a flood of bad logins would lock every artist out.
    $globalOk = $globalCount < max(1, (int) ($limits['global'] ?? 1))
        || (!empty($limits['global_spares_clean_requesters']) && $requesterCount === 0);
    return $subjectCount < max(1, (int) ($limits['subject'] ?? 1))
        && $requesterCount < max(1, (int) ($limits['requester'] ?? 1))
        && $globalOk;
}

function security_attempt_hash(string $appKey, string $action, string $subject): string
{
    if (strlen($appKey) < 32) throw new RuntimeException('Application security key is unavailable.');
    $normalized = strtolower(trim($subject));
    return hash_hmac('sha256', $action . "\0" . $normalized, $appKey);
}

function security_requester_address(array $server, array $trustedProxyCidrs): string
{
    $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
    if (!filter_var($remote, FILTER_VALIDATE_IP)) $remote = 'unknown';
    if (!request_from_trusted_proxy($server, $trustedProxyCidrs)) return $remote;
    $candidate = trim(explode(',', (string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''))[0]);
    return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : $remote;
}

function security_authenticated_session(array $identity, ?int $authenticatedAt = null): array
{
    $userId = (int) ($identity['id'] ?? 0);
    $version = (int) ($identity['security_version'] ?? 0);
    if ($userId < 1 || $version < 1) throw new InvalidArgumentException('Authenticated identity is incomplete.');
    return [
        'user_id' => $userId,
        'security_version' => $version,
        'authenticated_at' => $authenticatedAt ?? time(),
    ];
}

function security_attempt_limits(string $action): array
{
    $defaults = match ($action) {
        'password_reset' => ['subject' => 3, 'requester' => 10, 'global' => 100, 'window' => 3600, 'count_success' => true],
        'login' => ['subject' => 5, 'requester' => 25, 'global' => 500, 'window' => 600, 'count_success' => false, 'global_spares_clean_requesters' => true],
        default => ['subject' => 5, 'requester' => 25, 'global' => 500, 'window' => 600, 'count_success' => false],
    };
    if (!function_exists('config')) return $defaults;
    $configured = config('security.attempt_limits.' . $action, []);
    if (!is_array($configured)) return $defaults;
    foreach (['subject', 'requester', 'global', 'window'] as $key) {
        if (isset($configured[$key]) && (int) $configured[$key] > 0) $defaults[$key] = (int) $configured[$key];
    }
    return $defaults;
}

function security_application_key(): string
{
    $key = function_exists('config') ? (string) config('app_key', '') : '';
    if (strlen($key) < 32) throw new RuntimeException('Application security key is unavailable.');
    return $key;
}

function prune_security_attempts(PDO $pdo, int $limit = 500, ?DateTimeImmutable $before = null): int
{
    $limit = max(1, min(5000, $limit));
    $before ??= new DateTimeImmutable('-2 days', new DateTimeZone('UTC'));
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $statement = $pdo->prepare("DELETE FROM security_attempts WHERE created_at<? ORDER BY id LIMIT {$limit}");
        $statement->execute([$before->format('Y-m-d H:i:s')]);
        return $statement->rowCount();
    }
    $statement = $pdo->prepare("DELETE FROM security_attempts WHERE id IN (SELECT id FROM security_attempts WHERE created_at<? ORDER BY id LIMIT {$limit})");
    $statement->execute([$before->format('Y-m-d H:i:s')]);
    return $statement->rowCount();
}

/** Reserve an abuse-budget slot atomically. A null result means the request is blocked. */
function security_begin_attempt(PDO $pdo, string $action, string $subject, ?array $limits = null): ?int
{
    if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $action)) throw new InvalidArgumentException('Invalid security action.');
    $limits ??= security_attempt_limits($action);
    $key = security_application_key();
    $subjectHash = security_attempt_hash($key, $action, $subject);
    $requester = security_requester_address($_SERVER, request_trusted_proxy_cidrs());
    $requesterHash = security_attempt_hash($key, $action . '_requester', $requester);
    $since = gmdate('Y-m-d H:i:s', time() - max(1, (int) ($limits['window'] ?? 600)));
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $lockName = 'studio-sec-' . substr(hash('sha256', $action), 0, 40);
    $ownsTransaction = false;
    if ($mysql) {
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) return null;
    } elseif (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $ownsTransaction = true;
    }
    try {
        $outcomeWhere = !empty($limits['count_success']) ? '' : " AND outcome IN ('pending','failure')";
        $count = static function (string $where, array $values) use ($pdo, $action, $since, $outcomeWhere): int {
            $query = $pdo->prepare("SELECT COUNT(*) FROM security_attempts WHERE action_key=? AND created_at>=?{$outcomeWhere} AND {$where}");
            $query->execute(array_merge([$action, $since], $values));
            return (int) $query->fetchColumn();
        };
        $subjectCount = $count('subject_hash=?', [$subjectHash]);
        $requesterCount = $count('requester_hash=?', [$requesterHash]);
        $globalCount = $count('1=1', []);
        if (!security_attempt_window_allows($subjectCount, $requesterCount, $globalCount, $limits)) {
            if ($ownsTransaction) $pdo->commit();
            return null;
        }
        $insert = $pdo->prepare("INSERT INTO security_attempts (action_key,subject_hash,requester_hash,outcome,created_at) VALUES (?,?,?,'pending',?)");
        $insert->execute([$action, $subjectHash, $requesterHash, gmdate('Y-m-d H:i:s')]);
        $attemptId = (int) $pdo->lastInsertId();
        // Keep the abuse-control ledger bounded without turning successful
        // authentication into an unbounded cleanup request.
        if (random_int(1, 100) === 1) prune_security_attempts($pdo, 100);
        if ($ownsTransaction) $pdo->commit();
        return $attemptId;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    } finally {
        if ($mysql) {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
}

function security_finish_attempt(PDO $pdo, int $attemptId, string $outcome): void
{
    if (!in_array($outcome, ['success', 'failure'], true)) throw new InvalidArgumentException('Invalid security outcome.');
    $query = $pdo->prepare("UPDATE security_attempts SET outcome=? WHERE id=? AND outcome='pending'");
    $query->execute([$outcome, $attemptId]);
}

/** Twelve characters and one symbol. Case and digits are the artist's choice. */
function security_password_policy_is_valid(string $password): bool
{
    $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    if ($length < 12 || strlen($password) > 72 || str_contains($password, "\0")) return false;

    // A symbol is mandatory. Letters may be lowercase, uppercase or both, and
    // digits are welcome but never required. A space does not count as a symbol.
    if (preg_match('/[^\p{L}\p{N}\s]/u', $password) !== 1) return false;

    $candidate = trim(function_exists('mb_strtolower') ? mb_strtolower($password, 'UTF-8') : strtolower($password));
    $blocked = [
        'passwordpassword',
        'password123456',
        '123456789012345',
        'qwertyqwertyqwe',
        'letmeinletmeinlet',
        'museumstudio',
        'studiooperations',
        'aaaaaaaaaaaaaaa',
        '111111111111111',
    ];

    return !in_array($candidate, $blocked, true);
}

function security_session_is_current(array $session, array $identity): bool
{
    $issued = filter_var($session['security_version'] ?? null, FILTER_VALIDATE_INT);
    $current = filter_var($identity['security_version'] ?? null, FILTER_VALIDATE_INT);
    return $issued !== false && $issued !== null && $issued > 0 && $issued === $current;
}

function security_step_up_is_recent(array $session, ?int $now = null): bool
{
    $now ??= time();
    $authenticatedAt = filter_var($session['authenticated_at'] ?? null, FILTER_VALIDATE_INT);
    return $authenticatedAt !== false && $authenticatedAt !== null
        && $authenticatedAt <= $now
        && $authenticatedAt >= $now - 300;
}

function security_email_change_token_is_valid(string $token): bool
{
    return preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
}
