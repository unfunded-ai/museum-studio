<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

// Deployment refresh marker. No runtime behavior changes.
const APP_NAME = 'Museum.Studio';
const APP_VERSION = '0.18.1-dev';

function app_path(string $path = ''): string
{
    $base = __DIR__;
    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
}

function public_path(string $path = ''): string
{
    $base = dirname(__DIR__);
    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
}

$configFile = app_path('config.local.php');
$GLOBALS['studio_ops_config'] = is_file($configFile) ? require $configFile : [];
// Collector replies (16 Oct 2026): the reply address and its webhook secret may be
// kept in an optional config.inbound.php beside config.local.php, so config.local.php
// is never rewritten. Nothing in this copy writes that file. Only mail settings are taken from it.
// receiving_api_key: Studio's own Resend key may only send, so reading a reply's
// text and photos uses a separate key kept here (added 16 Oct 2026).
$inboundFile = app_path('config.inbound.php');
if (is_file($inboundFile)) {
    $inbound = require $inboundFile;
    if (is_array($inbound) && is_array($inbound['mail'] ?? null)) {
        $GLOBALS['studio_ops_config']['mail'] = array_replace((array) ($GLOBALS['studio_ops_config']['mail'] ?? []), array_intersect_key($inbound['mail'], ['inbound_domain' => true, 'webhook_secret' => true, 'receiving_api_key' => true]));
    }
}

function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['studio_ops_config'] ?? [];
    foreach (explode('.', $key) as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }
        $value = $value[$segment];
    }
    return $value;
}

require_once app_path('private_data.php');
require_once app_path('request_security.php');

/** Absolute URL for a path or an already absolute URL. Sharing and Open Graph
 *  both need real addresses; a relative one previews as nothing. */
function absolute_url(string $path): string
{
    $path = trim($path);
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    // The install's own recorded address, never a name taken from the request once one is recorded.
    $origin = studio_canonical_origin();
    if ($origin === '') return $path;
    // An address from the site root (the website, or the front door's links into /studio/).
    if ($path[0] === '/' && !str_starts_with($path, '//')) return $origin . $path;
    $base = $origin . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
    return $base . ltrim(preg_replace('#^\./#', '', $path) ?? $path, '/');
}

function is_https(): bool
{
    return request_is_https_server($_SERVER, request_trusted_proxy_cidrs());
}

$isCli = PHP_SAPI === 'cli';
$embedPage = (string) ($_GET['page'] ?? '');
// Published website photos join them (press day, 23 Oct 2026): no session cookie, so Cloudflare may keep them.
$isStatelessPublicMediaGet = (in_array($embedPage,['media','media-profile'],true) || ($embedPage === 'microsite-image' && !isset($_GET['draft']) && !isset($_GET['site_preview'])))
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && empty($_COOKIE['studio_ops_session']);

$securityPolicy = request_security_policy(
    $_SERVER,
    request_trusted_proxy_cidrs()
);
$GLOBALS['studio_security_nonce'] = $securityPolicy['nonce'];
if (!$isCli) header_remove('X-Powered-By');
@ini_set('expose_php', '0');
if (!$isCli && is_string($securityPolicy['redirect']) && !defined('STUDIO_DIRECT_HTTP_ENTRY')) {
    header('Location: ' . $securityPolicy['redirect'], true, 308);
    exit;
}
if (!$isCli) {
    foreach ($securityPolicy['headers'] as $headerName => $headerValue) {
        header($headerName . ': ' . $headerValue);
    }
}

if (!$isCli && session_status() !== PHP_SESSION_ACTIVE && !$isStatelessPublicMediaGet && !defined('STUDIO_DIRECT_CONTROL_ENTRY')) {
    session_name('studio_ops_session');
    // Sessions were dropping inside twenty minutes, which loses an artist's
    // place halfway through cataloguing a work. On shared hosting the default
    // session directory is swept by every other site's garbage collection, so
    // keep our own when the folder is writable and fall back silently when it
    // is not. Never fail to start a session over this.
    // Keep authenticated session data outside the document root. A deployment
    // must never make these files addressable as static web content.
    $sessionPath = (string) config('security.session_path', '');
    if ($sessionPath === '') $sessionPath = private_data_path('sessions');
    if (!is_dir($sessionPath)) @mkdir($sessionPath, 0770, true);
    if (is_dir($sessionPath) && is_writable($sessionPath)) {
        @ini_set('session.gc_maxlifetime', '28800');
        @ini_set('session.gc_probability', '1');
        @ini_set('session.gc_divisor', '100');
        session_save_path($sessionPath);
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (bool) $securityPolicy['secure_cookie'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function installed(): bool
{
    return (bool) config('installed', false);
}

/**
 * The server's daily automatic updates (5 am Pacific, chosen 20 Nov 2026) can
 * restart the database for a few seconds. A visitor who arrived in those
 * seconds got the crash page (Nov 20 9:29 am and Dec 9 5:03 am, both
 * PDOException at the connect line). So when the database is only briefly
 * unreachable, wait and try again for up to about 8 seconds before giving up.
 * Wrong passwords, missing databases, "too many connections" and every other
 * error still fail at once, exactly as before. No new try starts once 10
 * seconds have passed, and each try has a 3-second connect timeout, so a real
 * outage holds a PHP worker for at most about 13 seconds before the crash
 * page, alert and self-repair run as before.
 *
 * @param callable():PDO $connect
 * @param null|callable(int):void $sleep microseconds
 * @param null|callable():float $clock seconds
 */
function studio_db_connect_with_retry(callable $connect, ?callable $sleep = null, array $waitsMs = [500, 1000, 1500, 2000, 3000], ?callable $clock = null, float $budgetSeconds = 10.0): PDO
{
    $sleep ??= static function (int $microseconds): void { usleep($microseconds); };
    $clock ??= static fn(): float => microtime(true);
    $started = $clock();
    $attempt = 0;
    while (true) {
        try {
            return $connect();
        } catch (PDOException $error) {
            if ($attempt >= count($waitsMs) || !studio_db_error_is_brief_outage($error)
                || $clock() - $started + $waitsMs[$attempt] / 1000 > $budgetSeconds) {
                throw $error;
            }
            $sleep($waitsMs[$attempt] * 1000);
            $attempt++;
        }
    }
}

/** MySQL/MariaDB codes for "server not there right now", not for a real fault. */
function studio_db_error_is_brief_outage(PDOException $error): bool
{
    // 2002 cannot connect (socket or TCP), 2003 server not answering on TCP,
    // 2006 server went away, 2013 lost connection while connecting,
    // 1053 server shutting down. 1040 (too many connections) is deliberately
    // not retried: more tries would only add load to a busy database.
    $brief = [1053, 2002, 2003, 2006, 2013];
    $code = $error->errorInfo[1] ?? null;
    if (!is_int($code)) {
        $code = is_numeric($error->getCode()) ? (int) $error->getCode() : null;
    }
    if (!in_array($code, $brief, true) && preg_match('/\[(\d{4})\]/', $error->getMessage(), $match)) {
        $code = (int) $match[1];
    }
    return in_array($code, $brief, true);
}

function db(?array $override = null): PDO
{
    static $connection = null;
    if ($override === null && $connection instanceof PDO) {
        return $connection;
    }

    $settings = $override ?? (array) config('database', []);
    foreach (['host', 'name', 'user', 'password'] as $required) {
        if (!array_key_exists($required, $settings)) {
            throw new RuntimeException('Database configuration is incomplete.');
        }
    }

    $host = (string) $settings['host'];
    $port = (int) ($settings['port'] ?? 3306);
    $name = (string) $settings['name'];
    $charset = 'utf8mb4';
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";

    $pdo = studio_db_connect_with_retry(static fn(): PDO => new PDO($dsn, (string) $settings['user'], (string) $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        // Connect timeout per try, so an unreachable host cannot stretch the retry.
        PDO::ATTR_TIMEOUT => 3,
    ]));

    if ($override === null) {
        $connection = $pdo;
    }
    return $pdo;
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field_help(string $text, string $label = 'What this means'): string
{
    return '<span class="help-dot" title="' . h($text) . '" data-help-label="' . h($label) . '">?</span>';
}

/**
 * The dark panel beside every account form (sign in, codes, resets, owner access):
 * the white mark, "Museum.Studio" in two tones and one line of copy.
 * One place, so no account page can drift from the approved look.
 */
function login_brand_head(): string
{
    return '<div class="login-brand-head">'
        . '<svg class="login-mark" viewBox="0 0 1000 1000" width="56" height="56" aria-hidden="true" focusable="false">'
        . '<path d="M0 85H754.3V1000H577.5V449A200.35 217.7 0 0 0 176.8 449V1000H0Z"/>'
        . '<path d="M837.2 81.6L1000 0V1000H837.2Z"/></svg>'
        . '<p class="login-wordmark">Museum.<span>Studio</span></p></div>';
}

function login_brand(string $copy): string
{
    return '<section class="login-brand">' . login_brand_head()
        . '<div class="login-brand-copy"><p>' . h($copy) . '</p></div></section>';
}

/**
 * A file under assets/ with its change time, as an address from the site root, so the
 * same stylesheet link works on the website (/work/my-painting) and in the studio (/studio/).
 */
function site_asset_url(string $path): string
{
    $normalized = ltrim($path, '/');
    $modified = @filemtime(public_path($normalized));
    if ($normalized === 'assets/app.js') {
        foreach (['assets/app-core.js', 'assets/mobile.css', 'assets/search.css', 'assets/search.js', 'assets/csp-actions.js'] as $dependency) {
            $dependencyModified = @filemtime(public_path($dependency));
            if ($dependencyModified !== false && ($modified === false || $dependencyModified > $modified)) {
                $modified = $dependencyModified;
            }
        }
    }
    return site_base_path() . '/' . $normalized . '?v=' . rawurlencode($modified === false ? APP_VERSION : (string) $modified);
}

function url(string $page = 'dashboard', array $params = []): string
{
    // The artist's website lives at the root of the address, not inside the studio.
    if ($page === 'microsite-public' && isset($params['site'])) {
        return website_url((string) ($params['site_page'] ?? 'home'), array_diff_key($params, ['page' => 1, 'site' => 1, 'site_page' => 1]));
    }
    if ($page === 'public-artwork' && isset($params['site']) && (isset($params['slug']) || isset($params['id']))) {
        return website_url('artwork', array_diff_key($params, ['page' => 1, 'site' => 1, 'studio' => 1, 'slug' => 1, 'id' => 1]), (string) ($params['slug'] ?? ''), (int) ($params['id'] ?? 0));
    }
    if ($page !== 'dashboard') {
        $params = ['page' => $page] + $params;
    }
    $query = http_build_query($params);
    // The website runs from the root; its links into the studio must reach /studio/.
    if (defined('STUDIO_FRONT_DOOR')) {
        return studio_base_path() . '/' . ($query === '' ? '' : '?' . $query);
    }
    return $query === '' ? './' : './?' . $query;
}

function redirect(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    $field='<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
    if(isset($GLOBALS['studio_artwork_form_version']))$field.='<input type="hidden" name="artwork_version" value="'.(int)$GLOBALS['studio_artwork_form_version'].'">';
    return $field;
}

function verify_csrf(): void
{
    if (!csrf_submitted_valid()) {
        http_response_code(419);
        exit('This form expired. Go back, reload the page, and try again.');
    }
}

function csrf_submitted_valid(): bool
{
    $submitted = $_POST['csrf_token'] ?? null;
    return is_string($submitted) && $submitted !== '' && hash_equals(csrf_token(), $submitted);
}

/**
 * True when the browser says this POST came from a page on this same Studio
 * address. Browsers set Origin on every form POST and pages cannot forge it,
 * so the sign-in forms can accept a genuine same-site submission even when the
 * session behind the page was lost, instead of looping on "page expired".
 */
function request_is_same_origin_post(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return false;
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') return false;
    $origin = strtolower((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        return hash_equals((is_https() ? 'https://' : 'http://') . $host, $origin);
    }
    return strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'same-origin';
}

/** Sign-in forms: a valid token, or a genuine same-site browser submission. */
function sign_in_post_trusted(string $form): bool
{
    if (csrf_submitted_valid()) return true;
    if (!request_is_same_origin_post()) return false;
    error_log('Studio sign-in: ' . $form . ' token mismatch accepted from same origin (session cookie '
        . (isset($_COOKIE['studio_ops_session']) ? 'present' : 'absent') . ').');
    return true;
}
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($messages) ? $messages : [];
}

function client_ip(): string
{
    $candidate = trim(explode(',', (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown'))[0]);
    return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : 'unknown';
}

require_once app_path('public_page_cache.php');
if (!defined('STUDIO_DIRECT_CONTROL_ENTRY')) public_page_cache_boot();

require_once app_path('ui_text.php');
require_once app_path('status_notice.php');
require_once app_path('schema.php');
require_once app_path('platform.php');
require_once app_path('auth.php');
require_once app_path('media.php');
require_once app_path('optimistic_lock.php');
require_once app_path('payment_http.php');
require_once app_path('account_customer_details.php');
require_once app_path('artworks.php');
require_once app_path('recently_deleted.php');
require_once app_path('migrations.php');
require_once app_path('record.php');
require_once app_path('record_tabs_runtime.php');
require_once app_path('destructive_alert_dialog_runtime.php');
require_once app_path('ai.php');
require_once app_path('settings.php');
require_once app_path('studio_time.php');
require_once app_path('studio_today.php');
require_once app_path('studio_tax_profile.php');
require_once app_path('checkout_pause.php');
require_once app_path('studio_tax_settings.php');
require_once app_path('payment_connections.php');
require_once app_path('tax/studio_tax_service.php');
require_once app_path('settings_approved.php');
require_once app_path('modules.php');
require_once app_path('commission_jobs.php');
require_once app_path('commission_page.php');
require_once app_path('message_threads.php');
require_once app_path('studio_rentals.php');
require_once app_path('public_gallery.php');
require_once app_path('wall_views.php');
require_once app_path('documents.php');
require_once app_path('mail.php');
require_once app_path('studio_dashboard_runtime.php');
require_once app_path('microsite_data.php');
require_once app_path('microsite_domains.php');
require_once app_path('microsite_design.php');
require_once app_path('microsite_public.php');
require_once app_path('microsite_admin.php');
require_once app_path('microsite_host.php');
require_once app_path('sample_content.php');
require_once app_path('showcase_demo_publication.php');
require_once app_path('signup.php');
require_once app_path('account_lifecycle.php');

if (installed() && !defined('STUDIO_DIRECT_CONTROL_ENTRY')) {
    migrate(db());
    microsite_ensure_schema(db());
    microsite_domains_ensure_schema(db());
    publish_approved_showcase_demo_artworks(db());
    account_lifecycle_ensure(db());
}
