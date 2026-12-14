<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
final class StudioTaxRedirectCapture extends RuntimeException {}

$GLOBALS['studio_tax_test_flashes'] = [];
$GLOBALS['studio_tax_test_audits'] = [];
function db(): PDO { return $GLOBALS['studio_tax_test_pdo']; }
function verify_csrf(): void {}
function flash(string $type, string $message): void { $GLOBALS['studio_tax_test_flashes'][] = [$type, $message]; }
function audit_event(string $type, ?int $userId, ?int $studioId, array $data = []): void { $GLOBALS['studio_tax_test_audits'][] = [$type,$userId,$studioId,$data]; }
function redirect(string $location): never { throw new StudioTaxRedirectCapture($location); }
function url(string $page = 'dashboard', array $params = []): string { return $page . '?' . http_build_query($params); }
function client_ip(): string { return '127.0.0.1'; }
$GLOBALS['studio_tax_test_settings'] = [];
function save_studio_setting(PDO $pdo, int $studioId, string $key, mixed $value): void { $GLOBALS['studio_tax_test_settings'][$key] = $value; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $GLOBALS['studio_tax_test_settings'][$key] ?? $default; }
function insert_activity_event(PDO $pdo, string $type, ?int $userId, ?int $studioId, array $data = [], ?string $entityType = null, ?int $entityId = null): void
{
    $statement = $pdo->prepare('INSERT INTO audit_log (studio_id,user_id,event_type,event_data,created_at) VALUES (:studio,:user,:type,:data,:created)');
    $statement->execute(['studio'=>$studioId,'user'=>$userId,'type'=>$type,'data'=>json_encode($data, JSON_THROW_ON_ERROR),'created'=>'2026-09-01 19:00:00']);
}

require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';
require dirname(__DIR__) . '/public/app/settings_approved.php';

function studio_tax_wiring_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Studio tax Settings wiring test failed: {$message}\n");
    exit(1);
}

$sections = approved_setting_sections();
// Regional and Sales tax became Settings, Selling (owner decision, 13 Oct 2026).
studio_tax_wiring_check(($sections['selling'] ?? null) === 'Selling' && !isset($sections['tax']) && !isset($sections['regional']), 'the approved Settings drawer has no Selling section');
studio_tax_wiring_check(approved_setting_section('tax') === 'selling' && approved_setting_section('regional') === 'selling', 'old Sales tax and Regional links must land on Selling');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY,display_name TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studios (id INTEGER PRIMARY KEY,name TEXT,country_code TEXT,currency_code TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studio_memberships (studio_id INTEGER,user_id INTEGER,status TEXT,PRIMARY KEY(studio_id,user_id))');
$pdo->exec('CREATE TABLE studio_payment_preferences (studio_id INTEGER PRIMARY KEY,active_connection_id INTEGER NULL,checkout_enabled INTEGER,currency_code TEXT,row_version INTEGER,updated_at TEXT)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT,studio_id INTEGER,user_id INTEGER,event_type TEXT,event_data TEXT,created_at TEXT)');
$pdo->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY,legal_name TEXT,address_line1 TEXT,address_line2 TEXT,city TEXT,state_code TEXT,postal_code TEXT,country_code TEXT,address_fingerprint TEXT,verification_state TEXT,verified_at TEXT,verified_source TEXT,verified_source_version TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE studio_tax_registrations (studio_id INTEGER,state_code TEXT,registration_state TEXT,registration_reference_last4 TEXT,declared_rate_millionths INTEGER NULL,declared_rate_set_at TEXT NULL,declared_rate_set_by_user_id INTEGER NULL,confirmed_by_user_id INTEGER,confirmed_at TEXT,updated_at TEXT,PRIMARY KEY(studio_id,state_code),FOREIGN KEY(studio_id,confirmed_by_user_id) REFERENCES studio_memberships(studio_id,user_id))');
$pdo->exec("INSERT INTO users VALUES (10,'Owner','2026-09-01 18:00:00')");
$pdo->exec("INSERT INTO studios VALUES (1,'Studio','US','USD','2026-09-01 18:00:00')");
$pdo->exec("INSERT INTO studio_memberships VALUES (1,10,'active')");
$pdo->exec("INSERT INTO studio_payment_preferences VALUES (1,77,1,'USD',3,'2026-09-01 18:00:00')");
$GLOBALS['studio_tax_test_pdo'] = $pdo;
$user = ['id'=>10,'studio_id'=>1,'studio_role'=>'owner','country_code'=>'US','currency_code'=>'USD'];

$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
// Settings, Selling saves the business address. In the United States there is
// nothing to fill in for tax: the home state is registered from the address.
$sellingPost = [
    'section' => 'selling',
    'return' => 'getting-paid',
    'country_code' => 'US',
    'currency_code' => 'USD',
    'number_format' => '4,500.00',
    'secondary_currency_code' => '',
    'legal_name' => 'Private Studio LLC',
    'address_line1' => '123 Main Street',
    'address_line2' => '',
    'city' => 'Los Angeles',
    'state_code' => 'CA',
    'postal_code' => '90012',
    'declared_tax_rate' => '8.25',
    'selling_shipping' => 'buyer',
];
$_POST = $sellingPost;
try { handle_approved_settings($user); } catch (StudioTaxRedirectCapture $redirect) {
    studio_tax_wiring_check(str_starts_with($redirect->getMessage(), 'getting-paid?'), 'the Selling save did not return to the originating page');
}
$profile = $pdo->query('SELECT legal_name,state_code,verification_state FROM studio_tax_profiles WHERE studio_id=1')->fetch();
studio_tax_wiring_check(is_array($profile) && $profile['legal_name'] === 'Private Studio LLC' && $profile['state_code'] === 'CA' && $profile['verification_state'] === 'unverified', 'the approved Settings POST did not save the private structured profile');
studio_tax_wiring_check((int)$pdo->query("SELECT COUNT(*) FROM studio_tax_registrations WHERE studio_id=1 AND state_code='CA' AND registration_state='confirmed'")->fetchColumn()===1, 'the home-state registration was not saved from the address');
studio_tax_wiring_check($pdo->query("SELECT declared_rate_millionths FROM studio_tax_registrations WHERE studio_id=1 AND state_code='CA'")->fetchColumn()===null, 'a US studio must never get a typed percentage');
studio_tax_wiring_check((int)$pdo->query('SELECT checkout_enabled FROM studio_payment_preferences WHERE studio_id=1')->fetchColumn()===0, 'the new tax location did not disable checkout');
studio_tax_wiring_check(end($GLOBALS['studio_tax_test_flashes']) === ['success','Selling settings saved.'], 'the owner did not receive a plain success message');
studio_tax_wiring_check(($GLOBALS['studio_tax_test_settings']['shipping_mode'] ?? null) === 'Worked out per order' && ($GLOBALS['studio_tax_test_settings']['shipping_answered'] ?? null) === true && ($GLOBALS['studio_tax_test_settings']['shipping_included'] ?? null) === false, 'Buyer pays shipping was not saved as the one shipping answer');
studio_tax_wiring_check(($GLOBALS['studio_tax_test_settings']['invoice_seller_name'] ?? null) === 'Private Studio LLC', 'the business name is not the name printed on invoices');
studio_tax_wiring_check(studio_selling_status($pdo, 1, 'US')['complete'] === true, 'a complete US Selling form must unlock the Buy button');

// An invalid address never partially overwrites the saved one.
$_POST = array_replace($sellingPost, ['city'=>'', 'address_line1'=>'999 Changed Street']);
try { handle_approved_settings($user); } catch (StudioTaxRedirectCapture) {}
studio_tax_wiring_check((string)$pdo->query('SELECT address_line1 FROM studio_tax_profiles WHERE studio_id=1')->fetchColumn()==='123 Main Street', 'an invalid Settings submission partially overwrote the profile');
studio_tax_wiring_check(($_SESSION['studio_tax_form_draft']['address_line1']??null)==='999 Changed Street', 'an invalid Settings submission did not retain the entered values for correction');
studio_tax_wiring_check(end($GLOBALS['studio_tax_test_flashes'])[0] === 'error', 'an invalid Settings submission did not show an error');

fwrite(STDOUT, "PASS: Settings, Selling saves one private tax profile and the home-state registration atomically, disables checkout on a new location, saves the shipping answer, and retains invalid input safely.\n");
