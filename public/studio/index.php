<?php

declare(strict_types=1);

// /studio without the closing slash: add it, so every address on the page resolves inside the studio.
if (PHP_SAPI !== 'cli' && preg_match('~/studio$~', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)) === 1) {
    header('Location: ' . (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) . '/' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
    exit;
}

require dirname(__DIR__) . '/app/crash_error.php';
studio_crash_install();
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/entry_shared.php';
require_once dirname(__DIR__) . '/app/studio_hosts.php';

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'dashboard';
// The mobile tab bar highlights by route, because Add a work shares its
// sidebar key with Your works and would otherwise never light up.
$GLOBALS['studio_route_page'] = $page;

if (!installed()) {
    $page = 'setup';
}

if ($page === 'setup') {
    // Setup exists only for a fresh install. Once installed it is closed for everyone.
    if (installed()) {
        redirect(url('login'));
    }
    handle_setup();
    render_setup();
    exit;
}

if ($page === 'microsite-api') {
    microsite_handle_api();
}
if ($page === 'microsite-image-upload') microsite_handle_image_upload();
if ($page === 'microsite-image') { microsite_route_image(); exit; }
if ($page === 'microsite-logo') {
    microsite_route_logo();
    exit;
}
// The artist's website is the plain address of the install, not part of the studio.
if ($page === 'microsite-public' || ($page === 'public-artwork' && isset($_GET['site']))) {
    $websiteQuery = array_diff_key($_GET, ['page' => 1, 'site' => 1, 'site_page' => 1, 'studio' => 1, 'slug' => 1, 'id' => 1]);
    redirect($page === 'microsite-public'
        ? website_url(is_string($_GET['site_page'] ?? null) ? $_GET['site_page'] : 'home', $websiteQuery)
        : website_url('artwork', $websiteQuery, is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '', (int) ($_GET['id'] ?? 0)));
}

// There is no sign-up on a self-hosted copy: the old addresses open the sign-in page.
if (in_array($page, ['signup', 'verify-email'], true) || preg_match('~/signup/?$~', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)) === 1) { redirect(studio_base_path() . '/?page=login'); }

if ($page === 'media') media_handle_artwork_route();
if ($page === 'media-profile') media_handle_profile_route();
if ($page === 'media-wall-view') media_handle_wall_view_route();
// Photos in replies: the signed-in studio owner only (owner decision, 16 October 2026).
if ($page === 'reply-photo') reply_photo_handle_route();
// Commission journal photos: only through the buyer's own link (issue #693).
if ($page === 'commission-journal-photo') commission_journal_photo_route();

if ($page === 'forgot-password') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $result = request_password_reset((string) ($_POST['email'] ?? ''));
        if ($result === 'failed') {
            flash('error', 'Your web host did not send the email. Ask your web host to turn on email sending for your site, or ask your own AI how to reset a Museum.Studio password on your host.');
            redirect(url('forgot-password'));
        }
        flash('success', 'If that address belongs to an account, a reset link has been sent. If it has not arrived in a few minutes, check your spam folder.');
        redirect(url('login'));
    }
    render_forgot_password();
    exit;
}

if ($page === 'reset-password') {
    $token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $password = (string) ($_POST['password'] ?? '');
        if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
            flash('error', 'The passwords do not match.');
        } elseif (!security_password_policy_is_valid($password)) {
            flash('error', 'Choose a password of at least 12 characters, including one symbol such as $ # ? !');
        } elseif (reset_password_with_token($token, $password)) {
            flash('success', 'Your password was changed. You can sign in now.');
            redirect(url('login'));
        } else {
            flash('error', 'That reset link is invalid or has expired. Ask for a new one.');
        }
    }
    render_reset_password($token);
    exit;
}

if ($page === 'confirm-email-change') {
    $token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        if (confirm_account_email_change($token)) {
            unset($_SESSION['user_id'], $_SESSION['security_version'], $_SESSION['authenticated_at']);
            clear_active_studio();
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            flash('success', 'Your sign-in email was changed. Sign in again with the new address.');
        } else {
            flash('error', 'That email confirmation link is invalid or has expired.');
        }
        redirect(url('login'));
    }
    render_confirm_email_change($token);
    exit;
}

if ($page === 'login') {
    if (current_user() !== null) {
        redirect(url());
    }
    if ((int) ($_SESSION['user_id'] ?? 0) > 0) {
        redirect(url('choose-studio'));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!sign_in_post_trusted('login')) {
            flash('error', 'Your sign-in page expired. Enter your details again to sign in.');
            redirect(url('login'));
        }
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($email !== '' && $password !== '' && attempt_login($email, $password)) {
            redirect(url());
        }
        flash('error', 'The email address or password was not recognized.');
        redirect(url('login'));
    }
    render_login();
    exit;
}

if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect(url());
    }
    verify_csrf();
    logout_user();
    redirect(url('login'));
}

if ($page === 'choose-studio') {
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId < 1) {
        redirect(url('login'));
    }
    $memberships = studio_memberships_for_user($userId);
    if ($memberships === []) {
        logout_user();
        flash('error', 'Your account does not have access to an active workspace.');
        redirect(url('login'));
    }
    $openMemberships = array_values(array_filter($memberships, static fn(array $m): bool => !function_exists('protected_account_info') || protected_account_info((int) $m['studio_id']) === null));
    if ($openMemberships === []) {
        logout_user();
        flash('notice', 'This Studio is not available here.');
        redirect(url('login'));
    }
    if (count($openMemberships) === 1) {
        select_active_studio($userId, (int) $openMemberships[0]['studio_id']);
        redirect(url());
    }
    render_choose_studio($openMemberships);
    exit;
}

if ($page === 'switch-studio') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect(url('choose-studio'));
    }
    verify_csrf();
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $studioId = (int) ($_POST['studio_id'] ?? 0);
    if ($userId < 1 || !select_active_studio($userId, $studioId)) {
        flash('error', 'That workspace is not available to your account.');
        redirect(url('choose-studio'));
    }
    audit_event('tenant.selected', $userId, $studioId);
    redirect(url());
}

if ($page === 'payment-checkout-start') {
    handle_payment_checkout_start();
}

if ($page === 'payment-checkout-return') {
    handle_payment_checkout_return();
}

if (str_starts_with($page, 'payment-webhook-')) {
    handle_payment_checkout_webhook(substr($page, strlen('payment-webhook-')));
}

if ($page === 'message-webhook') {
    // Delivery reports (delivered, bounced, spam) from the mail provider.
    require_once dirname(__DIR__) . '/app/email_delivery_webhook.php';
    handle_email_delivery_webhook();
}

if ($page === 'public-gallery') {
    render_public_gallery();
    exit;
}

if ($page === 'public-artwork') {
    render_public_artwork();
    exit;
}

if ($page === 'public-wall-view') {
    // Deferred by the product owner. Preserve saved data, but expose no
    // creation/upload UI or POST handler through old public links.
    http_response_code(410);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Room previews are not available. Please contact the artist through the artwork inquiry form.';
    exit;
}

if ($page === 'public-lookbook') {
    render_public_lookbook();
    exit;
}

if ($page === 'public-price') {
    render_public_price();
    exit;
}

// A collector's own page for their commission: their commission journal, read-only (issue #693).
if ($page === 'collector-commission') {
    render_collector_commission();
    exit;
}

// The Help site is guides only and knows nothing about the artist: Support and the old sign-in hand-off addresses go to its home page.
if ($page === 'support' || str_starts_with($page, 'support-')) { redirect(studio_support_origin() . '/'); }
$user = require_auth();
signup_enforce_access($user, $page);
if($page==='record-export'){require_once dirname(__DIR__) . '/app/record_exports.php';studio_export_download($user);}
if ($page === 'payment-connect-paypal') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { verify_csrf(); require_recent_sensitive_action($user); }
    handle_payment_connect_route($user);
}
if ($page === 'payment-disconnect') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { verify_csrf(); require_recent_sensitive_action($user); }
    handle_payment_disconnect_route($user);
}
if ($page === 'payment-refresh-connection') {
    handle_payment_refresh_connection_route($user);
}
enforce_page_capability($user, $page, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($page === 'microsite-status') {
    microsite_handle_status($user);
}
normalise_artwork_punctuation($user);

if ($page === 'dashboard') {
    render_dashboard($user);
    exit;
}

if ($page === 'artworks') {
    handle_artworks_page($user);
    render_artworks($user);
    exit;
}

if ($page === 'fair-kit') {
    require_once dirname(__DIR__) . '/app/fair_kit.php';
    fair_kit_download($user);
}

if ($page === 'recently-deleted') {
    handle_recently_deleted($user);
    render_recently_deleted($user);
    exit;
}

if ($page === 'artwork') {
    if (record_upload_exceeded_server_limit()) {
        flash('error', record_upload_limit_message());
        redirect(url('artwork', ['id' => (int) ($_GET['id'] ?? 0), 'tab' => 'images']));
    }
    handle_artwork_record($user, (int) ($_GET['id'] ?? 0));
    render_artwork_record($user, (int) ($_GET['id'] ?? 0));
    exit;
}

if ($page === 'artwork-edit') {
    handle_artwork_edit($user, (int) ($_GET['id'] ?? 0));
    exit;
}

if ($page === 'artwork-new') {
    // Pictures too large for the server arrive as an empty form with no
    // security token. Say so on the form instead of "This form expired".
    if (record_upload_exceeded_server_limit()) {
        flash('error', artwork_new_upload_too_large_message());
        $_SESSION['artwork_new_upload_too_large'] = true;
        redirect(url('artwork-new'));
    }
    handle_artwork_new($user);
    render_artwork_new($user);
    exit;
}

if ($page === 'migrations') {
    if (isset($_GET['download'])) {
        render_migration_download($user);
    }
    handle_migrations_page($user);
    render_migrations_page($user);
    exit;
}

if ($page === 'settings') {
    handle_approved_settings($user);
    redirect(drawer_url(drawer_return_page(), ['settings' => 1, 'section' => (string) ($_GET['section'] ?? 'profile')]));
}

if ($page === 'microsite') {
    microsite_render_admin($user);
    exit;
}

if ($page === 'document') {
    render_document_page($user);
    exit;
}

if ($page === 'commission') {
    handle_commission_page($user);
    render_commission_page($user, (int) ($_GET['id'] ?? 0));
    exit;
}

if ($page === 'rental') {
    handle_studio_rental_page($user);
    render_studio_rental_page($user, (int) ($_GET['id'] ?? 0));
    exit;
}

if ($page === 'rental-paper') {
    render_studio_rental_paper($user);
    exit;
}

if (in_array($page, ['website', 'shipping'], true)) {
    redirect(url('settings', ['section' => $page]));
}

if ($page === 'gallery') {
    $page = 'storefront';
}

if ($page === 'statistics') {
    redirect(drawer_url('sales', ['stats' => 1]));
}

if (in_array($page, ['contacts', 'private-prices', 'sales', 'getting-paid', 'lookbooks', 'storefront', 'account'], true)) {
    handle_module_page($user, $page);
    render_module_page($user, $page);
    exit;
}

http_response_code(404);
render_not_found($user);
exit;

function handle_setup(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || installed()) {
        return;
    }

    verify_csrf();
    // Building the database can take longer than a host's default 30 seconds.
    @set_time_limit(300);
    ignore_user_abort(true);

    $input = [
        'db_host' => trim((string) ($_POST['db_host'] ?? '')) ?: 'localhost',
        'db_port' => (int) ($_POST['db_port'] ?? 0) > 0 ? (int) $_POST['db_port'] : 3306,
        'db_name' => trim((string) ($_POST['db_name'] ?? '')),
        'db_user' => trim((string) ($_POST['db_user'] ?? '')),
        'db_password' => (string) ($_POST['db_password'] ?? ''),
        'studio_name' => trim((string) ($_POST['studio_name'] ?? '')),
        'display_name' => trim((string) ($_POST['display_name'] ?? '')),
        'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
        'password' => (string) ($_POST['password'] ?? ''),
        'password_confirmation' => (string) ($_POST['password_confirmation'] ?? ''),
    ];

    $_SESSION['setup_old'] = array_diff_key($input, ['db_password' => true, 'password' => true, 'password_confirmation' => true]);

    // Nobody but the person who can open the uploaded folder may set this copy up.
    // Checked before anything is connected to or written.
    if (!setup_code_matches((string) ($_POST['setup_code'] ?? ''))) {
        usleep(700000);
        flash('error', 'That setup code does not match. Open setup-code.php in your Museum.Studio folder and copy the code from it.');
        redirect(url('setup'));
    }
    // The code was right: keep it on the form if another field needs fixing.
    $_SESSION['setup_old']['setup_code'] = trim((string) $_POST['setup_code']);

    $errors = [];
    if ($input['db_name'] === '' || $input['db_user'] === '' || $input['db_password'] === '') {
        $errors[] = 'Enter the database name, user and password from your web host.';
    }
    if ($input['studio_name'] === '' || $input['display_name'] === '') {
        $errors[] = 'Enter the studio name and your name.';
    }
    if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if (strlen($input['password']) < 12) {
        $errors[] = 'Use at least 12 characters for the account password.';
    }
    if (!hash_equals($input['password'], $input['password_confirmation'])) {
        $errors[] = 'The account passwords do not match.';
    }

    if ($errors !== []) {
        foreach ($errors as $error) {
            flash('error', $error);
        }
        redirect(url('setup'));
    }

    $database = [
        'host' => $input['db_host'],
        'port' => $input['db_port'] > 0 ? $input['db_port'] : 3306,
        'name' => $input['db_name'],
        'user' => $input['db_user'],
        'password' => $input['db_password'],
    ];

    // The address this copy is being installed on, recorded once so every email link and
    // security decision uses it afterwards. Strictly checked; '' (nothing recorded) if it is not a clean address.
    $ownAddress = studio_request_origin();

    try {
        $pdo = setup_connect_database($database);
        migrate($pdo);

        $existingUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($existingUsers > 0) {
            throw new RuntimeException('This database already contains a Museum.Studio account. Installation stopped without changing it.');
        }

        write_local_config($database, false, $ownAddress);
        create_initial_account($pdo, [
            'studio_name' => $input['studio_name'],
            'display_name' => $input['display_name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
        // The artist's own time zone, as the browser reports it. Anything else keeps UTC until Settings.
        $zone = (string) ($_POST['time_zone'] ?? '');
        if ($zone !== '' && in_array($zone, timezone_identifiers_list(), true)) {
            try {
                $studioId = (int) $pdo->query('SELECT id FROM studios ORDER BY id LIMIT 1')->fetchColumn();
                if ($studioId > 0) save_studio_setting($pdo, $studioId, 'time_zone', $zone);
            } catch (Throwable) {
            }
        }
        write_local_config($database, true, $ownAddress);
        @unlink(setup_code_file());

        unset($_SESSION['setup_old']);
        flash('success', 'Your studio is ready. Sign in with the email and password you just chose.');
        redirect(url('login'));
    } catch (Throwable $exception) {
        error_log('Museum.Studio setup error: ' . $exception->getMessage());
        flash('error', setup_error_message($exception));
        redirect(url('setup'));
    }
}

/** The one-time setup code lives in public/setup-code.php until setup is finished. */
function setup_code_file(): string
{
    return public_path('setup-code.php');
}

/** The code in the file, as XXXX-XXXX, or null when there is no valid file. */
function setup_code_read(): ?string
{
    $content = is_file(setup_code_file()) ? (string) @file_get_contents(setup_code_file()) : '';
    return preg_match('/Museum\.Studio setup code: ([A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4})/', $content, $match) === 1 ? $match[1] : null;
}

/** The code, made on first use. Null when the folder does not allow the file to be written. */
function setup_code_ensure(): ?string
{
    $existing = setup_code_read();
    if ($existing !== null) {
        return $existing;
    }
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $code = substr($code, 0, 4) . '-' . substr($code, 4);
    $target = setup_code_file();
    $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $content = '<?php http_response_code(404); exit; /* Museum.Studio setup code: ' . $code . " */\n";
    if (@file_put_contents($temporary, $content, LOCK_EX) === false) {
        @unlink($temporary);
        return null;
    }
    @chmod($temporary, 0644);
    if (setup_code_read() === null && !@rename($temporary, $target)) {
        @unlink($temporary);
        return null;
    }
    @unlink($temporary);
    return setup_code_read();
}

function setup_code_matches(string $posted): bool
{
    $code = setup_code_read();
    $normalise = static fn(string $value): string => preg_replace('/[^A-Z0-9]/', '', strtoupper($value)) ?? '';
    if ($code === null) {
        setup_code_ensure();
        return false;
    }
    $given = $normalise($posted);
    return $given !== '' && hash_equals($normalise($code), $given);
}

/**
 * Connect with the details from the setup screen. Most web hosts use "localhost";
 * some only answer on 127.0.0.1, so that is tried too before giving up.
 * $database is updated to the address that worked, so the saved settings match.
 */
function setup_connect_database(array &$database): PDO
{
    try {
        return db($database);
    } catch (PDOException $error) {
        if (strtolower((string) $database['host']) !== 'localhost' || !in_array(setup_database_error_code($error), [2002, 2003, 2005], true)) {
            throw $error;
        }
        $retry = ['host' => '127.0.0.1'] + $database;
        try {
            $pdo = db($retry);
        } catch (PDOException $second) {
            // The retry reached the server: its answer (wrong password, wrong name) is the true one.
            throw in_array(setup_database_error_code($second), [2002, 2003, 2005], true) ? $error : $second;
        }
        $database = $retry;
        return $pdo;
    }
}

/** The MySQL or MariaDB error number inside a connection error, or 0. */
function setup_database_error_code(Throwable $error): int
{
    if ($error instanceof PDOException && isset($error->errorInfo[1]) && is_numeric($error->errorInfo[1])) {
        return (int) $error->errorInfo[1];
    }
    return preg_match('/\[(\d{4})\]/', $error->getMessage(), $match) === 1 ? (int) $match[1] : 0;
}

/** One plain sentence about what went wrong and what to do next. Never the raw server message. */
function setup_error_message(Throwable $error): string
{
    if (!$error instanceof PDOException) {
        return $error instanceof RuntimeException && str_starts_with($error->getMessage(), 'This database already contains')
            ? 'This database already has a studio in it. Nothing was changed. Use an empty database, or sign in with the account you made before.'
            : 'Setup could not finish. Nothing was lost: check the details and select Create my studio again.';
    }
    return match (setup_database_error_code($error)) {
        1045 => 'The database user or password is not right. Copy both again from your web host and try once more.',
        1044 => 'The database name is not right, or that user is not allowed to use it. Copy the database name again from your web host, and check there that the user is added to the database with all permissions.',
        1049 => 'There is no database with that name. Copy the database name again from your web host. It often starts with your account name, like account_studio.',
        2002, 2003, 2005 => 'The database could not be reached. If your web host gave you a database server address, open "My web host gave me a database server address" below and enter it.',
        default => 'Setup could not finish. Nothing was lost: check the database details and select Create my studio again.',
    };
}

function write_local_config(array $database, bool $isInstalled, string $ownAddress = ''): void
{
    $payload = [
        'installed' => $isInstalled,
        'app_key' => bin2hex(random_bytes(32)),
        'database' => $database,
    ];
    if ($ownAddress !== '') $payload['app'] = ['public_origin' => $ownAddress];

    $content = "<?php\n\ndefined('STUDIO_OPS') || exit;\n\nreturn " . var_export($payload, true) . ";\n";
    $target = app_path('config.local.php');
    $temporary = app_path('config.local.php.tmp');

    if (file_put_contents($temporary, $content, LOCK_EX) === false || !rename($temporary, $target)) {
        throw new RuntimeException('The private configuration file could not be written.');
    }
    @chmod($target, 0600);
}

function render_head(string $title, string $bodyClass = ''): void
{
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex,nofollow">
        <title><?= h($title) ?>, <?= APP_NAME ?></title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,300;14..32,400;14..32,500;14..32,600;14..32,700&family=Source+Code+Pro:wght@400;500&family=Newsreader:ital,opsz,wght@1,6..72,400&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="<?= h(asset_url('assets/app.css')) ?>"><link rel="stylesheet" href="<?= h(asset_url('assets/artwork-ai.css')) ?>">
        <?php if (str_contains($bodyClass, 'studio-purpose-enabled')): ?>
        <link rel="stylesheet" href="<?= h(asset_url('assets/studio-page-purpose.css')) ?>">
        <link rel="stylesheet" href="<?= h(asset_url('assets/studio-layout.css')) ?>">
        <?php endif; ?>
        <?php // Invoices, receipts and other paperwork print on the studio's Paper (Settings, Selling).
        $paperUser = str_contains($bodyClass, 'document-page') && function_exists('studio_paper') ? current_user() : null;
        if (is_array($paperUser) && (int) ($paperUser['studio_id'] ?? 0) > 0): ?><style>@page{size:<?= studio_paper((int) $paperUser['studio_id'], (string) ($paperUser['country_code'] ?? '')) === 'A4' ? 'A4' : 'letter' ?>}</style><?php endif; ?>
        <script src="<?= h(asset_url('assets/csp-actions.js')) ?>" defer></script>
    </head>
    <body class="<?= h($bodyClass) ?>">
    <?php
}

function render_setup(): void
{
    $old = (array) ($_SESSION['setup_old'] ?? []);
    $setupCode = setup_code_ensure();
    if ($setupCode === null) {
        flash('error', 'Museum.Studio cannot write to its folder yet. Ask your web host to allow the site to write files in this folder, then reload this page.');
    }
    render_head('Set up', 'auth-page');
    ?>
    <main class="setup-wrap">
        <section class="setup-intro">
            <svg class="setup-mark" viewBox="0 0 1000 1000" width="56" height="56" aria-hidden="true" focusable="false"><path d="M0 85H754.3V1000H577.5V449A200.35 217.7 0 0 0 176.8 449V1000H0Z"/><path d="M837.2 81.6L1000 0V1000H837.2Z"/></svg>
            <p class="product-kicker">MUSEUM.STUDIO</p>
            <h1>Set up your studio.</h1>
            <p>You only do this once. Choose your own sign-in below. Your password stays on your own server.</p>
        </section>

        <section class="setup-card">
            <?php render_flashes(); ?>
            <?php if ($setupCode !== null): ?>
            <form method="post" action="<?= h(url('setup')) ?>" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="time_zone" value="">
                <fieldset>
                    <legend>Your sign-in</legend>
                    <label>Setup code<input name="setup_code" value="<?= h($old['setup_code'] ?? '') ?>" autocapitalize="characters" spellcheck="false" required><span class="field-note">The code is in the file setup-code.php in the folder you just uploaded. Open that file in your web host's file manager.</span></label>
                    <label>Studio name<input name="studio_name" value="<?= h($old['studio_name'] ?? '') ?>" required></label>
                    <label>Your name<input name="display_name" value="<?= h($old['display_name'] ?? '') ?>" required></label>
                    <label>Email<input name="email" type="email" value="<?= h($old['email'] ?? '') ?>" required></label>
                    <label>Password<input name="password" type="password" minlength="12" required><span class="field-note">At least 12 characters.</span></label>
                    <label>Confirm password<input name="password_confirmation" type="password" minlength="12" required></label>
                </fieldset>

                <fieldset>
                    <legend>Your database</legend>
                    <p class="setup-note">Your web host gives you these three when you create a database. Copy them in exactly. <a href="<?= h(studio_support_origin() . '/documentation/set-up-your-studio/') ?>" target="_blank" rel="noopener noreferrer">Step-by-step guide</a></p>
                    <?php $setupAiQuestion = 'I am setting up an app called Museum.Studio on my own web hosting. It needs a MySQL or MariaDB database. I am not technical. First ask me which web host I use. Then walk me through it one small step at a time: 1) create a new, empty database, 2) create a database user with a strong password, 3) give that user all privileges on that database. Then tell me exactly where to find the full database name, the user name and the password, because I have to copy those three into the setup screen. If my web host uses a database server address other than localhost, tell me that too. The setup screen also asks for a setup code, which is in a file called setup-code.php in the folder I uploaded.'; ?>
                    <details class="setup-advanced setup-ai"<?= $old !== [] ? ' open' : '' ?>>
                        <summary>Not sure how? Ask your own AI</summary>
                        <p class="setup-note">Copy this question into the AI you already use, such as Claude or ChatGPT. It will walk you through your web host, step by step. The <a href="<?= h(studio_support_origin() . '/documentation/set-up-your-studio/') ?>" target="_blank" rel="noopener noreferrer">step-by-step guide</a> shows the same steps.</p>
                        <p class="setup-ai-question"><?= h($setupAiQuestion) ?></p>
                        <button class="button button--secondary" type="button" data-copy-text="<?= h($setupAiQuestion) ?>">Copy the question</button>
                    </details>
                    <label>Database name<input name="db_name" value="<?= h($old['db_name'] ?? '') ?>" required></label>
                    <label>Database user<input name="db_user" value="<?= h($old['db_user'] ?? '') ?>" required></label>
                    <label>Database password<input name="db_password" type="password" required></label>
                    <?php $setupHost = (string) ($old['db_host'] ?? 'localhost'); $setupPort = (string) ($old['db_port'] ?? '3306'); ?>
                    <details class="setup-advanced"<?= ($setupHost !== 'localhost' || $setupPort !== '3306') ? ' open' : '' ?>>
                        <summary>My web host gave me a database server address</summary>
                        <p class="setup-note">Most artists can skip this. Fill it in only if your web host shows a server address for the database.</p>
                        <div class="form-grid form-grid--host">
                            <label>Server address<input name="db_host" value="<?= h($setupHost === 'localhost' ? '' : $setupHost) ?>" placeholder="localhost"></label>
                            <label>Port<input name="db_port" type="number" value="<?= h($setupPort) ?>"></label>
                        </div>
                    </details>
                </fieldset>

                <button class="button button--primary button--wide" type="submit">Create my studio</button>
            </form>
            <?php endif; ?>
        </section>
    </main>
    <script src="<?= h(asset_url('assets/app.js')) ?>" defer></script>
    <script<?= csp_nonce_attr() ?>>try{var z=Intl.DateTimeFormat().resolvedOptions().timeZone,f=document.querySelector('input[name="time_zone"]');if(z&&f)f.value=z}catch(e){}</script>
    </body></html>
    <?php
}

function render_login(): void
{
    render_head('Sign in', 'auth-page');
    ?>
    <main class="login-wrap">
        <?=login_brand('Your artwork, contacts, sales and gallery, kept together.')?>

        <section class="login-panel">
            <div class="login-form-wrap">
                <p class="eyebrow">MUSEUM.STUDIO</p>
                <h1>Sign in to your studio</h1>
                <p class="form-intro">Use the email address and password connected to your account.</p>
                <?php render_flashes(); ?>
                <?= studio_status_notice_html() ?>
                <form method="post" action="<?= h(url('login')) ?>">
                    <?= csrf_field() ?>
                    <label>Email address<input name="email" type="email" autocomplete="email" required autofocus></label>
                    <label for="login-password">Password</label>
                    <div class="field-with-eye">
                        <input id="login-password" name="password" type="password" autocomplete="current-password" required>
                        <button type="button" class="field-eye" data-password-toggle="login-password" aria-label="Show password" aria-pressed="false">
                            <svg viewBox="0 0 24 24" aria-hidden="true" data-eye-open><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg viewBox="0 0 24 24" aria-hidden="true" data-eye-shut hidden><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
                        </button>
                    </div>
                    <button class="button button--primary button--wide" type="submit">Sign in</button>
                </form>
                <div class="login-account-links"><a href="<?= h(url('forgot-password')) ?>">Forgot your password?</a><a href="<?= h(studio_support_origin() . '/') ?>" target="_blank" rel="noopener noreferrer">Help</a></div>
                <p class="login-footnote">© 2026 <a href="https://unfunded.ai" target="_blank" rel="noopener">unfunded.ai</a> &middot; <?= h(t('opensource.free', 'Free for artists')) ?> &middot; <a href="https://unfunded.ai/license" target="_blank" rel="noopener"><?= h(t('opensource.license', 'License')) ?></a></p>
            </div>
        </section>
    </main>
    <script src="<?= h(asset_url('assets/app.js')) ?>" defer></script>
    </body></html>
    <?php
}

function render_confirm_email_change(string $token): void
{
    render_head('Confirm your new email', 'auth-page');
    ?>
    <main class="login-wrap">
      <?=login_brand('Your sign-in address changes only after you confirm it here.')?>
      <section class="login-panel"><div class="login-form-wrap"><p class="eyebrow">ACCOUNT PROTECTION</p><h1>Confirm your new email</h1><p class="form-intro">After this change, every existing Studio session will be signed out.</p><?php render_flashes(); ?>
        <?php if(security_email_change_token_is_valid($token)):?><form method="post" action="<?=h(url('confirm-email-change'))?>"><?=csrf_field()?><input type="hidden" name="token" value="<?=h($token)?>"><button class="button button--primary button--wide" type="submit">Yes, change my sign-in email</button></form><?php else:?><div class="notice notice--error">That email confirmation link is incomplete.</div><?php endif?>
        <div class="login-account-links"><a href="<?=h(url('login'))?>">Keep my current email</a></div>
      </div></section>
    </main><script src="<?=h(asset_url('assets/app.js'))?>" defer></script></body></html><?php
}

function render_forgot_password(): void
{
    render_head('Reset your password', 'auth-page');
    ?>
    <main class="login-wrap">
      <?=login_brand('We will send a private, one-hour reset link to your account email.')?>
      <section class="login-panel"><div class="login-form-wrap"><p class="eyebrow">ACCOUNT ACCESS</p><h1>Reset your password</h1><p class="form-intro">Enter the email address you use to sign in.</p><?php render_flashes(); ?>
        <form method="post" action="<?= h(url('forgot-password')) ?>"><?= csrf_field() ?><label>Email address<input name="email" type="email" autocomplete="email" required autofocus></label><button class="button button--primary button--wide" type="submit">Send reset link</button></form>
        <div class="login-account-links"><a href="<?= h(url('login')) ?>">Back to sign in</a></div>
      </div></section>
    </main><script src="<?= h(asset_url('assets/app.js')) ?>" defer></script></body></html><?php
}

function render_reset_password(string $token): void
{
    render_head('Choose a new password', 'auth-page');
    ?>
    <main class="login-wrap">
      <?=login_brand('Choose a new password for your studio account.')?>
      <section class="login-panel"><div class="login-form-wrap"><p class="eyebrow">ACCOUNT ACCESS</p><h1>Choose a new password</h1><?php render_flashes(); ?>
        <form method="post" action="<?= h(url('reset-password')) ?>"><?= csrf_field() ?><input type="hidden" name="token" value="<?= h($token) ?>"><label>New password<input name="password" type="password" minlength="12" autocomplete="new-password" required><span class="field-note">At least 12 characters and one symbol such as $ # ? !</span></label><label>Confirm password<input name="password_confirmation" type="password" minlength="12" autocomplete="off" required></label><button class="button button--primary button--wide" type="submit">Save new password</button></form>
      </div></section>
    </main><script src="<?= h(asset_url('assets/app.js')) ?>" defer></script></body></html><?php
}

function render_choose_studio(array $memberships): void
{
    render_head('Choose workspace', 'auth-page');
    ?>
    <main class="login-wrap">
        <?=login_brand('Choose the workspace you want to open.')?>
        <section class="login-panel">
            <div class="login-form-wrap">
                <p class="eyebrow">YOUR WORKSPACES</p>
                <h1>Where are you working?</h1>
                <p class="form-intro">You can switch again from the workspace menu.</p>
                <?php render_flashes(); ?>
                <div class="workspace-choices">
                    <?php foreach ($memberships as $membership): ?>
                        <form method="post" action="<?= h(url('switch-studio')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="studio_id" value="<?= (int) $membership['studio_id'] ?>">
                            <button class="button button--wide workspace-choice" type="submit">
                                <span><strong><?= h($membership['studio_name']) ?></strong><small><?= h('Artist Studio') ?></small></span>
                                <span aria-hidden="true">›</span>
                            </button>
                        </form>
                    <?php endforeach; ?>
                </div>
                <form method="post" action="<?= h(url('logout')) ?>">
                    <?= csrf_field() ?>
                    <button class="button button--text button--wide" type="submit">Sign out</button>
                </form>
            </div>
        </section>
    </main>
    <script src="<?= h(asset_url('assets/app.js')) ?>" defer></script>
    </body></html>
    <?php
}

function dashboard_area_chart(array $points, string $currency): string
{
    $w=560;$h=160;$n=max(1,count($points)-1);
    $max=max(1,max($points));$min=0;
    $x=static fn(int $i):float=>$i*($w/max(1,$n));
    $y=static fn(int $v):float=>$h-($v/$max)*$h;
    $line='';$area='';
    foreach($points as $i=>$v){$line.=($i?' L':'M').round($x($i),1).','.round($y($v),1);}
    $area=$line.' L'.$w.','.$h.' L0,'.$h.' Z';
    ob_start();?><svg class="dash-area" viewBox="0 0 <?=$w?> <?=$h?>" preserveAspectRatio="none" role="img" aria-label="Value of available work over twelve months">
      <path d="<?=h($area)?>" fill="#eef1ec"></path>
      <path d="<?=h($line)?>" fill="none" stroke="#7a8a76" stroke-width="2" stroke-linejoin="round"></path>
    </svg><?php return (string)ob_get_clean();
}

function dashboard_ladder(array $bands): string
{
    $max=max(1,max(array_column($bands,'count')));
    ob_start();?><div class="dash-ladder"><?php foreach($bands as $b): ?>
      <div class="dash-ladder-row">
        <span class="dash-ladder-label"><?=h($b['label'])?></span>
        <span class="dash-ladder-track"><span style="width:<?=max(2,round($b['count']/$max*100))?>%"></span></span>
        <span class="dash-ladder-count"><?=(int)$b['count']?></span>
      </div>
    <?php endforeach; ?></div><?php return (string)ob_get_clean();
}

function render_dashboard(array $user): void
{
    $studioId=(int)$user['studio_id'];$currency=(string)$user['currency_code'];
    $artworks=list_artworks($studioId);
    $pdo=db();
    $todaySales=studio_today_sale_rows($studioId);
    $inventory=studio_today_inventory($artworks,$todaySales);
    $available=$inventory['available'];
    // One set behind every "for sale" number on this page: the KPI, the summary line and Where your work stands.
    $forSale=$inventory['for_sale'];
    $asking=$inventory['asking'];
    $shipping=$inventory['shipping'];
    $keep=max(0,$asking-$shipping);
    $keepPercent=$asking?max(6,min(94,(int)round($keep/$asking*100))):100;

    $q=$pdo->prepare('SELECT COUNT(*) FROM sales WHERE studio_id=:s');$q->execute(['s'=>$studioId]);$orderCount=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM sales WHERE studio_id=:s AND status='paid' AND refunded_minor=0 AND fulfillment_status NOT IN ('shipped','delivered')");$q->execute(['s'=>$studioId]);$toShip=(int)$q->fetchColumn();
    $taken=0;$localYear=studio_format_date('Y',time(),$studioId);
    foreach($todaySales as $sale)if($sale['status']==='paid' && studio_format_date('Y',(string)($sale['sold_on']?:$sale['created_at']),$studioId)===$localYear)$taken+=(int)$sale['artwork_minor']+(int)$sale['shipping_minor']+(int)$sale['tax_minor']-(int)$sale['refunded_minor'];
    $counts=$inventory['counts'];
    $paused=(bool)studio_setting($studioId,'gallery_paused',false);
    // Today only says "on your site" when visitors can actually see the site.
    $siteLive=!$paused&&studio_website_online($studioId);
    $totalWorks=max(1,count($artworks));
    $statusRows=[
      ['label'=>'For sale','count'=>count($forSale),'colour'=>'#71717a','plain'=>$siteLive?'Anyone can buy these today':t('today.status.for_sale_offline','Ready to sell once your website is online')],
      ['label'=>'Being held','count'=>$counts['reserved'],'colour'=>'#a8a29a','plain'=>'Promised to someone, not yet paid'],
      ['label'=>'Sold','count'=>$counts['sold'],'colour'=>'#7a8a76','plain'=>'Gone. Kept here for your records'],
      ['label'=>'Not finished','count'=>$counts['draft'],'colour'=>'#ded9d2','plain'=>'Only you can see these'],
    ];

    // Twelve month value of what is available, from when each work was added.
    $points=[];
    for($i=11;$i>=0;$i--){
        $edge=(new DateTimeImmutable('first day of this month',studio_timezone($studioId)))->modify("-$i months")->format('Y-m-t');
        $sum=0;
        foreach($artworks as $a){
            if(studio_format_date('Y-m-d',(string)$a['created_at'],$studioId)>$edge)continue;
            if(($a['availability_status']??'')==='sold')continue;
            $sum+=(int)$a['price_minor'];
        }
        $points[]=$sum;
    }

    $bands=[];
    // The same short amounts as the sales chart above: kr 1k to kr 2,5k.
    $chartMoney=static fn(int $minor):string=>studio_chart_money($minor,$currency,studio_number_style($studioId));
    $ranges=[[0,100000,t('today.prices.under','Under {amount}',['amount'=>$chartMoney(100000)])]];
    foreach([[100000,250000],[250000,500000],[500000,1000000]] as [$lo,$hi])$ranges[]=[$lo,$hi,t('today.prices.between','{low} to {high}',['low'=>$chartMoney($lo),'high'=>$chartMoney($hi)])];
    $ranges[]=[1000000,PHP_INT_MAX,t('today.prices.over','Over {amount}',['amount'=>$chartMoney(1000000)])];
    foreach($ranges as [$lo,$hi,$label]){
        $bands[]=['label'=>$label,'count'=>count(array_filter($artworks,static fn(array $a):bool=>(int)$a['price_minor']>=$lo&&(int)$a['price_minor']<$hi))];
    }

    $activity=studio_today_activity($studioId,5);

    $q=$pdo->prepare("SELECT gi.id,gi.name,gi.artwork_id,gi.status,a.title artwork_title FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id AND a.deleted_at IS NULL WHERE gi.studio_id=:s AND gi.status='new' ORDER BY CASE gi.status WHEN 'new' THEN 0 ELSE 1 END, gi.created_at ASC LIMIT 1");$q->execute(['s'=>$studioId]);$firstInquiry=$q->fetch()?:null;
    $q=$pdo->prepare("SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=:s AND status='new'");$q->execute(['s'=>$studioId]);$openInquiries=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=:s AND status='new'");$q->execute(['s'=>$studioId]);$unreadInquiries=(int)$q->fetchColumn();
    $noImage=count(array_filter($artworks,static fn(array $a):bool=>empty($a['primary_image'])));

    $suggestions=[];
    if($noImage>0)$suggestions[]=['title'=>$noImage.' work'.($noImage===1?' has':'s have').' no photograph','note'=>'Add images when you have time.','href'=>url('artworks'),'icon'=>'image'];
    if(!$suggestions)$suggestions[]=['title'=>'Nothing else needs doing','note'=>'Add a work whenever you are ready','href'=>url('artwork-new'),'icon'=>'plus'];

    $recent=$artworks;
    usort($recent,static fn(array $a,array $b):int=>strcmp((string)$b['created_at'],(string)$a['created_at'])?:((int)$b['id']<=>(int)$a['id']));
    $recent=array_slice($recent,0,4);
    $greeting='Welcome, '.trim((string)$user['display_name']);

    // Today is the artist's action surface. Navigation stays quiet; urgent,
    // state-backed work appears here until it is resolved.
    $attention=[];
    if($openInquiries>0){
        $one=$openInquiries===1;
        $isUnread=(string)($firstInquiry['status']??'')==='new';
        $attention[]=[
            'tone'=>'wine','icon'=>'mail',
            'title'=>$one?(($isUnread?'New inquiry from ':'Inquiry from ').(string)($firstInquiry['name']??'a collector')):$openInquiries.' inquiries need replies',
            'note'=>$one&&trim((string)($firstInquiry['artwork_title']??''))!==''?'About '.(string)$firstInquiry['artwork_title'].'. '.($isUnread?'Read the message and reply while the interest is fresh.':'Reply while the interest is fresh.'):(($unreadInquiries>0?$unreadInquiries.' unread. ':'').'Open the messages and reply while the interest is fresh.'),
            'action'=>$one?($isUnread?'Read message':'Open message'):'Open messages',
            'href'=>$one?url('contacts',['view'=>'messages','message_id'=>(int)$firstInquiry['id']]):url('contacts',['view'=>'messages']),
        ];
    }
    $q=$pdo->prepare("SELECT s.id,a.title FROM sales s JOIN artworks a ON a.id=s.artwork_id AND a.studio_id=s.studio_id WHERE s.studio_id=:s AND s.status='paid' AND s.refunded_minor=0 AND s.fulfillment_status NOT IN ('shipped','delivered') ORDER BY COALESCE(s.paid_at,s.created_at) ASC LIMIT 1");
    $q->execute(['s'=>$studioId]);$firstShipment=$q->fetch()?:null;
    if($toShip>0){
        $one=$toShip===1;
        $attention[]=[
            'tone'=>'rust','icon'=>'truck',
            'title'=>$one?(string)($firstShipment['title']??'A sold work').' needs shipping':$toShip.' sold works need shipping',
            'note'=>$one?'This sale is paid. Add tracking and mark it shipped when it leaves.':'These sales are paid and still need to be shipped.',
            'action'=>$one?'Open sale':'Open sales',
            'href'=>url('sales'),
        ];
    }
    // An accepted private price is also time-sensitive: the artist needs to
    // record the sale before fulfilling the work.
    $acceptedRows=accepted_offers_needing_sale($studioId);
    if($acceptedRows){
        $one=count($acceptedRows)===1;
        $attention[]=[
            'tone'=>'ochre','icon'=>'receipt',
            'title'=>$one?(string)$acceptedRows[0]['name'].' accepted a private price':count($acceptedRows).' private prices were accepted',
            'note'=>'Record the sale so payment and fulfillment stay connected to the work.',
            'action'=>'Record sale',
            'href'=>accepted_offer_sale_url($acceptedRows[0]),
        ];
    }
    // Relationship reminders become actionable on their chosen date and stay
    // here when overdue until the artist clears or reschedules the reminder.
    $today=studio_today($studioId);
    $q=$pdo->prepare('SELECT id,name,follow_up_on FROM contacts WHERE studio_id=:s AND follow_up_on IS NOT NULL AND follow_up_on<=:today ORDER BY follow_up_on ASC,name ASC');
    $q->execute(['s'=>$studioId,'today'=>$today]);
    foreach($q->fetchAll() as $followUp){
        $isOverdue=(string)$followUp['follow_up_on']<$today;
        $attention[]=[
            'tone'=>'sage','icon'=>'users',
            'title'=>'Follow up with '.(string)$followUp['name'],
            'note'=>$isOverdue?'Overdue since '.studio_format_date('j M Y',(string)$followUp['follow_up_on'],(int)$user['studio_id']).'. Open their record to follow up or choose another date.':'Due today. Open their record to follow up or choose another date.',
            'action'=>'Open person',
            'href'=>url('contacts',['id'=>(int)$followUp['id']]),
        ];
    }
    // Works coming back from a rental, and rental money that is due.
    if(function_exists('studio_rental_attention_items'))foreach(studio_rental_attention_items($studioId,$today) as $rentalItem)$attention[]=$rentalItem;
    $blocking=[];
    if($paused)$blocking[]='Your gallery is paused.';
    if((string)studio_setting($studioId,'payment_provider','')!==''&&!(bool)studio_setting($studioId,'payments_enabled',false))$blocking[]='Checkout is not connected.';
    render_app_start($user,'Overview','dashboard',true,'dash-page');
    ?>
    <div class="dash-head">
      <div>
        <h1 data-local-greeting data-time-zone="<?=h(studio_timezone($studioId)->getName())?>" data-display-name="<?=h(trim((string)$user['display_name']))?>"><?=h($greeting)?></h1>
        <p class="dash-head-summary"><?php if($attention): ?><?=count($attention)?> thing<?=count($attention)===1?'':'s'?> need<?=count($attention)===1?'s':''?> your attention.<?php elseif($blocking): ?><?=h(implode(' ',$blocking))?><?php elseif(!$siteLive): ?><?=h(t('today.summary.offline','Your website is offline, so collectors cannot see your works yet. Nothing is waiting on you today.'))?><?php else: ?><?=count($forSale)?> work<?=count($forSale)===1?' is':'s are'?> for sale on your site. Nothing is waiting on you today.<?php endif ?></p>
      </div>
      <a class="dash-add" href="<?=h(url('artwork-new'))?>"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>Add a new work</a>
    </div>

    <?php if($attention): ?>
    <section class="dash-attention" aria-labelledby="dash-attention-title">
      <div class="dash-attention-head">
        <div>
          <p class="eyebrow">NEEDS YOUR ATTENTION</p>
          <h2 id="dash-attention-title">Take care of these first</h2>
        </div>
        <span><?=count($attention)?> open</span>
      </div>
      <div class="dash-attention-list">
        <?php foreach($attention as $item): ?>
        <a class="dash-attention-item is-<?=h($item['tone'])?>" href="<?=h($item['href'])?>">
          <span class="dash-attention-mark"><i class="dash-attention-dot"></i><?=icon($item['icon'])?></span>
          <span class="dash-attention-copy"><strong><?=h($item['title'])?></strong><small><?=h($item['note'])?></small></span>
          <span class="dash-attention-action"><?=h($item['action'])?><b aria-hidden="true">›</b></span>
        </a>
        <?php endforeach ?>
      </div>
    </section>
    <?php endif ?>

    <?php if($paused): ?>
    <div class="dash-paused">
      <span class="dash-paused-dot"></span>
      <div>Your gallery is paused. Collectors see your message instead of your works.</div>
      <a class="dash-trial-cta" href="<?=h(url('gallery'))?>">Show my gallery again</a>
    </div>
    <?php endif ?>

    <div class="dash-kpis">
      <?php
      $kpis=[
        ['Works for sale',(string)count($forSale),$siteLive?'live on your site right now':($paused?t('today.kpi.for_sale.paused','your gallery is paused'):t('today.kpi.for_sale.offline','your website is offline')),'Works you have published and marked available. Drafts and sold pieces are not counted.'],
        ['Everything is worth',format_money($asking,$currency),count($available)>count($forSale)
            ?t('today.kpi.worth.with_drafts','if all {count} works marked available sold at your asking price, {drafts} of them not for sale yet',['count'=>count($available),'drafts'=>count($available)-count($forSale)])
            :t('today.kpi.worth','if all {count} works marked available sold at your asking price',['count'=>count($available)]),'Add up the asking price of every available work. It is not money you have, it is what is on the wall.'],
        ['Orders so far',(string)$orderCount,'All recorded orders','Every checkout ever started, including ones that expired before payment. Sales shows you which is which.'],
        ['Taken this year',format_money($taken,$currency),'received through your records','Money actually received. Sales made in person are counted here too, once you record them.'],
      ];
      foreach($kpis as [$label,$value,$note,$help]): ?>
      <div class="dash-kpi">
        <div class="dash-kpi-label"><?=h($label)?><?=help_mark($help)?></div>
        <div class="dash-kpi-value"><?=h($value)?></div>
        <div class="dash-kpi-note"><?=h($note)?></div>
      </div>
      <?php endforeach ?>
    </div>

    <div class="dash-card dash-keep">
      <div class="dash-card-title">If every available work sold today<?=help_mark('The asking prices of all your available works added together, and what would actually reach your bank account once you have crated, insured and sent each one.')?></div>
      <div class="dash-card-sub"><?=h(format_money($asking,$currency))?> asking, less what it costs you to ship it all.</div>
      <div class="dash-keep-bar">
        <div class="dash-keep-keep" style="width:<?=$shipping>0?$keepPercent:100?>%">You keep <?=h(format_money($keep,$currency))?></div>
        <?php if($shipping>0): ?><div class="dash-keep-ship" style="width:<?=100-$keepPercent?>%">Shipping <?=h(format_money($shipping,$currency))?></div><?php endif ?>
      </div>
      <?php if($shipping===0): ?><div class="dash-card-sub dash-keep-noship">No shipping costs are recorded on these works yet, so nothing is deducted.</div><?php endif ?>
      <div class="dash-keep-note"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v-5M12 8h.01M12 22a10 10 0 100-20 10 10 0 000 20z"/></svg><?php require_once dirname(__DIR__) . '/app/selling_settings.php'; $keepCountry=strtoupper(trim((string)($user['country_code']??''))); ?><?=h($keepCountry===''||$keepCountry==='US'?t('dashboard.keep.tax_note','{tax} is not in either number. Checkout adds it on top of the price.',['tax'=>studio_sale_tax_name((string)($user['country_code']??''))]):t('dashboard.keep.tax_note_included','{tax} is already in both numbers. It comes off for buyers outside {area}.',['tax'=>studio_price_tax_word($keepCountry),'area'=>studio_vat_home_area_name($keepCountry)]))?></div>
    </div>

    <div class="dash-row dash-row--wide">
      <div class="dash-card">
        <div class="dash-card-head"><div class="dash-card-title">Value of what you have for sale</div><code>LAST 12 MONTHS</code></div>
        <div class="dash-card-sub">Goes up when you add work, down when something sells.</div>
        <?php $monthsWithValue=count(array_filter($points)); ?>
        <?=dashboard_area_chart($points,$currency)?>
        <?php if($monthsWithValue<=1): ?><div class="dash-card-sub">Everything here was added recently, so there is only one month to show. The shape fills in as the months pass.</div><?php endif ?>
      </div>
      <div class="dash-card">
        <div class="dash-card-title">Where your work stands</div>
        <div class="dash-card-sub"><?=count($artworks)?> work<?=count($artworks)===1?'':'s'?> on record</div>
        <?php foreach($statusRows as $r): ?>
        <div class="dash-status">
          <div class="dash-status-top"><span><?=h($r['label'])?></span><code><?=(int)$r['count']?></code></div>
          <div class="dash-status-track"><div style="width:<?=max(0,round($r['count']/$totalWorks*100))?>%;background:<?=h($r['colour'])?>"></div></div>
          <div class="dash-status-plain"><?=h($r['plain'])?></div>
        </div>
        <?php endforeach ?>
      </div>
    </div>

    <div class="dash-row">
      <div class="dash-card">
        <div class="dash-card-title">How your prices are spread</div>
        <div class="dash-card-sub">Most collectors start at the bottom of a range.</div>
        <?=dashboard_ladder($bands)?>
      </div>
      <div class="dash-card">
        <div class="dash-card-title">What happened lately</div>
        <?php if(!$activity): ?><div class="dash-empty">Nothing recorded yet.</div><?php endif ?>
        <?php foreach($activity as $a): ?>
        <div class="dash-activity"><span class="dash-activity-who">You</span><div><?php if(trim((string)($a['title']??''))!==''):?><strong><?=h($a['title'])?></strong> · <?php endif?><?=h($a['note'])?></div><code><?=h(studio_format_date('M j',(string)$a['created_at'],(int)$user['studio_id']))?></code></div>
        <?php endforeach ?>
      </div>
    </div>

    <div class="dash-row dash-row--narrow">
      <div class="dash-card">
        <div class="dash-card-title">Good things to do next</div>
        <div class="dash-card-sub">Suggestions, not chores. Ignore any of them.</div>
        <?php foreach($suggestions as $s): ?>
        <a class="dash-suggestion" href="<?=h($s['href'])?>"><?=icon($s['icon'])?><span><strong><?=h($s['title'])?></strong><small><?=h($s['note'])?></small></span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#c8c2b9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg></a>
        <?php endforeach ?>
      </div>
      <div class="dash-card">
        <div class="dash-card-head"><div class="dash-card-title">Newest in the studio</div><a class="dash-seeall" href="<?=h(url('artworks'))?>">See all <?=count($artworks)?></a></div>
        <div class="dash-recent">
          <?php foreach($recent as $w): ?>
          <a href="<?=h(url('artwork',['id'=>(int)$w['id']]))?>">
            <div class="dash-recent-image"><?php $src=!empty($w['primary_image'])?public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''):''; if($src!==''): ?><img src="<?=h($src)?>" alt=""><?php endif ?></div>
            <div class="dash-recent-title"><?=h($w['title'])?></div>
            <code><?=h(format_money((int)$w['price_minor'],(string)$w['currency_code']))?></code>
          </a>
          <?php endforeach ?>
        </div>
      </div>
    </div>
    <?php
    render_app_end();
}

function handle_artwork_new(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    verify_csrf();
    $input = $_POST;
    unset($input['csrf_token']);
    $_SESSION['artwork_old'] = $input;
    $intakeKey=(string)($input['intake_key']??'');
    if(!preg_match('/^[a-f0-9]{32}$/D',$intakeKey)||!array_key_exists($intakeKey,(array)($_SESSION['artwork_intakes']??[]))){
        flash('error','This form has expired. Please add the artwork from a fresh form.');
        redirect(url('artwork-new'));
    }
    if((int)$_SESSION['artwork_intakes'][$intakeKey]>0){
        unset($_SESSION['artwork_old']);
        redirect(url('artwork',['id'=>(int)$_SESSION['artwork_intakes'][$intakeKey],'tab'=>'words']));
    }
    $useAi=($input['completion_mode']??'manual')==='ai';
    if($useAi&&(($input['ai_consent']??'')!=='1'||!artwork_ai_available($user))){
        flash('error',($input['ai_consent']??'')!=='1'?'Choose Yes, finish my entry, or save the artwork as a draft.':'Artwork writing is not enabled for this studio yet. Save the artwork as a draft.');
        redirect(url('artwork-new'));
    }
    if($useAi&&preg_match_all('/[\p{L}\p{N}]+/u',(string)($input['concept_note']??''),$noteWords)<10){
        flash('error','Write at least 10 words about the work so Museum.Studio can finish your entry.');
        redirect(url('artwork-new'));
    }

    $errors = validate_artwork_input($input);
    if ($errors !== []) {
        foreach ($errors as $error) {
            flash('error', $error);
        }
        redirect(url('artwork-new'));
    }

    try {
        $artworkId=create_artwork_record($user, $input, $_FILES);
        $_SESSION['artwork_intakes'][$intakeKey]=$artworkId;
        unset($_SESSION['artwork_old']);
    } catch (InvalidArgumentException $exception) {
        flash('error', $exception->getMessage());
        redirect(url('artwork-new'));
    } catch (Throwable $exception) {
        error_log('Artwork creation error: ' . $exception->getMessage());
        flash('error', 'The artwork could not be saved. No partial record was kept.');
        redirect(url('artwork-new'));
    }
    if($useAi){
        try{
            artwork_ai_request($user,$artworkId,$intakeKey,true);
            flash('success','Your artwork is saved. Review the writing below before using it.');
        }catch(Throwable $e){
            flash('error',$e instanceof InvalidArgumentException?$e->getMessage():'Your artwork was saved, but the writing service could not finish. You can complete the description here.');
        }
        redirect(url('artwork',['id'=>$artworkId,'tab'=>'words']));
    }
    flash('success', 'Artwork saved as a draft. Its inventory ID was created automatically.');
    redirect(url('artworks'));
}

function render_artworks(array $user): void
{
    $artworks = list_artworks((int) $user['studio_id']);
    $sampleState = sample_content_state($user);
    $canAddSamples = $artworks === [] && ($user['account_kind'] ?? 'artist') === 'artist' && (int) ($sampleState['stage'] ?? 0) === 5 && user_can($user,'studio.manage');
    render_app_start($user, 'Artworks', 'artworks');
    ?>
    <div class="page-heading works-page-heading">
        <div>
            <p class="eyebrow">YOUR CATALOG</p>
            <h1>Your works<?=help_mark('Every artwork record, including private drafts. Arrange works or drag a row, then save the order. Only works marked On website appear publicly, in that saved order. Click a title to open the full record.')?></h1>
            <?php if ($artworks === []): ?>
                <p><?= $canAddSamples ? 'Add sample content to explore a complete studio, or add your own work.' : 'Add your first artwork to start your catalog.' ?></p>
            <?php else: ?>
                <p>Use Arrange works to move selected works, or drag nearby rows into order. Only works marked On website are shown there. Click a title to open the complete artwork record.</p>
            <?php endif; ?>
        </div>
        <div class="works-heading-actions">
        <?php if ($canAddSamples): ?>
            <form class="works-heading-action" method="post" action="<?= h(url('signup-samples')) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="return_to" value="artworks">
                <button class="button button--primary" type="submit">Add sample content</button>
            </form>
        <?php else: ?>
            <a class="button button--primary works-heading-action" href="<?= h(url('artwork-new')) ?>">Add artwork</a>
        <?php endif; ?>
        <?php if ($artworks !== []): require_once dirname(__DIR__) . '/app/fair_kit.php'; ?><?= fair_kit_menu($user, $artworks) ?><?php endif; ?>
        </div>
    </div>
    <?php if ($artworks === []): ?>
        <section class="empty-panel">
            <div class="empty-mark"><?= icon('image') ?></div>
            <div><h2>No artworks yet.</h2><p><?= $canAddSamples ? 'Sample content includes artworks, people, messages, offers, sales and Lookbooks. Everything stays private.' : 'Start with a photo and the details you know.' ?></p><a class="text-link" href="<?= h(url('artwork-new')) ?>">Add my own artwork</a></div>
        </section>
    <?php else: ?>
        <form method="post" action="<?=h(url('artworks'))?>" data-works-order-form><?=csrf_field()?><input type="hidden" name="artwork_order" data-works-order-value value="<?=h(implode(',',array_column($artworks,'id')))?>"><div class="works-tools"><label><span>Search your works <?=help_mark('Search by title, reference or material. Separate entries with commas to find several works at once, for example: 498, 497, 496. A work appears if it matches any entry. Search only narrows the list; tick the works you want to move. Clear the search to show all works again.')?></span><input type="search" aria-label="Search your works" data-works-search placeholder="Search by title, ID or material"></label><button class="button button--secondary" type="button" data-works-newest>Newest first</button><button class="button button--secondary" type="submit">Save website order</button></div><?= artwork_order_tools($artworks) ?><section class="artwork-list-panel" data-works-sort><?= artwork_table($artworks) ?></section></form>
    <?php endif; ?>
    <?php
    render_app_end();
}

function render_artwork_new(array $user): void
{
    $old = (array) ($_SESSION['artwork_old'] ?? []);
    unset($_SESSION['artwork_old']);
    $year = (string) ($old['year_created'] ?? gmdate('Y'));
    $category = (string) ($old['category'] ?? 'Painting');
    $uploadTooLarge = !empty($_SESSION['artwork_new_upload_too_large']);
    unset($_SESSION['artwork_new_upload_too_large']);
    $serverLimits = artwork_new_server_upload_limits();
    render_app_start($user, 'Add artwork', 'artworks');
    ?>
    <div class="intake-heading">
        <a class="back-link" href="<?= h(url('artworks')) ?>">← Back to artworks</a>
        <p class="eyebrow">NEW RECORD</p>
        <h1>Add an artwork</h1>
        <p>Start with the facts you know. You can edit the completed record before anything is published.</p>
    </div>

    <form class="artwork-form" method="post" action="<?= h(url('artwork-new')) ?>" enctype="multipart/form-data" data-artwork-form data-studio="<?= (int) $user['studio_id'] ?>" data-post-bytes="<?= (int) $serverLimits['post'] ?>" data-file-bytes="<?= (int) $serverLimits['file'] ?>" data-too-large-together="<?= h(artwork_new_upload_too_large_message()) ?>"<?= $uploadTooLarge ? ' data-upload-too-large' : '' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="intake_key" value="<?=h(artwork_ai_intake_key())?>">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= ARTWORK_IMAGE_MAX_BYTES ?>">

        <section class="form-section">
            <div class="form-section__intro"><span>01</span><div><h2>What kind of work is it?</h2><p>Choose the closest match.</p></div></div>
            <div class="category-grid" role="radiogroup" aria-label="Artwork category">
                <?php foreach (['Painting', 'Sculpture', 'Photography', 'Drawing', 'Collage'] as $option): ?>
                    <label class="category-card<?= $category === $option ? ' is-selected' : '' ?>">
                        <input type="radio" name="category" value="<?= h($option) ?>"<?= $category === $option ? ' checked' : '' ?>>
                        <span class="category-mark"><?= icon(category_icon($option)) ?></span><strong><?= h($option) ?></strong>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="form-section">
            <div class="form-section__intro"><span>02</span><div><h2>Add images</h2><p>The first image is the main view. Add up to five more public views.</p></div></div>
            <div class="upload-grid">
                <label class="upload-box upload-box--primary">
                    <input type="file" name="primary_image" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif" data-image-input data-image-role="Main image">
                    <span class="upload-icon"><?= icon('upload') ?></span><strong>Main image</strong><small>Choose the clearest front view</small><span class="upload-preview" data-preview></span>
                </label>
                <label class="upload-box">
                    <input type="file" name="additional_images[]" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif" multiple data-image-input data-image-role="Additional images">
                    <span class="upload-icon"><?= icon('plus') ?></span><strong>Additional images</strong><small>Details, sides or installation views</small><span class="upload-preview" data-preview></span>
                </label>
            </div>
            <p class="upload-rule"><strong>Up to 6 images total.</strong> JPG, JPEG, PNG, WebP, HEIC or HEIF. Maximum 10 MB each and 28 MB combined.</p>
            <div class="client-error" data-image-error role="alert"></div>
        </section>

        <section class="form-section">
            <div class="form-section__intro"><span>03</span><div><h2>Enter the facts</h2><p>These details stay factual and are never invented.</p></div></div>
            <div class="field-stack">
                <label>Artwork title <?=field_help('Enter the final title exactly as it should appear. Museum.Studio never rewrites, corrects or normalizes it.','Why is the title protected?')?> <span class="required">Required</span><input name="title" maxlength="255" value="<?= h($old['title'] ?? '') ?>" required><small>This exact title remains untouched.</small></label>
                <div class="form-grid"><label>Series <span class="help-dot" title="A group of works made together or around one idea. Leave it empty for a one off. Works in a series are shown together on your gallery.">?</span> <span class="optional">Optional</span><input name="series_text" value="<?=h($old['series_text']??'')?>" placeholder="Leave empty if it is a one-off"></label><label>What it shows <span class="help-dot" title="What is in the picture, in plain words. Separate each one with a comma. People, landscape, robots, machinery. Helps collectors find it.">?</span> <span class="optional">Optional</span><input name="subject_text" value="<?=h($old['subject_text']??'')?>" placeholder="People, landscape, abstract…"></label></div>
                <!-- Year, unit and price first, then the three measurements together in the
                     unit chosen above. Height, width and depth used to be split across two
                     rows with the unit stranded away from the numbers it governs. -->
                <div class="form-grid form-grid--three form-grid--year-unit">
                    <label>Year <?=field_help('The year the artwork was completed. Use the completion year, not the year it was first exhibited or sold.','Which year belongs here?')?><input name="year_created" type="number" min="1000" max="<?= (int) gmdate('Y') + 1 ?>" value="<?= h($year) ?>"></label>
                    <label>Dimension unit <?=field_help('This unit applies to height, width, depth and base diameter on this form. Choose it before entering measurements so the saved numbers are not mislabeled.','Which fields use this unit?')?><?php $newWorkUnit = (string) ($old['dimension_unit'] ?? (studio_measurement_unit((int) $user['studio_id'], (string) ($user['country_code'] ?? '')) === 'cm' ? 'cm' : 'in')); ?><select name="dimension_unit"><option value="in"<?= $newWorkUnit === 'in' ? ' selected' : '' ?>>Inches</option><option value="cm"<?= $newWorkUnit === 'cm' ? ' selected' : '' ?>>Centimeters</option></select></label>
                    <label>Price (<?= h($user['currency_code']) ?>) <span class="help-dot" title="What you are asking. You can change it any time, offer a private price to one person, or leave it empty and take inquiries instead.">?</span><input name="price" inputmode="decimal" value="<?= h($old['price'] ?? '') ?>"></label>
                </div>
                <div class="form-grid form-grid--three form-grid--sizes">
                    <label>Height <?=field_help('Measure the artwork itself from bottom to top. Do not add the box, crate or other packing.','How is height measured?')?><input name="height" inputmode="decimal" value="<?= h($old['height'] ?? '') ?>"></label>
                    <label>Width <?=field_help('Measure the artwork itself from side to side. Do not add the box, crate or other packing.','How is width measured?')?><input name="width" inputmode="decimal" value="<?= h($old['width'] ?? '') ?>"></label>
                    <label>Depth <?=field_help('The front-to-back depth of the artwork itself. Leave it empty for a flat work when depth is not part of its catalog dimensions.','When should I enter depth?')?> <span class="optional">Optional</span><input name="depth" inputmode="decimal" value="<?= h($old['depth'] ?? '') ?>"></label>
                </div>
                <label>Medium and materials <span class="help-dot" title="What the work is made of. Separate each one with a comma. Acrylic, oil, ink, bronze. This appears on the public page, the certificate and the invoice.">?</span> <input name="medium_materials" maxlength="1000" value="<?= h($old['medium_materials'] ?? '') ?>" placeholder="For example: acrylic, ink and oil stick on canvas"></label>
                <div class="form-grid">
                    <label>Support or surface <span class="help-dot" title="What the work is made on, rather than what it is made of. Separate each one with a comma. Canvas, panel, paper, board.">?</span> <span class="optional">Optional</span><input name="support_materials" maxlength="500" value="<?= h($old['support_materials'] ?? '') ?>" placeholder="Canvas, linen, paper, wood…"></label>
                    <label>Edition <span class="help-dot" title="Whether this is one of a kind or one of several. Write it the way you want a collector to read it. Unique, 1 of 1, or 3 of 25.">?</span> <span class="optional">Optional</span><input name="edition_text" maxlength="120" value="<?= h($old['edition_text'] ?? '') ?>" placeholder="For example, 2/10"></label>
                </div>
                <div class="form-grid">
                    <label>Weight <span class="help-dot" title="Used to work out real shipping. A guess here means you pay the difference, so leave it empty rather than estimating.">?</span> <span class="optional">If known</span><input name="weight" inputmode="decimal" value="<?= h($old['weight'] ?? '') ?>"></label>
                    <label>Weight unit <?=field_help('The unit used for the measured artwork weight. If you do not know the weight, leave both the number and unit empty rather than estimating.','When should I choose a unit?')?><select name="weight_unit"><option value="">Not specified</option><option value="lb"<?= ($old['weight_unit'] ?? '') === 'lb' ? ' selected' : '' ?>>Pounds</option><option value="kg"<?= ($old['weight_unit'] ?? '') === 'kg' ? ' selected' : '' ?>>Kilograms</option></select></label>
                </div>
                <div class="form-grid"><label data-category-extra="Sculpture">Base diameter <span class="help-dot" title="The width of the base the piece stands on. Used to work out crating, because the base often decides the box size rather than the work itself.">?</span> <span class="optional">Sculpture</span><input name="base_diameter" inputmode="decimal" value="<?=h($old['base_diameter']??'')?>"></label><label data-category-extra="Photography,Drawing">Paper or image size <span class="help-dot" title="The printed image area, or the whole sheet including any border. Say which, because collectors and framers read these differently.">?</span> <span class="optional">Photography and drawing</span><input name="secondary_size_text" value="<?=h($old['secondary_size_text']??'')?>" placeholder="The image area or whole sheet"></label></div>
                <label>Style <span class="help-dot" title="A few words a collector might search for. Separate each one with a comma. Conceptual, figurative, abstract. Helps people find the work.">?</span> <span class="optional">Optional</span><input name="style_tags" value="<?=h($old['style_tags']??'')?>" placeholder="Conceptual, figurative…"></label>
            </div>
        </section>

        <section class="form-section artwork-finish-section">
            <div class="artwork-finish-grid">
                <div class="artwork-finish-note"><label><span class="artwork-finish-label">Your note about this work <?=field_help('Private source material for the description. Write what is happening, what the work is about and any object or detail whose meaning must not be missed. Collectors never see this note.','What should I write here?')?></span><textarea name="concept_note" maxlength="1200" rows="4" placeholder="In only a few words, describe what inspired the work, what it shows or means, the mood you intended, and any material, process, or detail the image cannot explain."><?= h(trim(trim((string) ($old['concept_note'] ?? '')) . "\n\n" . trim((string) ($old['ai_guidance'] ?? '')))) ?></textarea><span class="client-error" data-artwork-note-error aria-live="polite"></span><small>Collectors never see it.</small></label></div>
                <div class="artwork-finish-choice">
                    <div class="artwork-finish-choice-buttons">
                    <?php if(artwork_ai_available($user)): ?>
                    <input type="hidden" name="ai_consent" value="1">
                    <p data-artwork-ai-progress role="status" hidden>Saving your artwork and finishing its entry. This may take a minute.</p>
                    <button class="button button--secondary artwork-save-draft" type="submit" name="completion_mode" value="manual">No, save as draft</button>
                    <button class="button button--primary" type="submit" name="completion_mode" value="ai">Yes, finish my entry</button>
                    <?php else: ?>
                    <button class="button button--primary" type="submit" name="completion_mode" value="manual">Save artwork as draft</button>
                    <?php endif ?>
                    </div>
                    <button class="button button--secondary artwork-gallery-preview-button" type="button" data-artwork-preview-needs-save>Preview this entry in gallery</button>
                </div>
            </div>
        </section>
    </form>
    <?php
    render_app_end();
}

function render_artwork(array $user, int $artworkId): void
{
    $artwork = get_artwork((int) $user['studio_id'], $artworkId);
    if ($artwork === null) {
        http_response_code(404);
        render_not_found($user);
        return;
    }

    render_app_start($user, (string) $artwork['title'], 'artworks');
    $dimensions = array_filter([
        decimal_display($artwork['height'] ?? null),
        decimal_display($artwork['width'] ?? null),
        decimal_display($artwork['depth'] ?? null),
    ], static fn (string $value): bool => $value !== '');
    ?>
    <div class="record-heading">
        <div>
            <a class="back-link" href="<?= h(url('artworks')) ?>">← Back to artworks</a>
            <p class="eyebrow"><?= h($artwork['inventory_id']) ?>, <?= h(strtoupper((string) $artwork['record_status'])) ?></p>
            <h1><?= h($artwork['title']) ?></h1>
            <p><?= h($artwork['category']) ?>, <?= h($artwork['year_created']) ?></p>
        </div>
        <div class="record-actions"><span class="status-pill">Private draft</span><a class="button button--secondary" href="<?= h(url('artwork-edit', ['id' => $artworkId])) ?>">Edit facts</a></div>
    </div>

    <section class="record-layout">
        <div class="record-visuals">
            <?php if ($artwork['images'] !== []): ?>
                <div class="record-main-image"><img src="<?= h(public_versioned_image_url((string)$artwork['images'][0]['storage_path'],$artwork['updated_at']??'')) ?>" alt="<?= h($artwork['title']) ?>"></div>
                <?php if (count($artwork['images']) > 1): ?><div class="record-thumbs"><?php foreach ($artwork['images'] as $image): ?><img src="<?= h(public_versioned_image_url((string)$image['storage_path'],$artwork['updated_at']??'')) ?>" alt=""><?php endforeach; ?></div><?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="record-facts">
            <p class="eyebrow">FACTUAL RECORD</p>
            <dl>
                <div><dt>Title</dt><dd><?= h($artwork['title']) ?></dd></div>
                <div><dt>Category</dt><dd><?= h($artwork['category']) ?></dd></div>
                <div><dt>Year</dt><dd><?= h($artwork['year_created']) ?></dd></div>
                <div><dt>Dimensions</dt><dd><?= h(implode(' × ', $dimensions)) ?> <?= h($artwork['dimension_unit']) ?></dd></div>
                <div><dt>Medium and materials</dt><dd><?= h($artwork['medium_materials']) ?></dd></div>
                <?php if (!empty($artwork['support_materials'])): ?><div><dt>Support</dt><dd><?= h($artwork['support_materials']) ?></dd></div><?php endif; ?>
                <?php if (!empty($artwork['edition_text'])): ?><div><dt>Edition</dt><dd><?= h($artwork['edition_text']) ?></dd></div><?php endif; ?>
                <?php if (!empty($artwork['weight'])): ?><div><dt>Weight</dt><dd><?= h(decimal_display($artwork['weight'])) ?> <?= h($artwork['weight_unit']) ?></dd></div><?php endif; ?>
                <div><dt>Private price</dt><dd><?= h(format_money((int) $artwork['price_minor'], (string) $artwork['currency_code'])) ?></dd></div>
            </dl>
        </div>
    </section>

    <section class="record-copy-grid">
        <article class="record-card"><p class="eyebrow"><?= !empty($artwork['catalog_caption']) ? 'CATALOG CAPTION' : 'ARTIST NOTE' ?></p><h2><?= !empty($artwork['catalog_caption']) ? 'Intro artwork description' : 'What the artist supplied' ?></h2><p><?= nl2br(h($artwork['catalog_caption'] ?: $artwork['concept_note'])) ?></p></article>
        <article class="record-card<?= !empty($artwork['public_description']) ? '' : ' record-card--muted' ?>"><p class="eyebrow">MAIN DESCRIPTION</p><h2>Artwork-page writing</h2><?php if (!empty($artwork['public_description'])): ?><p><?= nl2br(h($artwork['public_description'])) ?></p><?php else: ?><p>This record has no description yet. Open the Words tab to write it. Artwork facts stay under your control.</p><?php endif; ?><span class="status-pill"><?= h(str_replace('_', ' ', ucfirst((string) $artwork['ai_status']))) ?></span></article>
    </section>
    <?php
    render_app_end();
}

function handle_artwork_edit(array $user, int $artworkId): void
{
    $artwork = get_artwork((int) $user['studio_id'], $artworkId);
    if ($artwork === null) {
        http_response_code(404);
        render_not_found($user);
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $input = $_POST;
        unset($input['csrf_token']);
        $errors = validate_artwork_input($input);
        if ($errors !== []) {
            foreach ($errors as $error) {
                flash('error', $error);
            }
            $_SESSION['artwork_edit_old_' . $artworkId] = $input;
            redirect(url('artwork-edit', ['id' => $artworkId]));
        }

        try {
            optimistic_claim_artwork(db(), (int) $user['studio_id'], $artworkId, optimistic_expected_version($input, 'artwork_version'));
            update_artwork_facts($user, $artworkId, $input);
            unset($_SESSION['artwork_edit_old_' . $artworkId]);
            flash('success', 'The factual artwork record was updated.');
            redirect(url('artwork', ['id' => $artworkId]));
        } catch (Throwable $exception) {
            error_log('Artwork update error: ' . $exception->getMessage());
            flash('error', $exception instanceof OptimisticLockException ? $exception->getMessage() : 'The changes could not be saved.');
            redirect(url('artwork-edit', ['id' => $artworkId]));
        }
    }

    $old = (array) ($_SESSION['artwork_edit_old_' . $artworkId] ?? []);
    unset($_SESSION['artwork_edit_old_' . $artworkId]);
    $values = $old + [
        'title' => $artwork['title'], 'category' => $artwork['category'], 'year_created' => $artwork['year_created'],
        'height' => decimal_display($artwork['height']), 'width' => decimal_display($artwork['width']), 'depth' => decimal_display($artwork['depth']),
        'dimension_unit' => $artwork['dimension_unit'], 'medium_materials' => $artwork['medium_materials'],
        'support_materials' => $artwork['support_materials'], 'edition_text' => $artwork['edition_text'],
        'weight' => decimal_display($artwork['weight']), 'weight_unit' => $artwork['weight_unit'],
        'price' => number_format(((int) $artwork['price_minor']) / 100, 2, '.', ''),
        'concept_note' => $artwork['concept_note'], 'ai_guidance' => $artwork['ai_guidance'],
    ];

    render_app_start($user, 'Edit ' . $artwork['title'], 'artworks');
    ?>
    <div class="intake-heading">
        <a class="back-link" href="<?= h(url('artwork', ['id' => $artworkId])) ?>">← Back to artwork</a>
        <p class="eyebrow"><?= h($artwork['inventory_id']) ?></p>
        <h1>Edit the facts</h1>
        <p>The inventory ID never changes. Saving here does not publish the artwork.</p>
    </div>
    <form class="artwork-form" method="post" action="<?= h(url('artwork-edit', ['id' => $artworkId])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="artwork_version" value="<?=(int)$artwork['row_version']?>">
        <section class="form-section">
            <div class="form-section__intro"><span>01</span><div><h2>Artwork identity</h2><p>Artist-supplied factual information.</p></div></div>
            <label>Artwork title <span class="required">Required</span><input name="title" maxlength="255" value="<?= h($values['title']) ?>" required></label>
            <div class="form-grid">
                <label>Category<select name="category"><?php foreach (['Painting', 'Sculpture', 'Photography', 'Drawing', 'Collage'] as $option): ?><option value="<?= h($option) ?>"<?= $values['category'] === $option ? ' selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label>
                <label>Year<input name="year_created" type="number" min="1000" max="<?= (int) gmdate('Y') + 1 ?>" value="<?= h($values['year_created']) ?>"></label>
            </div>
        </section>
        <section class="form-section">
            <div class="form-section__intro"><span>02</span><div><h2>Physical facts</h2><p>Measurements, materials and edition.</p></div></div>
            <div class="form-grid form-grid--three"><label>Height<input name="height" inputmode="decimal" value="<?= h($values['height']) ?>"></label><label>Width<input name="width" inputmode="decimal" value="<?= h($values['width']) ?>"></label><label>Depth <span class="optional">Optional</span><input name="depth" inputmode="decimal" value="<?= h($values['depth']) ?>"></label></div>
            <div class="form-grid"><label>Dimension unit<select name="dimension_unit"><option value="in"<?= $values['dimension_unit'] === 'in' ? ' selected' : '' ?>>Inches</option><option value="cm"<?= $values['dimension_unit'] === 'cm' ? ' selected' : '' ?>>Centimeters</option></select></label><label>Price (<?= h($user['currency_code']) ?>)<input name="price" inputmode="decimal" value="<?= h($values['price']) ?>"></label></div>
            <label>Medium and materials<input name="medium_materials" maxlength="1000" value="<?= h($values['medium_materials']) ?>"></label>
            <div class="form-grid"><label>Support or surface <span class="optional">Optional</span><input name="support_materials" maxlength="500" value="<?= h($values['support_materials']) ?>"></label><label>Edition <span class="optional">Optional</span><input name="edition_text" maxlength="120" value="<?= h($values['edition_text']) ?>"></label></div>
            <div class="form-grid"><label>Weight <span class="optional">If known</span><input name="weight" inputmode="decimal" value="<?= h($values['weight']) ?>"></label><label>Weight unit<select name="weight_unit"><option value="">Not specified</option><option value="lb"<?= $values['weight_unit'] === 'lb' ? ' selected' : '' ?>>Pounds</option><option value="kg"<?= $values['weight_unit'] === 'kg' ? ' selected' : '' ?>>Kilograms</option></select></label></div>
        </section>
        <section class="form-section">
            <div class="form-section__intro"><span>03</span><div><h2>Artist notes</h2><p>Private notes about this work.</p></div></div>
            <label>Your note about this work <span class="optional">Optional</span><textarea name="concept_note" maxlength="1200" rows="6"><?= h(trim(trim((string) $values['concept_note']) . "\n\n" . trim((string) $values['ai_guidance']))) ?></textarea><small>Private note. It is never shown to collectors.</small></label>
        </section>
        <footer class="form-actions"><p>Changes remain private.</p><div><a class="button button--secondary" href="<?= h(url('artwork', ['id' => $artworkId])) ?>">Cancel</a><button class="button button--primary" type="submit">Save factual changes</button></div></footer>
    </form>
    <?php
    render_app_end();
}

function render_not_found(array $user): void
{
    render_app_start($user, 'Not found', '');
    ?><section class="empty-panel"><div><p class="eyebrow">404</p><h1>Page not found.</h1><a class="text-link" href="<?= h(url()) ?>">Return to overview</a></div></section><?php
    render_app_end();
}

function drawer_return_page(): string
{
    $return = (string) ($_GET['return'] ?? $_POST['return'] ?? 'dashboard');
    $allowed = ['dashboard', 'artworks', 'artwork', 'artwork-new', 'contacts', 'private-prices', 'sales', 'getting-paid', 'lookbooks', 'storefront', 'support'];
    return in_array($return, $allowed, true) ? $return : 'dashboard';
}

function drawer_url(string $page, array $params = []): string
{
    return url($page, $params);
}

function drawer_return_current(): string
{
    $page = (string) ($_GET['page'] ?? 'dashboard');
    $allowed = ['dashboard', 'artworks', 'artwork', 'artwork-new', 'contacts', 'private-prices', 'sales', 'getting-paid', 'lookbooks', 'storefront', 'support'];
    return in_array($page, $allowed, true) ? $page : 'dashboard';
}

function render_open_drawers(): void
{
    $user = current_user();
    if ($user === null) {
        return;
    }
    // A fault inside a drawer must never truncate the screen behind it.
    if (drawer_open('stats') && ($GLOBALS['studio_active_page'] ?? '') === 'sales') {
        try {
            render_statistics_drawer($user);
        } catch (Throwable $e) {
            error_log('Statistics drawer error: ' . $e->getMessage());
            render_drawer_fault('Your statistics', 'Those figures could not be read just now. Nothing has been changed.', 'stats');
        }
    }
    if (drawer_open('settings')) {
        try {
            render_settings_drawer($user, (string) ($_GET['section'] ?? 'profile'));
        } catch (Throwable $e) {
            error_log('Settings drawer error: ' . $e->getMessage());
            render_drawer_fault('Settings', 'Your settings could not be opened just now. Nothing has been changed.');
        }
    }
}

function render_drawer_fault(string $title, string $message, string $shape = 'settings'): void
{
    $close = drawer_current_url();
    if ($shape === 'stats') {
        ?><div class="stats-layer">
          <a class="stats-veil" href="<?= h($close) ?>" data-drawer-close tabindex="-1" aria-label="Close"></a>
          <section class="stats-panel stats-panel--fault" role="dialog" aria-modal="true" data-drawer="fault">
            <header class="stats-head"><div><h1><?= h($title) ?></h1><p><?= h($message) ?></p></div>
            <a class="drawer-close-round" href="<?= h($close) ?>" aria-label="Close statistics" data-drawer-close><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a></header>
          </section>
        </div><?php
        return;
    }
    ?><a class="drawer-veil" href="<?= h($close) ?>" data-drawer-close tabindex="-1" aria-label="Close"></a>
    <aside class="drawer-panel" role="dialog" aria-modal="true" data-drawer="fault">
      <header class="drawer-head"><div class="drawer-head-left"><div class="drawer-head-title"><div><h1><?= h($title) ?></h1><p><?= h($message) ?></p></div></div></div>
      <a class="drawer-close-round" href="<?= h($close) ?>" aria-label="Close" data-drawer-close><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a></header>
    </aside><?php
}

function drawer_open(string $name): bool
{
    return isset($_GET[$name]);
}

function drawer_current_url(array $add = [], array $drop = []): string
{
    $params = $_GET;
    $page = (string) ($params['page'] ?? 'dashboard');
    unset($params['page']);
    // The tour flag is never carried to another link, or the tour would reopen on top of Settings.
    foreach (array_merge($drop, ['settings', 'stats', 'section', 'onboarding']) as $key) {
        if (!array_key_exists($key, $add)) {
            unset($params[$key]);
        }
    }
    return url($page, array_merge($params, $add));
}

function render_app_start(array $user, string $title, string $activePage, bool $showTopbar = true, string $mainClass = ''): void
{
    $GLOBALS['studio_active_page'] = $activePage;
    render_head($title, 'app-page studio-purpose-enabled');
    $nav = [
        ['Today', 'home', 'dashboard', url()],
        ['Your works', 'image', 'artworks', url('artworks')],
        ['Add a work', 'plus', 'artwork-new', url('artwork-new')],
        ['People', 'users', 'contacts', url('contacts')],
        ['Messages', 'mail', 'messages', url('contacts',['view'=>'messages'])],
        ['Private prices', 'tag', 'private-prices', url('private-prices')],
        ['Sales', 'receipt', 'sales', url('sales')],
        ['Payments', 'store', 'getting-paid', url('getting-paid')],
        ['Lookbooks', 'book', 'lookbooks', url('lookbooks')],
        ['View gallery', 'globe', 'storefront', url('gallery')],
        ['Website', 'browser', 'microsite', url('microsite', ['screen' => 'design'])],
    ];
    ?>
    <div class="app-shell studio-app-shell">
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand studio-sidebar-brand"><a class="studio-sidebar-logo" href="<?= h(url()) ?>" aria-label="Museum.Studio, Today"><b><em>MUSEUM</em>.STUDIO</b></a></div>
            <nav class="primary-nav" aria-label="Studio navigation">
                <?php foreach ($nav as [$label, $iconName, $key, $href]): ?>
                    <?php $active = $key === $activePage; ?>
                    <a href="<?= h($href) ?>" class="nav-item<?= $active ? ' is-active' : '' ?>"><?= icon($iconName) ?><span><?= h($label) ?></span></a>
                <?php endforeach; ?>
            </nav>
            <div class="sidebar-bottom">
                <a href="<?= h(drawer_current_url(['settings' => 1])) ?>" class="nav-item<?= drawer_open('settings') ? ' is-active' : '' ?>" data-drawer-open="settings"><?= icon('settings') ?><span>Settings</span></a>
                <a href="<?= h(url('recently-deleted')) ?>" class="nav-item<?= $activePage === 'recently-deleted' ? ' is-active' : '' ?>"><?= icon('trash') ?><span>Recently deleted</span></a>
                <a href="<?= h(studio_support_origin() . '/') ?>" target="_blank" rel="noopener noreferrer" class="nav-item<?= $activePage === 'support' ? ' is-active' : '' ?>"><?= icon('help') ?><span>Support</span></a>
                <div class="sidebar-rule"></div>
                <form method="post" action="<?= h(url('logout')) ?>"><?= csrf_field() ?><button class="nav-item nav-button" type="submit"><?= icon('logout') ?><span>Sign out</span></button></form>
                <nav class="sidebar-legal" aria-label="<?= h(t('opensource.nav_label', 'License')) ?>"><span>© 2026 <a href="https://unfunded.ai" target="_blank" rel="noopener">unfunded.ai</a></span><span><?= h(t('opensource.free', 'Free for artists')) ?> · <a href="https://unfunded.ai/license" target="_blank" rel="noopener"><?= h(t('opensource.license', 'License')) ?></a></span></nav>
            </div>
        </aside>
        <section class="workspace">
            <?= studio_status_notice_html() ?>
            <?php if ($showTopbar): ?><header class="topbar">
                <button class="mobile-menu" type="button" data-menu-toggle aria-label="Open navigation"><?= icon('menu') ?></button>
                <?php try{$headerSite=microsite_owner_site($user);echo microsite_header_controls($headerSite,$user);}catch(Throwable $e){error_log('Studio website header unavailable: '.get_class($e).': '.$e->getMessage());?><div class="global-studio-identity"><div class="studio-site-status is-unavailable"><span>Website status unavailable</span></div><p class="studio-name"><?=h($user['studio_name'])?></p></div><div class="global-topbar-actions"><span class="global-preview-button is-disabled" aria-disabled="true"><?=icon('eye')?><span>Preview unavailable</span></span></div><?php }?>
            </header><?php endif; ?>
            <main class="workspace-main<?= $mainClass !== '' ? ' ' . h($mainClass) : '' ?>"><?php render_flashes(); signup_sample_notice($user); ?>
    <?php
}

function render_app_end(): void
{
    ?>
            </main>
        </section>
    </div>
    <?php render_open_drawers(); ?>
    <?php
    // The approved phone design puts four destinations in a fixed bar at the
    // bottom, with Add raised as the primary action. The sidebar stays behind
    // the hamburger for everything less frequent. Desktop never sees this.
    $mobileRoute = (string) ($GLOBALS['studio_route_page'] ?? '');
    $mobileActive = $mobileRoute === 'artwork-new'
        ? 'artwork-new'
        : ($mobileRoute === 'recently-deleted' ? 'artworks' : (string) ($GLOBALS['studio_active_page'] ?? ''));
    $mobileNav = [
        ['Today', 'home', 'dashboard', url()],
        ['Sales', 'receipt', 'sales', url('sales')],
        ['Add', 'plus', 'artwork-new', url('artwork-new')],
        ['Lookbooks', 'book', 'lookbooks', url('lookbooks')],
    ];
    ?>
    <nav class="mobile-tabbar" aria-label="Main">
        <?php foreach ($mobileNav as [$label, $iconName, $key, $href]): ?>
            <?php $isOn = $key === $mobileActive; ?>
            <a href="<?= h($href) ?>" class="mobile-tab<?= $isOn ? ' is-active' : '' ?><?= $key === 'artwork-new' ? ' mobile-tab--add' : '' ?>"<?= $isOn ? ' aria-current="page"' : '' ?>><?= icon($iconName) ?><span><?= h($label) ?></span></a>
        <?php endforeach; ?>
    </nav>
    <div class="mobile-veil" data-menu-veil></div>
    <script src="<?= h(asset_url('assets/app.js')) ?>" defer></script>
    <script src="<?= h(asset_url('assets/artwork-ai.js')) ?>" defer></script>
    <script src="<?= h(asset_url('assets/studio-page-purpose.js')) ?>" defer></script>
    </body></html>
    <?php
}

function artwork_table(array $artworks): string
{
    $viewer = current_user();
    // The owner's verified product-film demo shows no "Sample artwork" label (display only, sample_content.php).
    $hideSampleMarks = $viewer !== null && function_exists('sample_marks_hidden') && sample_marks_hidden((int) $viewer['studio_id']);
    ob_start();
    ?><div class="artwork-table artwork-table--approved" role="table" aria-label="Your works">
        <div class="artwork-row artwork-row--head" role="row"><span></span><span></span><span>Work</span><span>Size</span><span class="col-money">Price</span><span class="col-money">You keep</span><span class="col-money">Shipping</span><span class="col-status">Status</span></div>
        <?php foreach ($artworks as $artwork): ?>
            <?php $dims=array_filter([decimal_display($artwork['height']),decimal_display($artwork['width']),decimal_display($artwork['depth'])]);$size=implode(' × ',$dims).' '.$artwork['dimension_unit'];$keep=artwork_keep_minor($artwork);
            /* Phone row (owner decision 14 Oct 2026): size and price under the title, as in the approved 390 design. */
            $phoneLine=implode(' · ',array_map(static fn(string $part):string=>'<span>'.h($part).'</span>',array_filter([$dims?trim($size):'',(int)$artwork['price_minor']>0?format_money((int)$artwork['price_minor'],(string)$artwork['currency_code']):'',!empty($artwork['is_sample'])&&!$hideSampleMarks?'Sample artwork':'']))); ?>
            <article class="artwork-row" role="row" draggable="true" data-work-row data-work-created="<?=h($artwork['created_at'])?>" data-work-id="<?=(int)$artwork['id']?>" data-work-search="<?=h(strtolower($artwork['title'].' '.$artwork['inventory_id'].' '.$artwork['medium_materials']))?>">
                <div class="artwork-drag" aria-hidden="true" title="Drag to reorder"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><circle cx="8" cy="6" r="1.6"/><circle cx="16" cy="6" r="1.6"/><circle cx="8" cy="12" r="1.6"/><circle cx="16" cy="12" r="1.6"/><circle cx="8" cy="18" r="1.6"/><circle cx="16" cy="18" r="1.6"/></svg></div>
                <div class="artwork-thumb"><?php $src=!empty($artwork['primary_image'])?public_versioned_image_url((string)$artwork['primary_image'],$artwork['updated_at']??''):''; if ($src !== ''): ?><img src="<?= h($src) ?>" alt=""><?php else: ?><?= icon('image') ?><?php endif; ?></div>
                <div class="artwork-name"><a href="<?= h(url('artwork', ['id' => (int) $artwork['id']])) ?>"><strong><?= h($artwork['title']) ?></strong></a><small><?= h($artwork['inventory_id']) ?><?= !empty($artwork['is_sample'])&&!$hideSampleMarks?' · Sample artwork':'' ?></small><?php if($phoneLine!==''):?><span class="artwork-phone-line"><?=$phoneLine?></span><?php endif?></div>
                <div><span class="table-label">Size and material</span><?=h($size)?><small><?=h($artwork['medium_materials'])?></small></div>
                <div class="col-money"><span class="table-label">List price</span><?= h(format_money((int) $artwork['price_minor'], (string) $artwork['currency_code'])) ?></div>
                <div class="col-money"><span class="table-label">You keep</span><?=h(format_money($keep,$artwork['currency_code']))?><small>after shipping</small></div>
                <div class="col-money"><span class="table-label">Shipping</span><?=(int)$artwork['shipping_cost_minor']>0?h(format_money((int)$artwork['shipping_cost_minor'],(string)$artwork['currency_code'])):'Not set'?></div>
                <div class="col-status"><span class="status-pill"><?= h($artwork['availability_status']==='reserved' ? 'Being held' : ucfirst(str_replace('_',' ',(string) $artwork['availability_status']))) ?></span><small><?= $artwork['public_site_visible']?'On website':'Private' ?></small></div>
            </article>
        <?php endforeach; ?>
    </div><?php
    return (string) ob_get_clean();
}

function category_icon(string $category): string
{
    return match ($category) {
        'Sculpture' => 'cube',
        'Photography' => 'camera',
        'Drawing' => 'pencil',
        'Collage' => 'layers',
        default => 'image',
    };
}

function icon(string $name): string
{
    $paths = [
        'home' => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v10h13V10"/><path d="M9.5 20v-6h5v6"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.5"/><path d="m4 17 5-5 4 4 2-2 5 5"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'receipt' => '<path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3Z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        // A price tag for Private prices, so it no longer shares the Sales receipt (15 October 2026).
        'tag' => '<path d="M3 4v7.6a1 1 0 0 0 .3.7l9.4 9.4a1 1 0 0 0 1.4 0l7.6-7.6a1 1 0 0 0 0-1.4L12.3 3.3a1 1 0 0 0-.7-.3H4a1 1 0 0 0-1 1Z"/><circle cx="7.5" cy="7.5" r="1.4"/>',
        // An open book for Lookbooks; the old closed book read as a chat bubble at menu size (15 October 2026).
        'book' => '<path d="M2.5 5.5C5 4.2 8.4 4.3 12 6.3c3.6-2 7-2.1 9.5-.8v13.2c-2.5-1.3-5.9-1.2-9.5.8-3.6-2-7-2.1-9.5-.8V5.5Z"/><path d="M12 6.3v13.2"/>',
        'help' => '<path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z"/>',
        'store' => '<path d="M3 9h18l-2-5H5L3 9Z"/><path d="M5 9v11h14V9M9 20v-6h6v6"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
        'browser' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M7 6.5h.01M10 6.5h.01M8 12h8M8 15h5"/>',
        'eye' => '<path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6S2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="2.75"/>',
        'truck' => '<path d="M3 6h11v10H3zM14 10h4l3 3v3h-7z"/><circle cx="7" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06A1.7 1.7 0 0 0 15 19.4a1.7 1.7 0 0 0-1 .6 1.7 1.7 0 0 0-.4 1.1V21H9.6v-.1A1.7 1.7 0 0 0 8.5 19.4a1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-.6-1 1.7 1.7 0 0 0-1.1-.4H3V9.6h.1A1.7 1.7 0 0 0 4.6 8.5a1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-.6 1.7 1.7 0 0 0 .4-1.1V3h4v.1A1.7 1.7 0 0 0 15.5 4.6a1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.4 9c.4.25.73.6.94 1 .14.31.2.65.2 1v1c0 .35-.06.69-.2 1-.21.4-.54.75-.94 1Z"/>',
        'logout' => '<path d="M10 17l5-5-5-5M15 12H3"/><path d="M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'upload' => '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 15v5h16v-5"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'trash' => '<path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"/>',
        'video' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m10 9 5 3-5 3V9Z"/>',
        'cube' => '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.7 7.5 4.2 7.5-4.2M12 12v9"/>',
        'camera' => '<path d="M4 7h3l1.5-2h7L17 7h3v12H4z"/><circle cx="12" cy="13" r="4"/>',
        'pencil' => '<path d="m4 20 4.5-1 10-10-3.5-3.5-10 10L4 20Z"/><path d="m13.5 7 3.5 3.5"/>',
        'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5M3 16l9 5 9-5"/>',
        // The reply writing toolbar (16 October 2026).
        'list' => '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r=".8"/><circle cx="4.5" cy="12" r=".8"/><circle cx="4.5" cy="18" r=".8"/>',
        'list-numbered' => '<path d="M10 6h10M10 12h10M10 18h10"/><path d="M4 4.5 5.5 4v4M4 8h3M3.8 11.2c.5-.6 2.7-.6 2.7.7 0 1-2.7 1.9-2.7 3.1h2.9"/>',
        'link' => '<path d="M10 14a4.5 4.5 0 0 0 6.4 0l3-3a4.5 4.5 0 0 0-6.4-6.4l-1 1"/><path d="M14 10a4.5 4.5 0 0 0-6.4 0l-3 3a4.5 4.5 0 0 0 6.4 6.4l1-1"/>',
    ];
    $path = $paths[$name] ?? $paths['home'];
    return '<svg class="icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
}
