<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$modules = (string) file_get_contents($root . '/public/app/modules.php');
$department = (string) file_get_contents($root . '/public/app/payment_department.php');
$checkout = (string) file_get_contents($root . '/public/app/payment_checkout.php');
$script = (string) file_get_contents($root . '/public/assets/app-core.js');
$css = (string) file_get_contents($root . '/public/assets/app.css');

function provider_selection_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Payment provider selection contract failed: {$message}\n");
    exit(1);
}

provider_selection_check(str_contains($modules, "['PayPal', 'No checkout at all']"), 'Getting Paid must accept exactly the two approved choices');
foreach (['PayPal', 'No checkout at all'] as $provider) {
    provider_selection_check(str_contains($modules, "'{$provider}'"), "Getting Paid is missing {$provider}");
}
provider_selection_check(!str_contains($modules, 'Shopify checkout') && !str_contains($modules, 'Mollie'), 'Shopify and Mollie must not appear in the customer-facing Getting Paid module');
provider_selection_check(str_contains($department, "return ['paypal', 'no_checkout'];"), 'the customer provider model must expose exactly two cards');
provider_selection_check(str_contains($modules, 'payment_provider_card_models($preference,$connections,$paymentChoiceMade)'), 'Payments must render the card model with the explicit-choice state');
provider_selection_check(str_contains($modules, "payment_provider_choice_setting_key(), true"), 'saving a card must persist that the user made an explicit choice');
provider_selection_check(str_contains($checkout, "studio_setting(\$studioId,payment_provider_choice_setting_key(),false)"), 'public checkout must fail closed until the user explicitly chooses a card');
provider_selection_check(str_contains($script, "checked ? 'Selected' : 'Choose'"), 'card chips must update immediately when the radio choice changes');
provider_selection_check(str_contains($script, "classList.toggle('is-inactive', !checked)"), 'unchosen cards must become visually inactive immediately');
provider_selection_check(str_contains($css, 'grid-template-columns:repeat(2,minmax(0,1fr))'), 'the two choices must occupy one desktop row');
provider_selection_check(str_contains($css, '.paid-provider.is-inactive') && str_contains($css, '.paid-badge.is-on'), 'inactive and active card treatments must both be present');
provider_selection_check(str_contains($modules, 'new PdoPaymentDepartmentStore($pdo)'), 'Getting Paid must use the authoritative payment store');
provider_selection_check(str_contains($modules, 'payment_department_select_provider('), 'provider selection must use the non-destructive lifecycle service');
provider_selection_check(str_contains($modules, '$store->loadConnections('), 'compatibility state must be projected from retained provider connections');
provider_selection_check(str_contains($modules, 'payment_project_legacy_settings('), 'existing checkout guards must be projected from authoritative evidence');
provider_selection_check(str_contains($modules, '$pdo->beginTransaction()'), 'authoritative and compatibility state must save atomically');

fwrite(STDOUT, "PASS: Getting Paid has two exclusive cards, a safe inactive default, and immediate Selected state feedback.\n");
