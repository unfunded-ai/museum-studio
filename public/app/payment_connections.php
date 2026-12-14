<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/payment_providers/provider.php';
require_once __DIR__ . '/payment_department.php';
require_once __DIR__ . '/payment_checkout.php';
require_once __DIR__ . '/payment_store.php';
require_once __DIR__ . '/payment_security.php';
require_once __DIR__ . '/payment_http.php';
require_once __DIR__ . '/payment_providers/paypal.php';
require_once __DIR__ . '/payment_provider_factory.php';
require_once __DIR__ . '/payment_paypal_own.php';
require_once __DIR__ . '/payment_recovery_routes.php';

/**
 * Makes sure the studio has a payment preference row (INSERT-only, safe on every request)
 * and returns it with the studio's saved connections.
 *
 * @return array{preference:array<string,mixed>,connections:array<string,array<string,mixed>>}
 */
function payment_department_initialize_legacy_context(
    PdoPaymentDepartmentStore $store,
    array $user,
    string $environment,
    string $now
): array {
    $studioId = (int) ($user['studio_id'] ?? 0);
    if ($studioId < 1 || !in_array($environment, ['test', 'live'], true)) {
        throw new InvalidArgumentException('Invalid payment department context.');
    }
    $provider = payment_provider_key_from_label((string) studio_setting($studioId, 'payment_provider', ''));
    $currency = strtoupper((string) studio_setting($studioId, 'selling_currency', (string) ($user['currency_code'] ?? 'USD')));
    $preference = $store->initializePreference($studioId, $currency, $provider, $now);
    return ['preference' => $preference, 'connections' => $store->loadConnections($studioId, $environment)];
}
