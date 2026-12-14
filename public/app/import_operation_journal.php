<?php
declare(strict_types=1);

/** @return list<string> */
function museum_import_journal_states(): array
{
    return ['staging', 'media_prepared', 'committing', 'committed', 'undoing', 'undone', 'cleanup_pending', 'purged', 'failed'];
}

/** @return array<string,list<string>> */
function museum_import_journal_transitions(): array
{
    return [
        'staging' => ['media_prepared', 'failed'],
        'media_prepared' => ['committing', 'cleanup_pending', 'failed'],
        'committing' => ['committed', 'cleanup_pending', 'failed'],
        'committed' => ['undoing', 'cleanup_pending'],
        'undoing' => ['undone', 'cleanup_pending', 'failed'],
        'undone' => ['cleanup_pending'],
        'cleanup_pending' => ['purged'],
        'purged' => [],
        'failed' => ['cleanup_pending'],
    ];
}

function museum_import_journal_transition_allowed(string $from, string $to): bool
{
    $transitions = museum_import_journal_transitions();
    return isset($transitions[$from])
        && in_array($to, $transitions[$from], true);
}

function museum_import_journal_assert_transition(string $from, string $to): void
{
    if (!museum_import_journal_transition_allowed($from, $to)) {
        throw new DomainException('Import operation journal transition is not allowed.');
    }
}

/** @return list<string> */
function museum_import_journal_lock_order(): array
{
    return ['batch', 'rows_primary_key', 'artworks_primary_key', 'media_primary_key', 'cleanup_intents'];
}

/** @return array<string,int> */
function museum_import_journal_limits(): array
{
    return [
        'statement_lock_wait_seconds' => 5,
        'lock_acquisition_seconds' => 20,
        'transaction_seconds' => 60,
        'file_copy_seconds' => 10,
        'media_preparation_seconds' => 1800,
    ];
}

/**
 * @return array{
 *   product_scope:string,
 *   tenant_id:int,
 *   batch_id:int,
 *   user_id:int,
 *   request_fingerprint:string,
 *   idempotency_key_hash:string,
 *   state:string
 * }
 */
function museum_import_journal_new_entry(
    string $product,
    int $tenantId,
    int $batchId,
    int $userId,
    string $requestFingerprint,
    string $idempotencyKeyHash
): array {
    if (!in_array($product, ['studio', 'gallery'], true)) {
        throw new InvalidArgumentException('Import journal product scope is invalid.');
    }
    if ($tenantId < 1 || $batchId < 1 || $userId < 1) {
        throw new InvalidArgumentException('Import journal ownership identifiers are invalid.');
    }
    foreach ([$requestFingerprint, $idempotencyKeyHash] as $hash) {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $hash) !== 1) {
            throw new InvalidArgumentException('Import journal fingerprint is invalid.');
        }
    }

    return [
        'product_scope' => $product,
        'tenant_id' => $tenantId,
        'batch_id' => $batchId,
        'user_id' => $userId,
        'request_fingerprint' => $requestFingerprint,
        'idempotency_key_hash' => $idempotencyKeyHash,
        'state' => 'staging',
    ];
}

/** @param array<string,mixed> $entry */
function museum_import_journal_binding_matches(
    array $entry,
    string $product,
    int $tenantId,
    int $batchId,
    int $userId,
    string $requestFingerprint
): bool {
    if (
        ($entry['product_scope'] ?? null) !== $product
        || ($entry['tenant_id'] ?? null) !== $tenantId
        || ($entry['batch_id'] ?? null) !== $batchId
        || ($entry['user_id'] ?? null) !== $userId
    ) {
        return false;
    }

    $stored = $entry['request_fingerprint'] ?? null;
    return is_string($stored)
        && preg_match('/\A[0-9a-f]{64}\z/D', $requestFingerprint) === 1
        && hash_equals($stored, $requestFingerprint);
}

