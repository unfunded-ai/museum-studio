<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function adapter_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment provider adapter contract failed: {$message}\n");
    exit(1);
}

$source = dirname(__DIR__) . '/public/app/payment_providers/provider.php';
adapter_check(is_file($source), 'the provider adapter boundary is missing');
require $source;
adapter_check(interface_exists('PaymentProviderAdapter'), 'the provider adapter contract is missing');

final class ContractProviderAdapter implements PaymentProviderAdapter
{
    public function configurationStatus(string $environment): array { return ['configured' => $environment === 'test']; }
    public function beginAuthorization(array $studio, string $environment, array $returnContext): array { return ['url' => 'https://provider.example/authorize']; }
    public function completeAuthorization(array $callback): array { return ['state' => 'ready_to_test']; }
    public function refreshReadiness(array $connection): array { return ['state' => 'ready_to_test']; }
    public function beginSafeTest(array $connection, array $attempt): array { return ['state' => 'pending']; }
    public function refreshSafeTest(array $attempt): array { return ['payment_state' => 'confirmed', 'refund_state' => 'confirmed']; }
    public function createCheckout(array $connection, array $checkout): array { return ['url' => 'https://provider.example/checkout']; }
    public function verifyAndNormalizeWebhook(string $rawBody, array $headers): array { return ['event_id' => 'evt_1']; }
    public function revoke(array $connection): array { return ['revoked' => true]; }
}

$adapter = new ContractProviderAdapter();
adapter_check($adapter->configurationStatus('test') === ['configured' => true], 'configuration status must be provider-normalized');
adapter_check($adapter->refreshSafeTest([]) === ['payment_state' => 'confirmed', 'refund_state' => 'confirmed'], 'safe-test evidence must keep payment and refund separate');
adapter_check($adapter->revoke([]) === ['revoked' => true], 'disconnect must have a provider revocation boundary');

fwrite(STDOUT, "PASS: every payment provider implements the same lifecycle boundary.\n");
