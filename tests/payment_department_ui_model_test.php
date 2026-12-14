<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_department.php';

function ui_model_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment UI model test failed: {$message}\n");
    exit(1);
}

ui_model_check(function_exists('payment_provider_card_models'), 'the shared provider card model is missing');
ui_model_check(payment_customer_provider_keys() === ['paypal', 'no_checkout'], 'the customer-facing choices must be exactly PayPal and No checkout');

$preference = [
    'studio_id' => 8,
    'selected_provider' => 'paypal',
    'active_connection_id' => null,
    'checkout_enabled' => false,
];
$connections = [
    'paypal' => [
        'provider' => 'paypal', 'studio_id' => 8, 'provider_account_reference' => 'PAYPALMERCHANT',
        'lifecycle_state' => 'test_passed',
        'display_label' => 'Alex Studio',
        'last_checked_at' => '2026-08-31 18:00:00',
    ],
];

$cards = payment_provider_card_models($preference, $connections);
ui_model_check(array_keys($cards) === ['paypal', 'no_checkout'], 'cards must preserve the two-choice product order');
foreach ($cards as $card) {
    ui_model_check($card['selected'] === false && $card['state'] === 'unselected' && $card['badge'] === 'Choose', 'every card must default to Choose until the user chooses one');
}
ui_model_check($cards['paypal']['connection_label'] === 'Alex Studio' && $cards['paypal']['connection_state'] === 'test_passed', 'inactive cards must retain independent connection evidence');
ui_model_check($cards['no_checkout']['label'] === 'No checkout at all', 'the inquiry-only choice must use the approved customer-facing label');

$cards = payment_provider_card_models($preference, $connections, true);
ui_model_check($cards['paypal']['selected'] === true && $cards['paypal']['state'] === 'selected' && $cards['paypal']['badge'] === 'Selected', 'the chosen provider must be Selected');
ui_model_check($cards['no_checkout']['badge'] === 'Choose', 'the unchosen card must remain Choose');

$preference['selected_provider'] = 'no_checkout';
$cards = payment_provider_card_models($preference, $connections, true);
ui_model_check($cards['no_checkout']['selected'] === true && $cards['no_checkout']['badge'] === 'Selected', 'No checkout at all must become the one active choice when selected');
ui_model_check($cards['paypal']['badge'] === 'Choose', 'selecting No checkout at all must deactivate payment providers');

fwrite(STDOUT, "PASS: Getting Paid exposes two exclusive Selected or Choose choices.\n");
