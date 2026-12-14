<?php
declare(strict_types=1);

const MUSEUM_IMPORT_URL_MAX_BYTES = 4096;
const MUSEUM_IMPORT_URL_MAX_PER_ROW = 256;
const MUSEUM_IMPORT_URL_MAX_PER_BATCH = 5000;
const MUSEUM_IMPORT_URL_MAX_ATTEMPTS = 3;
const MUSEUM_IMPORT_URL_LEASE_SECONDS = 60;
const MUSEUM_IMPORT_URL_REFERENCE_PATTERN = '/\[\[museum-url:([a-f0-9]{64})\]\]/D';
const MUSEUM_IMPORT_URL_REFERENCE_SCAN_PATTERN = '/\[\[museum-url:[a-f0-9]{64}\]\]/';
const MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN = '~[a-z][a-z0-9+.-]*://(?:(?![;,|]\\s*[a-z][a-z0-9+.-]*://|[a-z][a-z0-9+.-]*://)\\S)*~iu';

/** @param array<string,mixed> $cells */
function museum_import_url_queue_count(array $cells): int
{
    $count = 0;
    foreach ($cells as $value) {
        if (is_array($value)) {
            $count += museum_import_url_queue_count($value);
            continue;
        }
        if (!is_string($value)) continue;
        if (str_contains($value, "\0")) throw new InvalidArgumentException('Import cells containing NUL bytes are not supported.');
        $matched = preg_match_all(MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN, $value, $unused);
        if ($matched === false) throw new InvalidArgumentException('Import cells must be valid UTF-8 before URL extraction.');
        $count += $matched;
        if ($count > MUSEUM_IMPORT_URL_MAX_PER_BATCH) throw new InvalidArgumentException('Remote URL count exceeds the 5,000 item batch limit.');
    }
    return $count;
}

function museum_import_url_queue_assert_batch_count(int $count): void
{
    if ($count < 0 || $count > MUSEUM_IMPORT_URL_MAX_PER_BATCH) {
        throw new InvalidArgumentException('Remote URL count exceeds the 5,000 item batch limit.');
    }
}

/** @param array<string,mixed> $cells */
function museum_import_url_queue_contains(array $cells): bool
{
    foreach ($cells as $value) {
        if (is_array($value) && museum_import_url_queue_contains($value)) {
            return true;
        }
        if (!is_string($value)) {
            continue;
        }
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('Import cells containing NUL bytes are not supported.');
        }
        $matched = preg_match(MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN, $value);
        if ($matched === false) {
            throw new InvalidArgumentException('Import cells must be valid UTF-8 before URL extraction.');
        }
        if ($matched === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Remove every absolute URL occurrence before row persistence and create its
 * sole AEAD-protected queue record. Raw lease tokens are returned separately
 * Worker leases are deliberately created later, when an authorized worker
 * atomically claims a queued record.
 *
 * @param array<string,mixed> $cells
 * @param array<string,mixed> $binding
 * @return array{cells:array<string,mixed>,records:list<array<string,mixed>>,references:list<string>}
 */
function museum_import_url_queue_extract(array $cells, array $binding, string $masterKey): array
{
    museum_import_url_queue_validate_key($masterKey);
    $binding = museum_import_url_queue_validate_binding($binding);
    if (museum_import_url_queue_count($cells) > MUSEUM_IMPORT_URL_MAX_PER_ROW) {
        throw new InvalidArgumentException('Remote URL count exceeds the 256 item row limit.');
    }
    $records = [];
    $references = [];
    $order = 0;

    $sanitize = function (mixed $value) use (&$sanitize, &$records, &$references, &$order, $binding, $masterKey): mixed {
        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $key => $child) {
                $sanitized[$key] = $sanitize($child);
            }
            return $sanitized;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('Import cells containing NUL bytes are not supported.');
        }
        $replaced = preg_replace_callback(
            MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN,
            function (array $match) use (&$records, &$references, &$order, $binding, $masterKey): string {
                $url = (string) ($match[0] ?? '');
                if ($url === '' || strlen($url) > MUSEUM_IMPORT_URL_MAX_BYTES) {
                    throw new InvalidArgumentException('Absolute URL exceeds the 4,096 byte queue limit.');
                }
                $order++;
                $opaqueReference = '[[museum-url:' . bin2hex(random_bytes(32)) . ']]';
                $nonce = random_bytes(12);
                $aad = museum_import_url_queue_aad($binding, $order, $opaqueReference);
                $tag = '';
                $ciphertext = openssl_encrypt($url, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
                if (!is_string($ciphertext) || strlen($tag) !== 16) {
                    throw new RuntimeException('Remote URL could not be protected for the private worker queue.');
                }
                $host = parse_url($url, PHP_URL_HOST);
                $records[] = [
                    'product' => $binding['product'],
                    'tenant_id' => $binding['tenant_id'],
                    'batch_id' => $binding['batch_id'],
                    'user_id' => $binding['user_id'],
                    'matrix_row_id' => $binding['matrix_row_id'],
                    'source_row_number' => $binding['source_row_number'],
                    'url_order' => $order,
                    'preview_fingerprint' => $binding['preview_fingerprint'],
                    'opaque_reference' => $opaqueReference,
                    'lease_token_hash' => null,
                    'ciphertext' => base64_encode($ciphertext),
                    'nonce' => base64_encode($nonce),
                    'auth_tag' => base64_encode($tag),
                    'aad_hash' => hash('sha256', $aad),
                    'url_sha256' => hash('sha256', $url),
                    'origin_host' => is_string($host) && $host !== '' ? strtolower(rtrim($host, '.')) : '[invalid-origin]',
                    'status' => 'queued',
                ];
                $references[] = $opaqueReference;
                return $opaqueReference;
            },
            $value
        );
        if (!is_string($replaced)) {
            throw new InvalidArgumentException('Import cells must be valid UTF-8 before URL extraction.');
        }
        return $replaced;
    };

    /** @var array<string,mixed> $sanitizedCells */
    $sanitizedCells = $sanitize($cells);
    return ['cells' => $sanitizedCells, 'records' => $records, 'references' => $references];
}

/** @param array<string,mixed> $record @param callable():bool $currentAuthorization @return array{record:array<string,mixed>,lease_token:string} */
function museum_import_url_queue_begin_lease(array $record, callable $currentAuthorization, callable $atomicClaim): array
{
    if (!in_array(($record['status'] ?? ''), ['queued', 'retry'], true)) {
        throw new RuntimeException('Remote URL queue record is not available for lease.');
    }
    if ($currentAuthorization() !== true) {
        throw new RuntimeException('Current authorization no longer permits remote URL staging.');
    }
    $attemptCount = filter_var($record['attempt_count'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => MUSEUM_IMPORT_URL_MAX_ATTEMPTS]]);
    if (!is_int($attemptCount) || $attemptCount >= MUSEUM_IMPORT_URL_MAX_ATTEMPTS) {
        throw new RuntimeException('Remote URL queue attempt limit has been reached.');
    }
    $rawLeaseToken = bin2hex(random_bytes(32));
    $leased = $record;
    $leased['lease_token_hash'] = hash('sha256', $rawLeaseToken);
    $leased['lease_expires_at'] = gmdate('Y-m-d H:i:s', time() + MUSEUM_IMPORT_URL_LEASE_SECONDS);
    $leased['attempt_count'] = $attemptCount + 1;
    $leased['lease_version'] = ((int) ($record['lease_version'] ?? 0)) + 1;
    $leased['status'] = 'leased';
    if ($atomicClaim($record, $leased) !== true) {
        throw new RuntimeException('Remote URL queue atomic lease claim failed.');
    }
    return ['record' => $leased, 'lease_token' => $rawLeaseToken];
}

/**
 * @param array<string,mixed> $record
 * @param array<string,mixed> $binding
 * @param callable():bool $currentAuthorization
 * @return array{url:string,record:array<string,mixed>}
 */
function museum_import_url_queue_decrypt_lease(array $record, string $rawLeaseToken, array $binding, string $masterKey, callable $currentAuthorization, callable $currentLease): array
{
    museum_import_url_queue_validate_key($masterKey);
    $binding = museum_import_url_queue_validate_binding($binding);
    if (($record['status'] ?? '') === 'ready' || ($record['status'] ?? '') === 'failed' || ($record['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Terminal remote URL queue records cannot be leased.');
    }
    if (($record['status'] ?? '') !== 'leased') {
        throw new RuntimeException('Remote URL queue record is not available for lease.');
    }
    $leaseExpiresAt = $record['lease_expires_at'] ?? null;
    $leaseExpiry = is_string($leaseExpiresAt) ? strtotime($leaseExpiresAt . ' UTC') : false;
    $attemptCount = filter_var($record['attempt_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => MUSEUM_IMPORT_URL_MAX_ATTEMPTS]]);
    if ($leaseExpiry === false || $leaseExpiry <= time() || !is_int($attemptCount)) {
        throw new RuntimeException('Remote URL worker lease has expired or is invalid.');
    }
    if (preg_match('/^[a-f0-9]{64}$/D', $rawLeaseToken) !== 1
        || !is_string($record['lease_token_hash'] ?? null)
        || !hash_equals((string) $record['lease_token_hash'], hash('sha256', $rawLeaseToken))) {
        throw new RuntimeException('Remote URL worker token is invalid.');
    }
    if ($currentAuthorization() !== true) {
        throw new RuntimeException('Current authorization no longer permits remote URL staging.');
    }
    if ($currentLease($record, hash('sha256', $rawLeaseToken), (int) ($record['lease_version'] ?? 0)) !== true) {
        throw new RuntimeException('Remote URL worker lease is not the current atomic lease.');
    }
    foreach (['product', 'tenant_id', 'batch_id', 'user_id', 'matrix_row_id', 'source_row_number', 'preview_fingerprint'] as $field) {
        if (($record[$field] ?? null) !== $binding[$field]) {
            throw new RuntimeException('Remote URL queue binding does not match the current request.');
        }
    }
    $order = filter_var($record['url_order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
    $reference = $record['opaque_reference'] ?? null;
    if (!is_int($order) || !is_string($reference) || preg_match(MUSEUM_IMPORT_URL_REFERENCE_PATTERN, $reference) !== 1) {
        throw new RuntimeException('Remote URL queue binding is invalid.');
    }
    $aad = museum_import_url_queue_aad($binding, $order, $reference);
    if (!is_string($record['aad_hash'] ?? null) || !hash_equals((string) $record['aad_hash'], hash('sha256', $aad))) {
        throw new RuntimeException('Remote URL queue binding authentication failed.');
    }
    $ciphertext = base64_decode((string) ($record['ciphertext'] ?? ''), true);
    $nonce = base64_decode((string) ($record['nonce'] ?? ''), true);
    $tag = base64_decode((string) ($record['auth_tag'] ?? ''), true);
    if (!is_string($ciphertext) || !is_string($nonce) || strlen($nonce) !== 12 || !is_string($tag) || strlen($tag) !== 16) {
        throw new RuntimeException('Remote URL ciphertext could not be decrypted.');
    }
    $url = openssl_decrypt($ciphertext, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
    if (!is_string($url) || $url === '' || strlen($url) > MUSEUM_IMPORT_URL_MAX_BYTES || hash('sha256', $url) !== ($record['url_sha256'] ?? '')) {
        throw new RuntimeException('Remote URL ciphertext could not be decrypted.');
    }
    return ['url' => $url, 'record' => $record];
}

/** @param array<string,mixed> $record @return array<string,mixed> */
function museum_import_url_queue_transition(array $record, string $status, string $rawLeaseToken, callable $atomicTransition): array
{
    $current = (string) ($record['status'] ?? '');
    if ($current !== 'leased') {
        throw new RuntimeException('Only a current worker lease may transition a remote URL queue record.');
    }
    if (!in_array($status, ['retry', 'ready', 'failed', 'cancelled'], true)) {
        throw new InvalidArgumentException('Unsupported remote URL queue transition.');
    }
    if (preg_match('/^[a-f0-9]{64}$/D', $rawLeaseToken) !== 1
        || !is_string($record['lease_token_hash'] ?? null)
        || !hash_equals((string) $record['lease_token_hash'], hash('sha256', $rawLeaseToken))) {
        throw new RuntimeException('Remote URL worker token is invalid.');
    }
    $leaseExpiry = is_string($record['lease_expires_at'] ?? null) ? strtotime((string) $record['lease_expires_at'] . ' UTC') : false;
    if ($leaseExpiry === false || $leaseExpiry <= time()) {
        throw new RuntimeException('Remote URL worker lease has expired.');
    }
    $next = $record;
    $next['status'] = $status;
    if ($status === 'retry') {
        $attemptCount = filter_var($record['attempt_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => MUSEUM_IMPORT_URL_MAX_ATTEMPTS]]);
        if (!is_int($attemptCount) || $attemptCount >= MUSEUM_IMPORT_URL_MAX_ATTEMPTS) {
            throw new RuntimeException('Remote URL queue attempt limit has been reached.');
        }
        $next['lease_token_hash'] = null;
        $next['lease_expires_at'] = null;
    }
    if (in_array($status, ['ready', 'failed', 'cancelled'], true)) {
        $next['ciphertext'] = null;
        $next['nonce'] = null;
        $next['auth_tag'] = null;
        $next['lease_token_hash'] = null;
        $next['lease_expires_at'] = null;
    }
    if ($atomicTransition($record, $next, hash('sha256', $rawLeaseToken), (int) ($record['lease_version'] ?? 0)) !== true) {
        throw new RuntimeException('Remote URL queue atomic worker transition failed.');
    }
    return $next;
}

/** @param array<string,mixed> $record @return array<string,mixed> */
function museum_import_url_queue_reap_expired_lease(array $record, callable $atomicReaper): array
{
    if (($record['status'] ?? '') !== 'leased') {
        throw new RuntimeException('Only a leased remote URL queue record can be reaped.');
    }
    $leaseExpiry = is_string($record['lease_expires_at'] ?? null) ? strtotime((string) $record['lease_expires_at'] . ' UTC') : false;
    if ($leaseExpiry === false || $leaseExpiry > time()) {
        throw new RuntimeException('Remote URL worker lease has not expired.');
    }
    $attemptCount = filter_var($record['attempt_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => MUSEUM_IMPORT_URL_MAX_ATTEMPTS]]);
    if (!is_int($attemptCount)) {
        throw new RuntimeException('Remote URL queue attempt state is invalid.');
    }
    $next = $record;
    $next['lease_token_hash'] = null;
    $next['lease_expires_at'] = null;
    if ($attemptCount >= MUSEUM_IMPORT_URL_MAX_ATTEMPTS) {
        $next['status'] = 'failed';
        $next['ciphertext'] = null;
        $next['nonce'] = null;
        $next['auth_tag'] = null;
    } else {
        $next['status'] = 'retry';
    }
    if ($atomicReaper($record, $next, (int) ($record['lease_version'] ?? 0)) !== true) {
        throw new RuntimeException('Remote URL queue atomic expired-lease recovery failed.');
    }
    return $next;
}

/** @param array<string,mixed> $cells @param list<string> $submittedReferences */
function museum_import_url_queue_assert_browser_references(array $cells, array $submittedReferences): void
{
    $encoded = json_encode($cells, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded)) {
        throw new InvalidArgumentException('Browser import state could not be validated.');
    }
    if (preg_match(MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN, $encoded) === 1) {
        throw new InvalidArgumentException('Browser state cannot resubmit or replace a remote URL.');
    }
    preg_match_all(MUSEUM_IMPORT_URL_REFERENCE_SCAN_PATTERN, $encoded, $matches);
    $actual = $matches[0] ?? [];
    if ($actual !== array_values($submittedReferences)) {
        throw new InvalidArgumentException('Browser remote URL reference order changed.');
    }
}

function museum_import_url_queue_redact_text(string $text): string
{
    $redacted = preg_replace(MUSEUM_IMPORT_ABSOLUTE_URL_PATTERN, '[redacted-url]', $text);
    if (!is_string($redacted)) {
        return '[redacted-import-error]';
    }
    $redacted = preg_replace(MUSEUM_IMPORT_URL_REFERENCE_SCAN_PATTERN, '[remote-image]', $redacted);
    return is_string($redacted) ? $redacted : '[redacted-import-error]';
}

/** @param array<string,mixed> $binding @return array{product:string,tenant_id:int,batch_id:int,user_id:int,matrix_row_id:string,source_row_number:int,preview_fingerprint:string} */
function museum_import_url_queue_validate_binding(array $binding): array
{
    $product = $binding['product'] ?? null;
    $tenantId = filter_var($binding['tenant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $batchId = filter_var($binding['batch_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $userId = filter_var($binding['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $matrixRowId = $binding['matrix_row_id'] ?? null;
    $sourceRowNumber = filter_var($binding['source_row_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5001]]);
    $fingerprint = $binding['preview_fingerprint'] ?? null;
    if (!in_array($product, ['studio', 'gallery'], true)
        || !is_int($tenantId) || !is_int($batchId) || !is_int($userId) || !is_int($sourceRowNumber)
        || !is_string($matrixRowId) || preg_match('/^[A-Z0-9][A-Z0-9_-]{2,119}$/D', $matrixRowId) !== 1
        || !is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) {
        throw new InvalidArgumentException('Remote URL queue binding is invalid.');
    }
    return [
        'product' => $product,
        'tenant_id' => $tenantId,
        'batch_id' => $batchId,
        'user_id' => $userId,
        'matrix_row_id' => $matrixRowId,
        'source_row_number' => $sourceRowNumber,
        'preview_fingerprint' => $fingerprint,
    ];
}

function museum_import_url_queue_validate_key(string $masterKey): void
{
    if (strlen($masterKey) !== 32 || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
        throw new RuntimeException('A 256-bit application AEAD key is required for remote URL staging.');
    }
}

/** @param array<string,mixed> $binding */
function museum_import_url_queue_aad(array $binding, int $order, string $reference): string
{
    $encoded = json_encode([
        'v' => 1,
        'product' => $binding['product'],
        'tenant_id' => $binding['tenant_id'],
        'batch_id' => $binding['batch_id'],
        'user_id' => $binding['user_id'],
        'matrix_row_id' => $binding['matrix_row_id'],
        'source_row_number' => $binding['source_row_number'],
        'url_order' => $order,
        'preview_fingerprint' => $binding['preview_fingerprint'],
        'opaque_reference' => $reference,
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Remote URL queue binding could not be encoded.');
    }
    return $encoded;
}
