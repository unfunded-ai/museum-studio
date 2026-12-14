<?php

declare(strict_types=1);

// Invoices, receipts and certificates print the business address saved under
// Settings, Selling; a studio without one keeps its Studio address, which is
// the return address for shipping (owner decision, 14 October 2026).

define('STUDIO_OPS', true);
$root = dirname(__DIR__);
$GLOBALS['address_settings'] = [];
$GLOBALS['address_pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { return $GLOBALS['address_pdo']; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $GLOBALS['address_settings'][$studioId][$key] ?? $default; }
function address_check(bool $ok, string $message): void
{
    if ($ok) return;
    fwrite(STDERR, "Invoice address contract failed: {$message}\n");
    exit(1);
}

require $root . '/public/app/studio_tax_profile.php';
require $root . '/public/app/documents.php';

db()->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY,legal_name TEXT,address_line1 TEXT,address_line2 TEXT,city TEXT,state_code TEXT,postal_code TEXT,country_code TEXT,address_fingerprint TEXT,verification_state TEXT,verified_at TEXT,verified_source TEXT,verified_source_version TEXT,created_at TEXT,updated_at TEXT,declared_rate_millionths INTEGER,declared_rate_set_at TEXT,declared_rate_set_by_user_id INTEGER)');
$GLOBALS['address_settings'] = [
    1 => ['studio_address' => '12 Return Lane', 'studio_city' => 'Pasadena', 'studio_region' => 'CA', 'studio_postal' => '91101'],
    2 => ['studio_address' => '12 Return Lane', 'studio_city' => 'Pasadena', 'studio_region' => 'CA', 'studio_postal' => '91101'],
    3 => ['studio_address' => 'Studio side door'],
];
db()->exec("INSERT INTO studio_tax_profiles (studio_id,address_line1,address_line2,city,state_code,postal_code,country_code) VALUES (1,'100 Sample Street','Ste 200','Los Angeles','CA','90012','US')");
db()->exec("INSERT INTO studio_tax_profiles (studio_id,address_line1,address_line2,city,state_code,postal_code,country_code) VALUES (3,'Boulevarden 1','','Odense','','5000','DK')");

address_check(document_business_address_lines(1) === ['100 Sample Street', 'Ste 200', 'Los Angeles, CA, 90012', 'United States'], 'a saved Selling business address must print on paperwork');
address_check(document_business_address_lines(2) === ['12 Return Lane', 'Pasadena, CA, 91101'], 'without a Selling address the Studio address must still print');
address_check(document_business_address_lines(3) === ['Boulevarden 1', 'Odense, 5000', 'Denmark'], 'a Danish business address must print with its country');
$settings = (string) file_get_contents($root . '/public/app/settings_approved.php');
address_check(str_contains($settings, 'The return address on shipping paperwork. Invoices and receipts print your business address from Settings, Selling once it is filled in. Certificates print your city and website, never this address.'), 'the Studio address help must say it is the shipping return address, and what a certificate prints');
address_check(str_contains((string) file_get_contents($root . '/public/app/selling_settings.php'), 'Printed on your invoices. Never shown on your website.'), 'the Selling business address must still say it prints on invoices');

fwrite(STDOUT, "PASS: invoices and receipts print the Selling business address, falling back to the Studio address.\n");
