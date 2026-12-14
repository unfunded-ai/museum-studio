<?php

declare(strict_types=1);

// A Danish artist saves Settings, Selling through the real Settings handler:
// the address follows the Selling country, the rate is kept, and no US
// registration is created. (Regional and Sales tax
// became Selling by owner decision, 13 Oct 2026.)

define('STUDIO_OPS', true);
final class IntlTaxRedirectCapture extends RuntimeException {}

$GLOBALS['intl_tax_flashes'] = [];
$GLOBALS['intl_tax_settings'] = [];
function db(): PDO { return $GLOBALS['intl_tax_pdo']; }
function verify_csrf(): void {}
function flash(string $type, string $message): void { $GLOBALS['intl_tax_flashes'][] = [$type, $message]; }
function audit_event(string $type, ?int $userId, ?int $studioId, array $data = []): void {}
function redirect(string $location): never { throw new IntlTaxRedirectCapture($location); }
function url(string $page = 'dashboard', array $params = []): string { return $page . '?' . http_build_query($params); }
function client_ip(): string { return '127.0.0.1'; }
function save_studio_setting(PDO $pdo, int $studioId, string $key, mixed $value): void { $GLOBALS['intl_tax_settings'][$key] = $value; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $GLOBALS['intl_tax_settings'][$key] ?? $default; }
function insert_activity_event(PDO $pdo, string $type, ?int $userId, ?int $studioId, array $data = [], ?string $entityType = null, ?int $entityId = null): void
{
    $pdo->prepare('INSERT INTO audit_log (studio_id,user_id,event_type,event_data,created_at) VALUES (?,?,?,?,?)')
        ->execute([$studioId, $userId, $type, json_encode($data, JSON_THROW_ON_ERROR), '2026-10-13 19:00:00']);
}

require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';
require dirname(__DIR__) . '/public/app/settings_approved.php';

function intl_wiring_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "International tax Settings wiring failed: {$message}\n");
    exit(1);
}

function intl_wiring_post(array $user, array $post): void
{
    $_POST = $post;
    try { handle_approved_settings($user); } catch (IntlTaxRedirectCapture) {}
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY,display_name TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studios (id INTEGER PRIMARY KEY,name TEXT,country_code TEXT,currency_code TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studio_memberships (studio_id INTEGER,user_id INTEGER,status TEXT,PRIMARY KEY(studio_id,user_id))');
$pdo->exec('CREATE TABLE studio_payment_preferences (studio_id INTEGER PRIMARY KEY,active_connection_id INTEGER NULL,checkout_enabled INTEGER,currency_code TEXT,row_version INTEGER,updated_at TEXT)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT,studio_id INTEGER,user_id INTEGER,event_type TEXT,event_data TEXT,created_at TEXT)');
$pdo->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY,legal_name TEXT,address_line1 TEXT,address_line2 TEXT,city TEXT,state_code TEXT,postal_code TEXT,country_code TEXT,address_fingerprint TEXT,verification_state TEXT,verified_at TEXT,verified_source TEXT,verified_source_version TEXT,declared_rate_millionths INTEGER NULL,declared_rate_set_at TEXT NULL,declared_rate_set_by_user_id INTEGER NULL,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studio_tax_registrations (studio_id INTEGER,state_code TEXT,registration_state TEXT,registration_reference_last4 TEXT,declared_rate_millionths INTEGER NULL,declared_rate_set_at TEXT NULL,declared_rate_set_by_user_id INTEGER NULL,confirmed_by_user_id INTEGER,confirmed_at TEXT,updated_at TEXT,PRIMARY KEY(studio_id,state_code))');
$pdo->exec("INSERT INTO users VALUES (10,'Owner','2026-10-13 18:00:00')");
$pdo->exec("INSERT INTO studios VALUES (1,'Studio','DK','DKK','2026-10-13 18:00:00')");
$pdo->exec("INSERT INTO studio_memberships VALUES (1,10,'active')");
$pdo->exec("INSERT INTO studio_payment_preferences VALUES (1,77,1,'DKK',3,'2026-10-13 18:00:00')");
$GLOBALS['intl_tax_pdo'] = $pdo;
$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$user = ['id' => 10, 'studio_id' => 1, 'studio_role' => 'owner', 'country_code' => 'DK', 'currency_code' => 'DKK'];

$base = ['section' => 'selling', 'return' => 'getting-paid', 'country_code' => 'DK', 'currency_code' => 'DKK', 'number_format' => '4.500,00', 'secondary_currency_code' => ''];

// Nothing typed in the address yet: country and currency save, nothing is refused.
intl_wiring_post($user, $base + ['legal_name' => '', 'address_line1' => '', 'city' => '', 'postal_code' => '', 'declared_tax_rate' => '25']);
intl_wiring_check(end($GLOBALS['intl_tax_flashes']) === ['success', 'Selling settings saved.'], 'an empty address must not block saving the rest of Selling');
intl_wiring_check((int) $pdo->query('SELECT COUNT(*) FROM studio_tax_profiles')->fetchColumn() === 0, 'an empty address created a tax profile');

// The address follows the Selling country even if the page sent a US state.
intl_wiring_post($user, $base + [
    'legal_name' => 'Studio Rowan ApS', 'address_line1' => 'Boulevarden 1', 'address_line2' => '',
    'city' => 'Odense', 'state_code' => 'CA', 'postal_code' => '5000', 'home_state_registered' => '1', 'declared_tax_rate' => '25,5', 'tax_label' => 'Moms',
]);
intl_wiring_check(end($GLOBALS['intl_tax_flashes']) === ['success', 'Selling settings saved.'], 'a Danish artist could not save Selling');
$profile = $pdo->query('SELECT country_code,state_code,postal_code,declared_rate_millionths FROM studio_tax_profiles WHERE studio_id=1')->fetch();
intl_wiring_check($profile === ['country_code' => 'DK', 'state_code' => '', 'postal_code' => '5000', 'declared_rate_millionths' => 255000], 'the Danish address and the rate 25,5 were not stored together');
intl_wiring_check((int) $pdo->query('SELECT COUNT(*) FROM studio_tax_registrations')->fetchColumn() === 0, 'a US registration was created for a Danish studio');
intl_wiring_check(($GLOBALS['intl_tax_settings']['tax_label'] ?? null) === 'Moms', 'the word on invoices was not saved');
intl_wiring_check(($GLOBALS['intl_tax_settings']['number_format'] ?? null) === '4.500,00', 'the Danish number style was not saved');

// A wrong rate is refused with a plain message and the stored rate stays.
intl_wiring_post($user, $base + ['legal_name' => 'Studio Rowan ApS', 'address_line1' => 'Boulevarden 1', 'city' => 'Odense', 'postal_code' => '5000', 'declared_tax_rate' => '45']);
intl_wiring_check(end($GLOBALS['intl_tax_flashes']) === ['error', 'Enter a rate between 0% and 30%.'], 'an impossible rate was not refused plainly');
intl_wiring_check((int) $pdo->query('SELECT declared_rate_millionths FROM studio_tax_profiles WHERE studio_id=1')->fetchColumn() === 255000, 'a refused rate changed the stored rate');
intl_wiring_check((string) $pdo->query('SELECT address_line1 FROM studio_tax_profiles WHERE studio_id=1')->fetchColumn() === 'Boulevarden 1', 'a refused rate disturbed the address');

// No shipping answer yet: Selling is not finished, so the Buy button stays locked.
intl_wiring_check(studio_selling_status($pdo, 1, 'DK') === ['address' => true, 'tax' => true, 'shipping' => false, 'complete' => false], 'Selling must stay unfinished until shipping is answered');
intl_wiring_post($user, $base + ['legal_name' => 'Studio Rowan ApS', 'address_line1' => 'Boulevarden 1', 'city' => 'Odense', 'postal_code' => '5000', 'declared_tax_rate' => '25,5', 'selling_shipping' => 'included']);
intl_wiring_check(studio_selling_status($pdo, 1, 'DK')['complete'] === true, 'a complete Danish Selling form must unlock the Buy button');
intl_wiring_check(($GLOBALS['intl_tax_settings']['shipping_mode'] ?? null) === 'Included in the price' && ($GLOBALS['intl_tax_settings']['shipping_included'] ?? null) === true, 'Free shipping was not saved as included in the price');

// The local word for the tax: Moms for a Dane, a neutral name where none is listed.
intl_wiring_check(studio_selling_tax_word('DK') === 'Moms' && studio_selling_tax_word('DE') === 'MwSt.' && studio_selling_tax_word('KE') === 'VAT or sales tax', 'the local tax word list is wrong');
intl_wiring_check(studio_selling_country_defaults('DK') === ['currency' => 'DKK', 'numbers' => '4.500,00'] && studio_selling_country_defaults('FR')['currency'] === 'EUR', 'country defaults are wrong');

fwrite(STDOUT, "PASS: a Danish artist saves the address, the rate and the shipping answer under Settings, Selling through the real Settings handler, with no US registration.\n");
