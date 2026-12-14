<?php

declare(strict_types=1);

// Artists outside the United States type their own tax or VAT rate once.
// Covers the address, the rate, readiness, the checkout quote, the Settings
// cards and the PayPal payment amounts, and proves the US path is unchanged.

define('STUDIO_OPS', true);
function client_ip(): string { return '127.0.0.1'; }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['page' => $page] + $params); }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function field_help(string $text, string $label = 'What this means'): string { return '<span data-help-label="' . h($label) . '" data-help="' . h($text) . '">?</span>'; }

$root = dirname(__DIR__);
require $root . '/public/app/platform.php';
require $root . '/public/app/studio_tax_profile.php';
require $root . '/public/app/studio_tax_settings.php';
require $root . '/public/app/tax/government_tax_engine.php';
require $root . '/public/app/payment_providers/provider.php';
require $root . '/public/app/payment_http.php';
require $root . '/public/app/payment_providers/paypal.php';

function intl_tax_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "International tax contract failed: {$message}\n");
    exit(1);
}

function intl_tax_rejects(callable $call): bool
{
    try {
        $call();
    } catch (InvalidArgumentException|GovernmentTaxQuoteException) {
        return true;
    }
    return false;
}

// 1. Address: a Danish address saves without a state; a US state abroad is refused.
$danish = studio_tax_normalize_address_input([
    'legal_name' => 'Studio Rowan ApS', 'address_line1' => 'Boulevarden 1', 'address_line2' => '',
    'city' => 'Odense', 'state_code' => '', 'postal_code' => '5000', 'country_code' => 'dk',
]);
studio_tax_validate_address_input($danish);
intl_tax_check($danish['country_code'] === 'DK' && $danish['state_code'] === '', 'a Danish address did not normalize');
studio_tax_validate_address_input(array_replace($danish, ['postal_code' => '']));
studio_tax_validate_address_input(array_replace($danish, ['country_code' => 'GB', 'postal_code' => 'SW1A 1AA']));
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($danish, ['country_code' => 'CA', 'state_code' => 'CA']))), 'a Canadian address with a US state was accepted');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($danish, ['country_code' => 'DNK']))), 'a three-letter country was accepted');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($danish, ['postal_code' => '5000<script>']))), 'an invalid postal code was accepted');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($danish, ['city' => '']))), 'a Danish address without a city was accepted');
$american = studio_tax_normalize_address_input(['legal_name' => 'LA Studio', 'address_line1' => '1 Main St', 'city' => 'Los Angeles', 'state_code' => 'CA', 'postal_code' => '90012', 'country_code' => 'US']);
studio_tax_validate_address_input($american);
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($american, ['state_code' => '']))), 'a US address without a state was accepted');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_validate_address_input(array_replace($american, ['postal_code' => '9001']))), 'a short US ZIP was accepted');
intl_tax_check(studio_country_names()['DK'] === 'Denmark' && count(studio_country_names()) > 240, 'the country list is incomplete');

// 2. Rate entry: comma or point, 0 allowed, blank clears, capped at 30%.
intl_tax_check(studio_tax_parse_international_rate('25') === 250000, '25 did not parse');
intl_tax_check(studio_tax_parse_international_rate('25,5') === 255000, '25,5 with a comma did not parse');
intl_tax_check(studio_tax_parse_international_rate(' 12.5 % ') === 125000, '12.5 % did not parse');
intl_tax_check(studio_tax_parse_international_rate('0') === 0, '0 was not allowed');
intl_tax_check(studio_tax_parse_international_rate('') === null, 'blank did not clear the rate');
foreach (['31', '-5', 'abc', '25,55555', '100'] as $bad) {
    intl_tax_check(intl_tax_rejects(fn () => studio_tax_parse_international_rate($bad)), "{$bad} was accepted as a rate");
}
foreach (['75', '12.5', '8,25'] as $usBad) {
    intl_tax_check(intl_tax_rejects(fn () => studio_tax_parse_declared_rate($usBad)), "the US rate parser changed and accepted {$usBad}");
}

// 3. Saving and readiness.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE studios (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE studio_memberships (studio_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (studio_id,user_id))');
$pdo->exec('CREATE TABLE studio_payment_preferences (studio_id INTEGER PRIMARY KEY, active_connection_id INTEGER NULL, checkout_enabled INTEGER NOT NULL, row_version INTEGER NOT NULL, updated_at TEXT NOT NULL)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, studio_id INTEGER NULL, user_id INTEGER NULL, event_type TEXT NOT NULL, event_data TEXT NULL, entity_type TEXT NULL, entity_id INTEGER NULL, request_id TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL)');
$pdo->exec("CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY, legal_name TEXT NOT NULL, address_line1 TEXT NOT NULL, address_line2 TEXT NULL, city TEXT NOT NULL, state_code TEXT NOT NULL, postal_code TEXT NOT NULL, country_code TEXT NOT NULL DEFAULT 'US', address_fingerprint TEXT NOT NULL, verification_state TEXT NOT NULL DEFAULT 'unverified', verified_at TEXT NULL, verified_source TEXT NULL, verified_source_version TEXT NULL, declared_rate_millionths INTEGER NULL, declared_rate_set_at TEXT NULL, declared_rate_set_by_user_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
$pdo->exec('CREATE TABLE studio_tax_registrations (studio_id INTEGER NOT NULL, state_code TEXT NOT NULL, registration_state TEXT NOT NULL, registration_reference_last4 TEXT NULL, declared_rate_millionths INTEGER NULL, declared_rate_set_at TEXT NULL, declared_rate_set_by_user_id INTEGER NULL, confirmed_by_user_id INTEGER NOT NULL, confirmed_at TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (studio_id,state_code))');
$pdo->exec('INSERT INTO users (id) VALUES (10),(20)');
$pdo->exec('INSERT INTO studios (id) VALUES (1),(2)');
$pdo->exec('INSERT INTO studio_memberships (studio_id,user_id) VALUES (1,10),(2,20)');
$pdo->exec("INSERT INTO studio_payment_preferences VALUES (1,91,1,4,'2026-10-13 18:00:00')");
$owner = ['id' => 10, 'studio_id' => 1, 'studio_role' => 'owner'];
$now = new DateTimeImmutable('2026-10-13 19:00:00', new DateTimeZone('UTC'));

$saved = studio_tax_save_settings($pdo, $owner, $danish, $now);
intl_tax_check($saved['profile']['country_code'] === 'DK' && $saved['profile']['state_code'] === '', 'the Danish address was not stored');
intl_tax_check($saved['readiness'] === ['ready' => false, 'reason_code' => 'declared_tax_rate_needed', 'seller_state' => null, 'verified_at' => null, 'source_version' => null], 'a Danish studio without a rate was not held back');
intl_tax_check((int) $pdo->query('SELECT COUNT(*) FROM studio_tax_registrations')->fetchColumn() === 0, 'a US state registration was created for a Danish studio');
intl_tax_check((int) $pdo->query('SELECT checkout_enabled FROM studio_payment_preferences WHERE studio_id=1')->fetchColumn() === 0, 'a new address did not pause checkout');

$withRate = studio_tax_save_settings($pdo, $owner, $danish + ['declared_tax_rate' => '25,0', 'home_state_registered' => '1', 'declared_tax_state' => 'CA'], $now->modify('+1 minute'));
intl_tax_check($withRate['readiness'] === ['ready' => true, 'reason_code' => 'ready', 'seller_state' => null, 'verified_at' => '2026-10-13 19:01:00', 'source_version' => 'studio-declared-rate'], 'a Danish studio with 25% did not become ready with exactly five readiness keys');
intl_tax_check(array_keys($withRate['readiness']) === ['ready', 'reason_code', 'seller_state', 'verified_at', 'source_version'], 'the readiness keys changed order');
intl_tax_check(studio_tax_international_rate($pdo, 1)['rate'] === 250000, 'the 25% rate was not stored');
intl_tax_check((int) $pdo->query('SELECT COUNT(*) FROM studio_tax_registrations')->fetchColumn() === 0, 'US registration fields were applied abroad');
$zero = studio_tax_save_settings($pdo, $owner, $danish + ['declared_tax_rate' => '0'], $now->modify('+2 minutes'));
intl_tax_check($zero['readiness']['ready'] === true && studio_tax_international_rate($pdo, 1)['rate'] === 0, '0% was not accepted as a deliberate rate');
studio_tax_save_settings($pdo, $owner, $danish, $now->modify('+3 minutes'));
intl_tax_check(studio_tax_international_rate($pdo, 1)['rate'] === 0, 'saving the address under You disturbed the rate');
studio_tax_save_settings($pdo, $owner, $danish + ['declared_tax_rate' => '25'], $now->modify('+4 minutes'));
$swedish = array_replace($danish, ['country_code' => 'SE', 'city' => 'Malmo', 'postal_code' => '211 20']);
studio_tax_save_settings($pdo, $owner, $swedish, $now->modify('+5 minutes'));
intl_tax_check(studio_tax_readiness($pdo, 1, $now)['reason_code'] === 'declared_tax_rate_needed', 'a Danish rate carried over to a Swedish address');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_save_settings($pdo, $owner, $danish + ['declared_tax_rate' => '45'], $now)), '45% was saved');
intl_tax_check(intl_tax_rejects(fn () => studio_tax_save_settings($pdo, ['id' => 20, 'studio_id' => 1, 'studio_role' => 'member'], $danish, $now)), 'a non-owner changed the tax location');
studio_tax_save_settings($pdo, $owner, $danish + ['declared_tax_rate' => '25'], $now->modify('+6 minutes'));

// The US studio path is unchanged: same readiness codes, same registrations.
$usOwner = ['id' => 20, 'studio_id' => 2, 'studio_role' => 'owner'];
$us = studio_tax_save_settings($pdo, $usOwner, $american + ['home_state_registered' => '1', 'declared_tax_rate' => '8.25'], $now);
intl_tax_check($us['readiness']['reason_code'] === 'address_verification_needed' && $us['readiness']['seller_state'] === 'CA', 'the US readiness changed');
intl_tax_check((int) $pdo->query("SELECT COUNT(*) FROM studio_tax_registrations WHERE studio_id=2 AND state_code='CA' AND registration_state='confirmed'")->fetchColumn() === 1, 'the US home-state registration was not saved');
intl_tax_check($pdo->query('SELECT declared_rate_millionths FROM studio_tax_profiles WHERE studio_id=2')->fetchColumn() === null, 'a US studio received an international rate');
intl_tax_check(!studio_tax_profile_is_international(studio_tax_load_profile($pdo, 2)) && studio_tax_profile_is_international(studio_tax_load_profile($pdo, 1)), 'studios were classified in the wrong country');

// 4. Checkout quote: the shown price already includes the artist's rate, on the
// artwork and on shipping. Delivery outside the EU pays the price without it.
$buyerDk = ['address_line1' => 'Nyhavn 2', 'city' => 'Copenhagen', 'state_code' => '', 'postal_code' => '1051', 'country_code' => 'DK'];
$quote = government_tax_international_declared_quote($pdo, 1, $buyerDk, 100000, 10000, true);
intl_tax_check($quote['artwork_tax_minor'] === 20000 && $quote['shipping_tax_minor'] === 2000 && $quote['tax_minor'] === 22000 && $quote['amount_minor'] === 110000, 'the buyer did not pay the shown price with 25% VAT inside the artwork and shipping');
intl_tax_check($quote['tax_reason_code'] === 'home_area_price_includes_tax' && $quote['tax_rate_millionths'] === 250000, 'the quote did not record the artist rate');
intl_tax_check(strlen((string) $quote['tax_rule_version']) <= 80 && str_starts_with((string) $quote['tax_rule_version'], 'studio-declared-vat-v2'), 'the rule version is too long or unnamed');
intl_tax_check(json_decode((string) $quote['tax_snapshot_json'], true)['jurisdiction_references'] === ['studio:1:DK'], 'the quote did not name the studio country as its source');
intl_tax_check(hash('sha256', (string) $quote['tax_snapshot_json']) === $quote['tax_snapshot_sha256'], 'the tax snapshot hash does not match');
$quoteUs = government_tax_international_declared_quote($pdo, 1, ['address_line1' => '1 Main St', 'city' => 'Los Angeles', 'state_code' => 'CA', 'postal_code' => '90012', 'country_code' => 'US'], 100000, 10000, true);
intl_tax_check($quoteUs['tax_minor'] === 0 && $quoteUs['amount_minor'] === 88000 && $quoteUs['tax_reason_code'] === 'delivery_outside_home_area', 'the VAT was not removed for a delivery outside the EU');
$quoteSe = government_tax_international_declared_quote($pdo, 1, ['address_line1' => 'Storgatan 1', 'city' => 'Malmo', 'state_code' => '', 'postal_code' => '211 20', 'country_code' => 'SE'], 100000, 0, true);
intl_tax_check($quoteSe['tax_minor'] === 20000 && $quoteSe['amount_minor'] === 100000 && str_starts_with((string) $quoteSe['tax_rule_version'], 'studio-declared-vat-v2'), 'a buyer in another EU country did not pay the shown price with the VAT inside');
$off = government_tax_international_declared_quote($pdo, 1, $buyerDk, 100000, 10000, false);
intl_tax_check($off['tax_minor'] === 0 && $off['tax_reason_code'] === 'collection_disabled', 'turning tax off still added tax');
intl_tax_check(intl_tax_rejects(fn () => government_tax_international_declared_quote($pdo, 2, $buyerDk, 100000, 0, true)), 'a US studio was quoted with the international rate');
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=NULL WHERE studio_id=1');
intl_tax_check(intl_tax_rejects(fn () => government_tax_international_declared_quote($pdo, 1, $buyerDk, 100000, 0, true)), 'checkout continued without a rate');
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=250000 WHERE studio_id=1');
$pdo->exec("UPDATE studio_tax_profiles SET verification_state='verified',verified_at='2026-10-13 18:00:00',verified_source='official-ca',verified_source_version='v1' WHERE studio_id=2");
$usAbroad = government_tax_quote($pdo, 2, ['address_line1' => '10 Downing St', 'city' => 'London', 'state_code' => '', 'postal_code' => 'SW1A 2AA', 'country_code' => 'GB'], 100000, 0, true, $now);
intl_tax_check($usAbroad['tax_reason_code'] === 'international_destination' && $usAbroad['tax_minor'] === 0, 'a US studio selling abroad changed');

// 5. Settings cards: Danish address and rate field; US markup unchanged.
$dkProfile = studio_tax_load_profile($pdo, 1);
$readyStatus = studio_tax_readiness($pdo, 1, $now->modify('+1 hour'));
ob_start();
render_studio_tax_settings_card($dkProfile, $readyStatus, false, 250000, 'address', 'DK');
$addressHtml = (string) ob_get_clean();
intl_tax_check(str_contains($addressHtml, 'value="Denmark"') && str_contains($addressHtml, 'name="country_code" value="DK"'), 'the Danish address card does not show Denmark');
intl_tax_check(!str_contains($addressHtml, 'name="state_code"') && !str_contains($addressHtml, 'home_state_registered') && !str_contains($addressHtml, 'United States'), 'the Danish address card still asks for US details');
intl_tax_check(str_contains($addressHtml, 'name="postal_code" value="5000"') && str_contains($addressHtml, 'Tax rate set'), 'the Danish address card lost the postal code or status');
ob_start();
render_studio_tax_settings_card($dkProfile, $readyStatus, false, 250000, 'rate', 'DK');
$rateHtml = (string) ob_get_clean();
intl_tax_check(str_contains($rateHtml, 'Tax or VAT rate (%)') && str_contains($rateHtml, 'name="declared_tax_rate" value="25"'), 'the rate field is missing or empty');
intl_tax_check(str_contains($rateHtml, 'Odense, Denmark') && str_contains($rateHtml, 'data-help-label'), 'the rate screen does not name the business location or explain the field');
intl_tax_check(!str_contains($rateHtml, 'Automatic sales tax'), 'a Danish studio was shown the automatic US sales tax card');
intl_tax_check(str_contains($rateHtml, 'Buyers in Denmark pay this rate. Buyers in other countries pay no tax.'), 'the rate card does not say who pays');
ob_start();
render_studio_tax_settings_card(null, ['ready' => false, 'reason_code' => 'business_address_needed'], true, null, 'rate', 'DK');
$noAddress = (string) ob_get_clean();
intl_tax_check(str_contains($noAddress, 'name="declared_tax_rate"') && str_contains($noAddress, 'Add it under You'), 'a Danish studio without an address cannot see where to start');
ob_start();
render_studio_tax_settings_card(['country_code' => 'US', 'state_code' => 'CA', 'city' => 'Los Angeles'], ['ready' => false, 'reason_code' => 'address_verification_needed'], true);
$usHtml = (string) ob_get_clean();
preg_match('/<select name="state_code".*?<\/select>/s', $usHtml, $usSelect);
preg_match_all('/<option value="[A-Z]{2}"/', $usSelect[0] ?? '', $usStates);
intl_tax_check(count($usStates[0]) === 51 && substr_count($usHtml, 'name="country_code" value="US"') === 1 && str_contains($usHtml, 'value="United States"'), 'the US address markup changed');
intl_tax_check(!str_contains($usHtml, 'Tax or VAT rate') && str_contains($usHtml, 'Automatic sales tax'), 'a US studio was shown the international rate');
ob_start();
render_studio_tax_settings_card(['country_code' => 'US', 'state_code' => 'CA', 'city' => 'Los Angeles'], ['ready' => false, 'reason_code' => 'address_verification_needed'], true, null, 'all', 'US');
intl_tax_check((string) ob_get_clean() === $usHtml, 'naming the US explicitly changed the US markup');
intl_tax_check(studio_tax_settings_status(['ready' => false, 'reason_code' => 'declared_tax_rate_needed'])['label'] === 'Tax rate needed', 'the missing-rate status has no plain label');

// 6. PayPal charges the shown total for a studio abroad: the VAT is inside the price, never added on top.
final class IntlPayPalTransport implements PaymentHttpTransport
{
    public array $requests = [];
    public array $responses = [
        ['status' => 200, 'headers' => [], 'body' => '{"access_token":"ACCESS_TOKEN_abcdefghijklmnopqrstuvwxyz"}'],
        ['status' => 200, 'headers' => [], 'body' => '{"id":"ORDERVAT1","status":"PAYER_ACTION_REQUIRED","links":[{"rel":"payer-action","href":"https://www.paypal.com/checkoutnow?token=ORDERVAT1"}]}'],
    ];
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        return array_shift($this->responses);
    }
}
$transport = new IntlPayPalTransport();
$adapter = new PayPalPaymentAdapter($transport, 'client_test_abcdefghijklmnopqrstuvwxyz', 'secret_test_abcdefghijklmnopqrstuvwxyz');
$adapter->createCheckout(['environment' => 'live'], $quote + [
    'item_title' => 'Blue Robot', 'currency_code' => 'DKK', 'checkout_id' => str_repeat('b', 32), 'idempotency_key' => 'vat-proof',
    'tax_line_label' => 'VAT 25%', 'success_url' => 'https://studio.example.com/', 'cancel_url' => 'https://studio.example.com/',
]);
$unit = json_decode((string) $transport->requests[1]['body'], true)['purchase_units'][0];
intl_tax_check((int) round(((float) $unit['amount']['value']) * 100) === (int) $quote['amount_minor'], 'the PayPal amount does not match the checkout total');
intl_tax_check($unit['amount']['breakdown']['tax_total']['value'] === '0.00', 'PayPal added the VAT on top');

fwrite(STDOUT, "PASS: artists outside the US save their address and own tax or VAT rate, buyers in the EU pay the shown price with that tax inside, delivery outside the EU pays the price without it, PayPal charges the shown total with no tax added on top, and the US path is unchanged.\n");
