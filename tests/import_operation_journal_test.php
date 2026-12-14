<?php
declare(strict_types=1);

require dirname(__DIR__) . '/public/app/import_operation_journal.php';

function journal_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('Operation journal test failed: ' . $message);
}

$states = ['staging', 'media_prepared', 'committing', 'committed', 'undoing', 'undone', 'cleanup_pending', 'purged', 'failed'];
journal_check(museum_import_journal_states() === $states, 'durable state list must be exact and ordered');

$allowed = [
    ['staging', 'media_prepared'], ['staging', 'failed'],
    ['media_prepared', 'committing'], ['media_prepared', 'cleanup_pending'], ['media_prepared', 'failed'],
    ['committing', 'committed'], ['committing', 'cleanup_pending'], ['committing', 'failed'],
    ['committed', 'undoing'], ['committed', 'cleanup_pending'],
    ['undoing', 'undone'], ['undoing', 'cleanup_pending'], ['undoing', 'failed'],
    ['undone', 'cleanup_pending'], ['failed', 'cleanup_pending'],
    ['cleanup_pending', 'purged'],
];
foreach ($allowed as [$from, $to]) {
    journal_check(museum_import_journal_transition_allowed($from, $to), "$from -> $to must be allowed");
}
foreach ([['staging', 'committed'], ['committed', 'staging'], ['purged', 'staging'], ['failed', 'committing'], ['unknown', 'failed']] as [$from, $to]) {
    journal_check(!museum_import_journal_transition_allowed($from, $to), "$from -> $to must be rejected");
    $rejected = false;
    try { museum_import_journal_assert_transition($from, $to); } catch (DomainException) { $rejected = true; }
    journal_check($rejected, "$from -> $to assertion must fail closed");
}

journal_check(museum_import_journal_lock_order() === ['batch', 'rows_primary_key', 'artworks_primary_key', 'media_primary_key', 'cleanup_intents'], 'transaction lock order must be fixed');
journal_check(museum_import_journal_limits() === [
    'statement_lock_wait_seconds' => 5,
    'lock_acquisition_seconds' => 20,
    'transaction_seconds' => 60,
    'file_copy_seconds' => 10,
    'media_preparation_seconds' => 1800,
], 'journal deadlines must match the approved security contract');

$entry = museum_import_journal_new_entry('studio', 7, 11, 13, str_repeat('a', 64), str_repeat('b', 64));
journal_check($entry['state'] === 'staging' && $entry['product_scope'] === 'studio' && $entry['tenant_id'] === 7 && $entry['batch_id'] === 11 && $entry['user_id'] === 13, 'new entries must bind product, tenant, batch, and user');
journal_check($entry['request_fingerprint'] === str_repeat('a', 64) && $entry['idempotency_key_hash'] === str_repeat('b', 64), 'new entries must bind immutable request and idempotency hashes');
foreach ([['gallery', 7, 11, 13], ['studio', 8, 11, 13], ['studio', 7, 12, 13], ['studio', 7, 11, 14]] as [$product, $tenant, $batch, $user]) {
    journal_check(!museum_import_journal_binding_matches($entry, $product, $tenant, $batch, $user, str_repeat('a', 64)), 'cross-product/tenant/batch/user binding must fail');
}
journal_check(!museum_import_journal_binding_matches($entry, 'studio', 7, 11, 13, str_repeat('c', 64)), 'changed immutable request must fail');
journal_check(museum_import_journal_binding_matches($entry, 'studio', 7, 11, 13, str_repeat('a', 64)), 'exact immutable binding must pass');

echo "Import operation journal tests passed.\n";
