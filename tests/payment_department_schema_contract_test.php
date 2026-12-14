<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'payment-department-schema-contract-test';
require dirname(__DIR__) . '/public/app/schema.php';

function payment_schema_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment department schema contract failed: {$message}\n");
    exit(1);
}

payment_schema_check(
    function_exists('payment_department_schema_statements'),
    'the authoritative payment schema definition is missing'
);

$sql = implode("\n", payment_department_schema_statements());
foreach ([
    'studio_payment_preferences',
    'payment_connections',
    'payment_connection_credentials',
    'payment_authorization_attempts',
    'payment_test_attempts',
    'payment_webhook_events',
    'payment_connection_events',
    'payment_checkouts',
] as $table) {
    payment_schema_check(
        str_contains($sql, "CREATE TABLE IF NOT EXISTS {$table}"),
        "the migration does not create {$table}"
    );
}

foreach ([
    'UNIQUE KEY uq_payment_connection_provider (studio_id, provider, environment)',
    'CONSTRAINT fk_payment_preference_connection FOREIGN KEY (studio_id, active_connection_id)',
    'encrypted_access_token LONGTEXT NULL',
    'quarantined_at DATETIME NULL',
    'UNIQUE KEY uq_payment_authorization_state (state_hash)',
    'verifier_key_version VARCHAR(40)',
    'payment_confirmed_at DATETIME NULL',
    'refund_confirmed_at DATETIME NULL',
    'UNIQUE KEY uq_payment_test_payment_key (payment_idempotency_key)',
    'UNIQUE KEY uq_payment_test_refund_key (refund_idempotency_key)',
    'connection_evidence_hash CHAR(64) NOT NULL',
    'capture_idempotency_key VARCHAR(128) NOT NULL',
    'UNIQUE KEY uq_payment_test_in_flight (studio_id, connection_id, environment, in_flight_lock)',
    'UNIQUE KEY uq_payment_webhook_delivery (provider, environment, external_event_id)',
    'evidence_hash CHAR(64) NULL',
    'UNIQUE KEY uq_payment_checkout_idempotency (idempotency_key)',
    'UNIQUE KEY uq_payment_checkout_payment (provider, environment, provider_payment_reference)',
    'connection_evidence_hash CHAR(64) NOT NULL',
    'artwork_minor BIGINT UNSIGNED NOT NULL',
    'shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'shipping_price_mode VARCHAR(20) NOT NULL',
    'failure_code VARCHAR(80) NULL',
    'provider_redirect_url VARCHAR(500) NULL',
    'buyer_country_code CHAR(2) NOT NULL',
    'buyer_state_code CHAR(2) NULL',
    'buyer_address_line1 VARCHAR(255) NOT NULL',
    'buyer_city VARCHAR(120) NOT NULL',
    'buyer_postal_code VARCHAR(16) NOT NULL',
    'buyer_postal_fingerprint CHAR(64) NOT NULL',
    'artwork_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'shipping_tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'tax_rate_millionths INT UNSIGNED NOT NULL DEFAULT 0',
    'tax_reason_code VARCHAR(80) NOT NULL',
    'tax_rule_version VARCHAR(80) NOT NULL',
    'tax_source_version_ids_json JSON NOT NULL',
    'tax_snapshot_json JSON NOT NULL',
    'tax_snapshot_sha256 CHAR(64) NOT NULL',
    'CONSTRAINT fk_payment_checkout_artwork FOREIGN KEY (studio_id, artwork_id)',
    'CONSTRAINT fk_payment_checkout_connection FOREIGN KEY (studio_id, connection_id)',
    'CONSTRAINT fk_payment_checkout_sale FOREIGN KEY (studio_id, sale_id)',
] as $invariant) {
    payment_schema_check(
        str_contains($sql, $invariant),
        "the schema does not enforce {$invariant}"
    );
}

fwrite(STDOUT, "PASS: payment department schema declares every authoritative table.\n");
