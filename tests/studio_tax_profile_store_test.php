<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
function client_ip(): string { return '127.0.0.1'; }

require dirname(__DIR__) . '/public/app/platform.php';
require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';

function studio_tax_store_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Studio tax profile store test failed: {$message}\n");
    exit(1);
}

foreach (['studio_tax_load_profile','studio_tax_save_profile','studio_tax_set_registration','studio_tax_readiness'] as $function) {
    studio_tax_store_check(function_exists($function), "{$function} is missing");
}
foreach (['studio_tax_save_settings','studio_tax_home_registration_confirmed'] as $function) {
    studio_tax_store_check(function_exists($function), "{$function} is missing");
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE studios (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE studio_memberships (
    studio_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (studio_id,user_id),
    FOREIGN KEY (studio_id) REFERENCES studios(id), FOREIGN KEY (user_id) REFERENCES users(id)
)');
$pdo->exec('CREATE TABLE studio_payment_preferences (
    studio_id INTEGER PRIMARY KEY, active_connection_id INTEGER NULL, checkout_enabled INTEGER NOT NULL,
    row_version INTEGER NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (studio_id) REFERENCES studios(id)
)');
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT, studio_id INTEGER NULL, user_id INTEGER NULL,
    event_type TEXT NOT NULL, event_data TEXT NULL, entity_type TEXT NULL, entity_id INTEGER NULL,
    request_id TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL
)');
$pdo->exec("CREATE TABLE studio_tax_profiles (
    studio_id INTEGER PRIMARY KEY, legal_name TEXT NOT NULL, address_line1 TEXT NOT NULL,
    address_line2 TEXT NULL, city TEXT NOT NULL, state_code TEXT NOT NULL, postal_code TEXT NOT NULL,
    country_code TEXT NOT NULL DEFAULT 'US', address_fingerprint TEXT NOT NULL,
    verification_state TEXT NOT NULL DEFAULT 'unverified', verified_at TEXT NULL,
    verified_source TEXT NULL, verified_source_version TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    FOREIGN KEY (studio_id) REFERENCES studios(id)
)");
$pdo->exec("CREATE TABLE studio_tax_registrations (
    studio_id INTEGER NOT NULL, state_code TEXT NOT NULL, registration_state TEXT NOT NULL,
    registration_reference_last4 TEXT NULL, confirmed_by_user_id INTEGER NOT NULL,
    confirmed_at TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (studio_id,state_code),
    FOREIGN KEY (studio_id) REFERENCES studio_tax_profiles(studio_id),
    FOREIGN KEY (studio_id,confirmed_by_user_id) REFERENCES studio_memberships(studio_id,user_id)
)");

$pdo->exec('INSERT INTO users (id) VALUES (10),(20)');
$pdo->exec('INSERT INTO studios (id) VALUES (1),(2)');
$pdo->exec('INSERT INTO studio_memberships (studio_id,user_id) VALUES (1,10),(2,20)');
$pdo->exec("INSERT INTO studio_payment_preferences (studio_id,active_connection_id,checkout_enabled,row_version,updated_at)
    VALUES (1,91,1,4,'2026-09-01 18:00:00')");

$now = new DateTimeImmutable('2026-09-01 18:30:00', new DateTimeZone('UTC'));
$address = studio_tax_normalize_address_input([
    'legal_name' => 'Private Studio LLC',
    'address_line1' => '123 Main Street',
    'address_line2' => 'Suite 4',
    'city' => 'Los Angeles',
    'state_code' => 'CA',
    'postal_code' => '90012',
    'country_code' => 'US',
]);
$saved = studio_tax_save_profile($pdo, 1, $address, 10, $now);
studio_tax_store_check($saved['state_code'] === 'CA' && $saved['verification_state'] === 'unverified', 'a new private profile was not saved fail-closed');
$preference = $pdo->query('SELECT active_connection_id,checkout_enabled,row_version FROM studio_payment_preferences WHERE studio_id=1')->fetch();
studio_tax_store_check($preference['active_connection_id'] === null && (int) $preference['checkout_enabled'] === 0 && (int) $preference['row_version'] === 5, 'a new address did not disable checkout atomically');

$event = $pdo->query("SELECT event_type,event_data FROM audit_log WHERE event_type='studio_tax_profile.updated'")->fetch();
studio_tax_store_check(is_array($event), 'the private address change was not audited');
$eventText = (string) $event['event_data'];
foreach (['123 Main Street','Suite 4','Los Angeles','90012','Private Studio LLC'] as $privateText) {
    studio_tax_store_check(!str_contains($eventText, $privateText), "audit evidence exposed {$privateText}");
}
foreach (['old_state','new_state','old_fingerprint','new_fingerprint','readiness'] as $safeKey) {
    studio_tax_store_check(str_contains($eventText, $safeKey), "audit evidence omitted {$safeKey}");
}

$pdo->exec("UPDATE studio_tax_profiles SET verification_state='verified',verified_at='2026-09-01 18:31:00',
    verified_source='official-ca',verified_source_version='2026-Q3' WHERE studio_id=1");
$ready = studio_tax_readiness($pdo, 1, $now->modify('+2 minutes'));
studio_tax_store_check($ready === [
    'ready' => true,
    'reason_code' => 'ready',
    'seller_state' => 'CA',
    'verified_at' => '2026-09-01 18:31:00',
    'source_version' => '2026-Q3',
], 'verified seller evidence was not projected as ready');

$pdo->exec("UPDATE studio_payment_preferences SET active_connection_id=91,checkout_enabled=1 WHERE studio_id=1");
$same = studio_tax_save_profile($pdo, 1, $address, 10, $now->modify('+3 minutes'));
$samePreference = $pdo->query('SELECT active_connection_id,checkout_enabled FROM studio_payment_preferences WHERE studio_id=1')->fetch();
studio_tax_store_check($same['verification_state'] === 'verified' && (int) $samePreference['checkout_enabled'] === 1, 'an unchanged private address invalidated current evidence');

$movedAddress = array_replace($address, ['state_code' => 'NY', 'postal_code' => '10001']);
$moved = studio_tax_save_profile($pdo, 1, $movedAddress, 10, $now->modify('+4 minutes'));
$movedPreference = $pdo->query('SELECT active_connection_id,checkout_enabled FROM studio_payment_preferences WHERE studio_id=1')->fetch();
studio_tax_store_check(
    $moved['state_code'] === 'NY' && $moved['verification_state'] === 'unverified'
        && $moved['verified_at'] === null && $moved['verified_source'] === null && $moved['verified_source_version'] === null
        && $movedPreference['active_connection_id'] === null && (int) $movedPreference['checkout_enabled'] === 0,
    'a state change did not clear verification and disable checkout'
);

studio_tax_set_registration($pdo, 1, 'NY', true, 10, $now->modify('+5 minutes'));
studio_tax_set_registration($pdo, 1, 'NY', true, 10, $now->modify('+6 minutes'));
studio_tax_set_registration($pdo, 1, 'NY', false, 10, $now->modify('+7 minutes'));
$registration = $pdo->query("SELECT registration_state,confirmed_by_user_id FROM studio_tax_registrations WHERE studio_id=1 AND state_code='NY'")->fetch();
studio_tax_store_check(
    (int) $pdo->query('SELECT COUNT(*) FROM studio_tax_registrations')->fetchColumn() === 1
        && $registration['registration_state'] === 'removed' && (int) $registration['confirmed_by_user_id'] === 10,
    'registration replay duplicated rows or failed to preserve the explicit removed state'
);

$crossTenantBlocked = false;
try {
    studio_tax_set_registration($pdo, 1, 'CA', true, 20, $now->modify('+8 minutes'));
} catch (PDOException) {
    $crossTenantBlocked = true;
}
studio_tax_store_check($crossTenantBlocked, 'a member from another studio confirmed this studio tax registration');
studio_tax_store_check(studio_tax_load_profile($pdo, 2) === null, 'a profile lookup leaked another studio row');

$missing = studio_tax_readiness($pdo, 2, $now);
studio_tax_store_check($missing['ready'] === false && $missing['reason_code'] === 'business_address_needed', 'a missing profile did not fail closed');

$secondAddress = array_replace($address, [
    'legal_name' => 'Second Private Studio',
    'address_line1' => '55 North Street',
    'address_line2' => null,
    'city' => 'Seattle',
    'state_code' => 'WA',
    'postal_code' => '98101',
]);
$pdo->beginTransaction();
try {
    studio_tax_save_profile($pdo, 2, $secondAddress, 20, $now->modify('+9 minutes'));
    studio_tax_set_registration($pdo, 2, 'WA', true, 20, $now->modify('+9 minutes'));
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
studio_tax_store_check(
    studio_tax_load_profile($pdo, 2)['state_code'] === 'WA'
        && (int) $pdo->query("SELECT COUNT(*) FROM studio_tax_registrations WHERE studio_id=2 AND state_code='WA'")->fetchColumn() === 1,
    'the Settings transaction could not save the address and home-state registration together'
);

$pdo->exec('DELETE FROM studio_tax_registrations WHERE studio_id=2');
$pdo->exec('DELETE FROM studio_tax_profiles WHERE studio_id=2');
$atomicFailureBlocked = false;
$pdo->beginTransaction();
try {
    studio_tax_save_profile($pdo, 2, $secondAddress, 20, $now->modify('+10 minutes'));
    studio_tax_set_registration($pdo, 2, 'WA', true, 10, $now->modify('+10 minutes'));
    $pdo->commit();
} catch (PDOException) {
    $atomicFailureBlocked = true;
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
studio_tax_store_check(
    $atomicFailureBlocked && studio_tax_load_profile($pdo, 2) === null,
    'a failed registration left a partially saved private address'
);

$savedSettings = studio_tax_save_settings($pdo, [
    'id' => 20,
    'studio_id' => 2,
    'studio_role' => 'owner',
], $secondAddress + ['home_state_registered' => '1'], $now->modify('+11 minutes'));
studio_tax_store_check(
    $savedSettings['profile']['state_code'] === 'WA'
        && $savedSettings['home_registered'] === true
        && studio_tax_home_registration_confirmed($pdo, 2, 'WA') === true,
    'the Settings save did not persist the address and default home-state registration together'
);
$ownerOnly = false;
try {
    studio_tax_save_settings($pdo, ['id'=>20,'studio_id'=>2,'studio_role'=>'viewer'], $secondAddress, $now->modify('+12 minutes'));
} catch (InvalidArgumentException) {
    $ownerOnly = true;
}
studio_tax_store_check($ownerOnly, 'a non-owner was allowed to change the Studio tax location');

fwrite(STDOUT, "PASS: Studio tax profiles save atomically, disable checkout on change, retain no private audit data, and enforce tenant registrations.\n");
