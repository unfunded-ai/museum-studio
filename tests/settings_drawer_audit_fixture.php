<?php

declare(strict_types=1);

// Local-only harness that renders every approved Settings drawer section so the
// drawer can be photographed and measured without a database or a live login.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
define('STUDIO_OPS', true);
session_name('settings_drawer_audit');
session_start();

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field_help(string $text, string $label = 'What this means'): string
{
    return '<span class="help-dot" title="' . h($text) . '" data-help-label="' . h($label) . '">?</span>';
}

function icon(string $name): string
{
    return '<span class="icon icon-' . h($name) . '" aria-hidden="true"></span>';
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="audit">';
}

function flash(): string
{
    return '';
}

function asset_url(string $path): string
{
    return '/public/' . ltrim($path, '/');
}

function is_https(): bool
{
    return true;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function url(string $route, array $params = []): string
{
    $query = $params === [] ? '' : '?' . http_build_query($params);
    return '/' . $route . $query;
}

function drawer_current_url(): string
{
    return '/dashboard';
}

function drawer_return_current(): string
{
    return 'dashboard';
}

function public_studio_link(string $route = '', array $params = []): string
{
    return 'https://studio.example.com/g/john-smith-studio';
}

function mail_notification_preferences_summary(int $studioId = 0): string
{
    return 'Sale and inquiry emails are sent when the corresponding option is on.';
}

function studio_subscription_trial_summary(int $studioId = 0): array
{
    return [
        'plan' => 'Monthly',
        'status' => 'trial',
        'label' => 'Trial',
        'note' => 'Development account. No card is held.',
        'days_left' => 7,
        'renews_on' => null,
        'price' => '$29',
    ];
}

$GLOBALS['audit_settings'] = [
    'public_artist_name' => 'John Smith',
    'studio_email' => 'artist@example.com',
    'measurement_unit' => 'in',
    'date_format' => 'MM/DD/YYYY',
    'number_format' => '1,234.56',
    'tax_number' => '',
    'tax_jurisdiction' => '',
    'shipping_mode' => 'Ask me for a quote',
    'shipping_included' => false,
];

// Settings, Selling: card=paypal shows the Required state a card company brings.
if (in_array($_GET['card'] ?? '', ['paypal'], true)) {
    $GLOBALS['audit_settings']['payment_provider'] = 'PayPal';
    $GLOBALS['audit_settings']['payment_provider_choice_v2_answered'] = true;
}
if (($_GET['shipping'] ?? '') === 'included') {
    $GLOBALS['audit_settings']['shipping_mode'] = 'Included in the price';
    $GLOBALS['audit_settings']['shipping_answered'] = true;
}

function studio_setting(int $studioId, string $key, mixed $default = ''): mixed
{
    return $GLOBALS['audit_settings'][$key] ?? $default;
}

function save_studio_setting(PDO $pdo, int $studioId, string $key, mixed $value): void
{
    $GLOBALS['audit_settings'][$key] = $value;
}

function audit_event(): void
{
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE inventory_sequences (studio_id INTEGER PRIMARY KEY, last_value INTEGER DEFAULT 0, updated_at TEXT)');
        $pdo->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY, legal_name TEXT, address_line1 TEXT, address_line2 TEXT, city TEXT, state_code TEXT, postal_code TEXT, country_code TEXT, address_fingerprint TEXT, verification_state TEXT, verified_at TEXT, verified_source TEXT, verified_source_version TEXT, created_at TEXT, updated_at TEXT, declared_rate_millionths INTEGER, declared_rate_set_at TEXT, declared_rate_set_by_user_id INTEGER)');
        $pdo->exec('CREATE TABLE studio_tax_registrations (id INTEGER PRIMARY KEY AUTOINCREMENT, studio_id INTEGER, state_code TEXT, registration_state TEXT, registration_reference_last4 TEXT, declared_rate_millionths INTEGER, declared_rate_set_at TEXT, declared_rate_set_by_user_id INTEGER)');
        if (($_GET['seed'] ?? '') === 'dk') {
            $pdo->exec("INSERT INTO studio_tax_profiles (studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,address_fingerprint,verification_state,created_at,updated_at,declared_rate_millionths,declared_rate_set_at) VALUES (1,'Eli Navarro Studio','Boulevarden 1',NULL,'Odense','','5000','DK','seed','unverified','2026-10-13 00:00:00','2026-10-13 00:00:00',250000,'2026-10-13 00:00:00')");
        } elseif (($_GET['seed'] ?? '') !== '') {
            $pdo->exec("INSERT INTO studio_tax_profiles (studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,address_fingerprint,verification_state,created_at,updated_at) VALUES (1,'Alex Rowan Studio','123 Main Street','Suite 4','Los Angeles','CA','90012','US','seed','verified','2026-09-05 00:00:00','2026-09-05 00:00:00')");
            $rate = ($_GET['seed'] === 'saved') ? '82500' : 'NULL';
            $pdo->exec("INSERT INTO studio_tax_registrations (studio_id,state_code,registration_state,registration_reference_last4,declared_rate_millionths) VALUES (1,'CA','confirmed','1234',{$rate})");
        }
    }
    return $pdo;
}

require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';
require dirname(__DIR__) . '/public/app/settings_approved.php';

$sections = approved_setting_sections();
$section = approved_setting_section((string) ($_GET['section'] ?? 'profile'));
if (!isset($sections[$section])) {
    $section = (string) array_key_first($sections);
}

$user = [
    'id' => 1,
    'studio_id' => 1,
    'email' => 'artist@example.com',
    'display_name' => 'John',
    'studio_name' => 'John Smith Studio',
    'country_code' => preg_match('/^[A-Z]{2}$/', (string) ($_GET['country'] ?? '')) ? (string) $_GET['country'] : 'US',
    'currency_code' => preg_match('/^[A-Z]{3}$/', (string) ($_GET['currency'] ?? '')) ? (string) $_GET['currency'] : 'USD',
    'role' => 'owner',
    'status' => 'active',
];

ob_start();
render_settings_drawer($user, $section);
$drawer = (string) ob_get_clean();
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Settings drawer audit fixture</title><link rel="icon" href="data:,">
<link rel="stylesheet" href="/public/assets/app.css">
<link rel="stylesheet" href="/public/assets/mobile.css">
<style>body{margin:0;background:#e9e5df;min-height:100vh}</style>
</head><body><main><?= $drawer ?></main></body></html>


