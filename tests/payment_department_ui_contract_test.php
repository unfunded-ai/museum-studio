<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

$uiSettings = [
    'payment_provider' => '',
    'payments_enabled' => false,
    'payment_connected' => false,
    'payment_test_passed' => false,
    'payment_connection_state' => 'selected',
    'collect_tax' => false,
    'checkout_label' => 'Acquire',
    'selling_currency' => 'USD',
    'payment_provider_choice_v2_answered' => false,
];
function studio_setting(int $studioId, string $key, mixed $default = null): mixed { global $uiSettings; return $uiSettings[$key] ?? $default; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function render_app_start(array $user, string $title, string $page, bool $wide = false, string $class = ''): void { echo '<main>'; }
function render_app_end(): void { echo '</main>'; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="test">'; }
function url(string $page = '', array $query = []): string { return '/?' . http_build_query(['page' => $page] + $query); }
function setting_toggle(string $name, bool $checked, string $label, string $description, bool $disabled = false, string $help = ''): string { return '<label>' . h($label) . '<span>' . h($description) . '</span><small>' . h($help) . '</small></label>'; }
function field_help(string $body, string $label = ''): string { return ''; }
function paypal_connect_test_configured(): bool { return true; }

require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/payment_paypal_own.php';
require dirname(__DIR__) . '/public/app/modules.php';

function ui_contract_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment UI contract failed: {$message}\n");
    exit(1);
}

$context = [
    'tax_readiness' => ['ready'=>true,'reason_code'=>'ready','seller_state'=>'CA','verified_at'=>'2026-08-31 17:58:00','source_version'=>'fixture-current'],
    'preference' => [
        'studio_id' => 8,
        'selected_provider' => 'no_checkout',
        'active_connection_id' => null,
        'checkout_enabled' => false,
    ],
    'connections' => [
        'paypal' => [
            'provider' => 'paypal', 'studio_id' => 8, 'provider_account_reference' => 'PAYPALMERCHANT',
            'environment' => 'live',
            'lifecycle_state' => 'selected',
            'display_label' => 'PayPal AbCdEf',
            'capabilities' => ['authorization_path' => 'own_codes', 'production_authorized' => true, 'client_id_hint' => 'AbCdEf'],
            'last_checked_at' => '2026-08-31 18:00:00',
        ],
    ],
];

ob_start();
render_getting_paid_page(['studio_id' => 8, 'currency_code' => 'USD'], $context);
$html = (string) ob_get_clean();

$uiSettings['payment_provider_choice_v2_answered'] = true;
$readyContext = $context;
$readyContext['preference']['selected_provider'] = 'paypal';
$readyContext['connections']['paypal']['lifecycle_state'] = 'enabled';
ob_start();
render_getting_paid_page(['studio_id' => 8, 'currency_code' => 'USD'], $readyContext);
$readyHtml = (string) ob_get_clean();

$notConnectedContext = $readyContext;
$notConnectedContext['connections'] = [];
ob_start();
render_getting_paid_page(['studio_id' => 8, 'currency_code' => 'USD'], $notConnectedContext);
$notConnectedHtml = (string) ob_get_clean();

$taxBlockedContext = $readyContext;
$taxBlockedContext['preference']['active_connection_id'] = 21;
$taxBlockedContext['preference']['checkout_enabled'] = true;
$taxBlockedContext['tax_readiness'] = ['ready'=>false,'reason_code'=>'address_verification_stale'];
ob_start();
render_getting_paid_page(['studio_id' => 8, 'currency_code' => 'USD'], $taxBlockedContext);
$taxBlockedHtml = (string) ob_get_clean();

ui_contract_check(substr_count($html, '<label class="paid-provider') === 2, 'Getting Paid must render exactly two customer choices');
ui_contract_check(str_contains($html, 'PayPal') && str_contains($html, '>No Cards</span>') && !str_contains($html, 'Stripe') && !str_contains($html, 'Square'), 'the two approved choices must be visible and nothing else');
ui_contract_check(str_contains($html, 'name="provider" value="No checkout at all"'), 'No Cards must keep the existing no-checkout submitted value');
ui_contract_check(str_contains($html, 'Collect payment yourself through Venmo, bank transfer, Zelle, MobilePay or another method.'), 'No Cards must describe collecting payment outside Studio');
ui_contract_check(!str_contains($html, 'Shopify checkout') && !str_contains($html, 'Mollie'), 'retired choices must not appear on Getting Paid');
ui_contract_check(substr_count($html, '>Choose</span>') === 2, 'both cards must start Choose');
ui_contract_check(preg_match('/name="provider"[^>]*checked/', $html) !== 1, 'the default state must not silently select a provider');
ui_contract_check(str_contains($html, 'No checkout choice yet') && str_contains($html, 'Choose a company above and select Save and continue.'), 'the initial state must explain that nothing can charge a collector');
ui_contract_check(str_contains($readyHtml, 'AbCdEf') && !str_contains($readyHtml, 'name="paypal_secret"'), 'a connected PayPal card must show the shortened Client ID and never a Secret box');
ui_contract_check(substr_count($readyHtml, '>Selected</span>') === 1 && substr_count($readyHtml, '>Choose</span>') === 1, 'one saved choice must be Selected and the other Choose');
ui_contract_check(preg_match('/value="PayPal"[^>]*checked/', $readyHtml) === 1, 'the saved PayPal choice must be the one checked card');
ui_contract_check(!str_contains($html, 'connection is planned, not built'), 'implemented providers must not be described as unbuilt');
ui_contract_check(!str_contains($html, 'sales tax worked out for you'), 'the page must not promise unsupported automatic tax handling');
ui_contract_check(!str_contains($html, 'sent to the state'), 'the page must not promise unsupported tax filing or remittance');
ui_contract_check(!str_contains($readyHtml, 'payment-test-start') && !str_contains($readyHtml, 'Test and refund'), 'there is no sandbox test purchase any more');
ui_contract_check(str_contains($readyHtml, 'Disconnect PayPal') && str_contains($readyHtml, 'payment-refresh-connection'), 'a connected card must offer Disconnect PayPal and Check connection');
ui_contract_check(str_contains($notConnectedHtml, 'name="paypal_client_id"') && str_contains($notConnectedHtml, 'name="paypal_secret"') && str_contains($notConnectedHtml, '>Connect PayPal</button>'), 'step 2 must offer the two code fields and Connect PayPal');
ui_contract_check(preg_match('/name="paypal_(client_id|secret)"[^>]*value="[^"]/', $notConnectedHtml) !== 1, 'the code fields must never be pre-filled');
ui_contract_check(str_contains($notConnectedHtml, 'type="password"') && str_contains($notConnectedHtml, 'PayPal shows it as Secret key 1.'), 'the Secret box is a password box with its hint');
ui_contract_check(str_contains($notConnectedHtml, 'Where do I find these?') && str_contains($notConnectedHtml, 'Not sure how? Ask your own AI') && str_contains($notConnectedHtml, 'Copy the question') && str_contains($notConnectedHtml, 'data-copy-text'), 'step 2 must carry both help blocks');
ui_contract_check(!preg_match('/<details[^>]* open/', $notConnectedHtml), 'help blocks start closed');
ui_contract_check(str_contains($taxBlockedHtml, 'Sales tax setup must be completed') && str_contains($taxBlockedHtml, '>Open Selling</a>'), 'tax-blocked Payments must show the one actionable Settings, Selling link');
ui_contract_check(str_contains($taxBlockedHtml, 'Your provider connection remains intact') && str_contains($taxBlockedHtml, 'collectors can still inquire'), 'tax blocking must preserve provider and inquiry behavior');
ui_contract_check(str_contains($taxBlockedHtml, 'Locked until sales tax from your business address is verified.'), 'checkout switch must explain the tax-readiness lock');

fwrite(STDOUT, "PASS: Getting Paid renders two exclusive choices with a safe unselected default.\n");
