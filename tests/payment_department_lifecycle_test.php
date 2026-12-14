<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function lifecycle_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment lifecycle test failed: {$message}\n");
    exit(1);
}

require dirname(__DIR__) . '/public/app/payment_department.php';

$registry = payment_provider_registry();
lifecycle_check(array_keys($registry) === ['paypal', 'no_checkout'], 'the registry must expose PayPal and No checkout only');
lifecycle_check($registry['no_checkout']['authorization'] === 'none', 'No checkout must never request provider authorization');
lifecycle_check($registry['paypal']['authorization'] === 'own_codes', 'PayPal connects with the artist\'s own codes');
lifecycle_check(payment_provider_key_from_label('') === 'no_checkout', 'the empty legacy label must map to No checkout');
lifecycle_check(payment_provider_key_from_label('PayPal') === 'paypal', 'the PayPal label must map to its key');
lifecycle_check(payment_provider_label_from_key('paypal') === 'PayPal', 'provider keys must project to their compatibility label');

lifecycle_check(payment_connection_can_transition('selected', 'enabled'), 'accepted codes must connect a selected provider');
lifecycle_check(payment_connection_can_transition('enabled', 'restricted'), 'refused codes must be able to stop checkout');
lifecycle_check(payment_connection_can_transition('enabled', 'disconnect_pending'), 'disconnect must disable before finishing');
lifecycle_check(payment_connection_can_transition('disconnect_pending', 'disconnected'), 'disconnect must finish');
lifecycle_check(!payment_connection_can_transition('disconnected', 'restricted'), 'a disconnected connection cannot be restricted');

$now = new DateTimeImmutable('2026-08-31 18:00:00', new DateTimeZone('UTC'));
$connection = [
    'id' => 14, 'studio_id' => 8, 'provider' => 'paypal', 'environment' => 'live',
    'lifecycle_state' => 'enabled', 'restriction_code' => null,
    'capabilities' => ['production_authorized' => true],
];
$preference = ['studio_id' => 8, 'selected_provider' => 'paypal', 'active_connection_id' => null, 'checkout_enabled' => false, 'environment' => 'live'];
$taxReady = ['ready'=>true,'reason_code'=>'ready','seller_state'=>'CA','verified_at'=>'2026-08-31 17:58:00','source_version'=>'2026-Q3'];
lifecycle_check(payment_connection_can_enable($preference, $connection, $now, $taxReady), 'connected PayPal and current tax evidence must be enableable');
$restricted = array_replace($connection, ['restriction_code' => 'paypal_codes_refused', 'lifecycle_state' => 'restricted']);
lifecycle_check(!payment_connection_can_enable($preference, $restricted, $now, $taxReady), 'refused codes must keep checkout disabled');
lifecycle_check(!payment_connection_can_enable($preference, array_replace($connection, ['provider' => 'other']), $now, $taxReady), 'another provider must not enable the selected provider');
lifecycle_check(!payment_connection_can_enable($preference, array_replace($connection, ['capabilities' => []]), $now, $taxReady), 'a connection without accepted codes must not enable checkout');
foreach ([
    ['ready'=>false,'reason_code'=>'business_address_needed'],
    ['ready'=>false,'reason_code'=>'address_verification_needed'],
    ['ready'=>false,'reason_code'=>'address_verification_stale'],
    ['ready'=>false,'reason_code'=>'address_verification_failed'],
    ['ready'=>false,'reason_code'=>'government_tax_data_needed'],
] as $blockedTax) {
    lifecycle_check(!payment_connection_can_enable($preference, $connection, $now, $blockedTax), 'checkout enabled without current tax readiness');
}

$taxView = payment_department_tax_view_model(['ready'=>false,'reason_code'=>'address_verification_stale']);
lifecycle_check($taxView === ['tax_profile_ready'=>false,'tax_profile_reason'=>'address_verification_stale'], 'Getting Paid must expose normalized tax readiness');

$switched = payment_preference_after_selection([
    'studio_id' => 8, 'selected_provider' => 'no_checkout', 'active_connection_id' => 3, 'checkout_enabled' => true, 'currency_code' => 'USD',
], 'paypal');
lifecycle_check($switched['selected_provider'] === 'paypal', 'the new provider must become selected');
lifecycle_check($switched['active_connection_id'] === null, 'switching must clear the active checkout connection');
lifecycle_check($switched['checkout_enabled'] === false, 'switching must disable checkout until fresh validation');
$otherRejected = false;
try { payment_preference_after_selection($switched, 'mollie'); } catch (InvalidArgumentException) { $otherRejected = true; }
lifecycle_check($otherRejected, 'a removed provider must not be selectable');

$noCheckout = payment_preference_after_selection($switched, 'no_checkout');
lifecycle_check($noCheckout['selected_provider'] === 'no_checkout', 'No checkout must be stored explicitly');
lifecycle_check($noCheckout['active_connection_id'] === null && $noCheckout['checkout_enabled'] === false, 'No checkout must remain inquiry-only');

$legacyNoCheckout = payment_project_legacy_settings($noCheckout, null);
lifecycle_check($legacyNoCheckout === [
    'payment_provider' => '', 'checkout_intent' => 'inquiry_only', 'payment_connection_state' => 'no_checkout',
    'payment_connected' => false, 'payment_test_passed' => false, 'payments_enabled' => false,
], 'No checkout must project to the existing inquiry-only guards');

$enabledPreference = ['studio_id' => 8, 'selected_provider' => 'paypal', 'active_connection_id' => 14, 'checkout_enabled' => true];
$enabledConnection = ['id' => 14, 'studio_id' => 8, 'provider' => 'paypal', 'lifecycle_state' => 'enabled'];
$legacyEnabled = payment_project_legacy_settings($enabledPreference, $enabledConnection);
lifecycle_check($legacyEnabled['payment_provider'] === 'PayPal', 'the legacy provider label must remain compatible');
lifecycle_check($legacyEnabled['payment_connected'] === true, 'accepted codes must project as connected');
lifecycle_check($legacyEnabled['payments_enabled'] === true, 'only the active connected connection may project checkout on');

$enabledConnection['lifecycle_state'] = 'restricted';
$legacyRestricted = payment_project_legacy_settings($enabledPreference, $enabledConnection);
lifecycle_check(!$legacyRestricted['payment_connected'] && !$legacyRestricted['payments_enabled'], 'restriction must close every legacy checkout guard');

fwrite(STDOUT, "PASS: shared payment lifecycle fails closed across selection, connection, switching, and disconnect.\n");
