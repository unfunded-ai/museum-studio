<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/demo_studio.php';

/**
 * The address of this install. PayPal sends the buyer back here, so it must be https.
 * The one exception is a copy running on the owner's own computer (127.0.0.1 or localhost),
 * where the buyer's browser and the copy are the same machine.
 */
function payment_provider_public_origin(): string
{
    $origin = function_exists('studio_canonical_origin') ? studio_canonical_origin() : '';
    $host = (string) parse_url($origin, PHP_URL_HOST);
    $local = in_array($host, ['127.0.0.1', 'localhost'], true);
    if ($origin === '' || $host === '' || (!str_starts_with($origin, 'https://') && !$local)) {
        throw new RuntimeException('The Studio public origin is not configured safely.');
    }
    return $origin;
}

/** Whether this copy has an address PayPal can send buyers back to. */
function payment_provider_public_origin_usable(): bool
{
    try { payment_provider_public_origin(); return true; } catch (Throwable) { return false; }
}

/** Real PayPal accounts are always live. A demo studio never takes real payments, so it stays in 'test'. */
function payment_environment_for_studio(int $studioId): string
{
    return demo_studio_requires_test($studioId) ? 'test' : 'live';
}

/** The PayPal adapter for a saved connection whose codes were loaded with payment_recovery_hydrate_connection(). */
function payment_adapter_for_saved_connection(array $connection, ?PaymentHttpTransport $http = null): PaymentProviderAdapter
{
    if ((string) ($connection['provider'] ?? '') !== 'paypal' || (string) ($connection['environment'] ?? '') !== 'live') {
        throw new InvalidArgumentException('Choose PayPal.');
    }
    $clientId = (string) ($connection['paypal_client_id'] ?? '');
    $secret = (string) ($connection['paypal_secret'] ?? '');
    if ($clientId === '' || $secret === '') throw new RuntimeException('The PayPal codes are not available. Connect PayPal again.');
    return new PayPalPaymentAdapter($http ?? new CurlPaymentHttpTransport(), $clientId, $secret, 'live');
}
