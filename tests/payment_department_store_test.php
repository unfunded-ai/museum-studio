<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_department.php';

function store_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment department store test failed: {$message}\n");
    exit(1);
}

store_check(interface_exists('PaymentDepartmentStore'), 'the payment persistence boundary is missing');
store_check(function_exists('payment_department_select_provider'), 'the non-destructive provider selection service is missing');
store_check(function_exists('payment_department_set_checkout'), 'the evidence-gated checkout service is missing');

final class ContractPaymentStore implements PaymentDepartmentStore
{
    public array $preference = [
        'studio_id' => 8,
        'selected_provider' => 'paypal',
        'active_connection_id' => 14,
        'checkout_enabled' => true,
        'currency_code' => 'USD',
        'row_version' => 3,
    ];
    public array $connections = [
        'paypal' => ['id' => 14, 'studio_id' => 8, 'provider' => 'paypal', 'environment' => 'live', 'lifecycle_state' => 'enabled', 'capabilities' => ['production_authorized' => true]],
    ];
    public array $events = [];

    public function loadPreference(int $studioId): ?array { return $studioId === 8 ? $this->preference : null; }
    public function loadConnections(int $studioId, string $environment): array { return $studioId === 8 && $environment === 'live' ? $this->connections : []; }
    public function savePreference(array $preference, int $expectedVersion): void
    {
        if ($expectedVersion !== $this->preference['row_version']) throw new RuntimeException('Concurrent preference change.');
        $this->preference = $preference;
    }
    public function appendEvent(array $event): void { $this->events[] = $event; }
}

$store = new ContractPaymentStore();
$updated = payment_department_select_provider($store, 8, 4, 'no_checkout', 'live', new DateTimeImmutable('2026-08-31 18:00:00', new DateTimeZone('UTC')));
store_check($updated['selected_provider'] === 'no_checkout', 'the chosen provider must be saved');
store_check($updated['active_connection_id'] === null && $updated['checkout_enabled'] === false, 'switching must disable checkout before validation');
store_check($updated['row_version'] === 4, 'selection must advance the optimistic lock version');
store_check(isset($store->connections['paypal']), 'switching must not delete inactive provider authorizations');
store_check($store->events[0]['from_state'] === 'enabled' && $store->events[0]['to_state'] === 'no_checkout', 'the switch must append a copy-safe transition event');
store_check($store->events[0]['reason_code'] === 'provider_selected', 'the transition reason must be explicit');
$unknownRejected=false;try{payment_department_select_provider($store,8,4,'mollie','live',new DateTimeImmutable('2026-08-31 18:00:30',new DateTimeZone('UTC')));}catch(InvalidArgumentException){$unknownRejected=true;}
store_check($unknownRejected, 'only PayPal and No Cards can be chosen');

$updated = payment_department_select_provider($store, 8, 4, 'no_checkout', 'live', new DateTimeImmutable('2026-08-31 18:01:00', new DateTimeZone('UTC')));
store_check($updated['selected_provider'] === 'no_checkout' && !$updated['checkout_enabled'], 'No checkout must be persisted as inquiry-only');
store_check(isset($store->connections['paypal']), 'No checkout must not revoke retained provider authorizations');

$store = new ContractPaymentStore();
$store->preference['active_connection_id'] = null;
$store->preference['checkout_enabled'] = false;
$store->connections['paypal']['lifecycle_state'] = 'enabled';
$store->connections['paypal']['restriction_code'] = null;
$store->connections['paypal']['capabilities'] = ['production_authorized' => true];
$taxReady = ['ready'=>true,'reason_code'=>'ready','seller_state'=>'CA','verified_at'=>'2026-08-31 17:58:00','source_version'=>'2026-Q3'];
$updated = payment_department_set_checkout($store, 8, 4, 'live', true, new DateTimeImmutable('2026-08-31 18:02:00', new DateTimeZone('UTC')), $taxReady);
store_check($updated['checkout_enabled'] === true && $updated['active_connection_id'] === 14, 'fresh successful evidence must enable only its matching connection');
store_check($store->events[0]['reason_code'] === 'checkout_enabled', 'enabling checkout must append an audit event');

$updated = payment_department_set_checkout($store, 8, 4, 'live', false, new DateTimeImmutable('2026-08-31 18:03:00', new DateTimeZone('UTC')), $taxReady);
store_check($updated['checkout_enabled'] === false && $updated['active_connection_id'] === 14, 'turning checkout off must retain the reusable provider identity');
store_check($store->events[1]['reason_code'] === 'checkout_disabled', 'disabling checkout must append an audit event');

foreach (['business_address_needed','address_verification_needed','address_verification_stale','address_verification_failed','government_tax_data_needed'] as $reason) {
    $blockedStore = new ContractPaymentStore();
    $blockedStore->preference['active_connection_id'] = null;
    $blockedStore->preference['checkout_enabled'] = false;
    $blockedStore->connections['paypal']['lifecycle_state'] = 'enabled';
    $blockedStore->connections['paypal']['restriction_code'] = null;
    $blockedStore->connections['paypal']['capabilities'] = ['production_authorized' => true];
    $blocked = payment_department_set_checkout($blockedStore, 8, 4, 'live', true, new DateTimeImmutable('2026-08-31 18:04:00', new DateTimeZone('UTC')), ['ready'=>false,'reason_code'=>$reason]);
    store_check($blocked['checkout_enabled'] === false && $blocked['active_connection_id'] === null, $reason.' enabled checkout');
    store_check(isset($blockedStore->connections['paypal']), $reason.' erased retained provider evidence');
}

fwrite(STDOUT, "PASS: provider selection persists independently without erasing provider evidence.\n");
