<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_connections.php';

function wiring_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment foundation wiring test failed: {$message}\n");
    exit(1);
}

wiring_check(function_exists('payment_provider_registry'), 'payment connections must load the shared lifecycle');
wiring_check(class_exists('PdoPaymentDepartmentStore'), 'payment connections must load the authoritative payment store');
wiring_check(interface_exists('PaymentProviderAdapter'), 'payment connections must load the provider boundary');
wiring_check(class_exists('PayPalPaymentAdapter'), 'payment connections must load the PayPal adapter');
wiring_check(function_exists('payment_paypal_connect'), 'payment connections must load the own-codes connect flow');
wiring_check(function_exists('payment_adapter_for_saved_connection'), 'payment connections must load the adapter factory');
wiring_check(interface_exists('PaymentHttpTransport'), 'payment connections must load the allowlisted HTTP boundary');

fwrite(STDOUT, "PASS: the real payment connection entry point loads the complete shared foundation.\n");
