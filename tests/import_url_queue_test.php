<?php
declare(strict_types=1);

function url_queue_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function url_queue_rejected(callable $operation, string $messagePart): void
{
    try {
        $operation();
    } catch (Throwable $exception) {
        url_queue_check(str_contains(strtolower($exception->getMessage()), strtolower($messagePart)), "rejection must mention {$messagePart}");
        return;
    }
    url_queue_check(false, "operation must reject {$messagePart}");
}

$module = __DIR__ . '/../public/app/import_url_queue.php';
url_queue_check(is_file($module), 'sole-copy URL queue module must exist');
require_once $module;

$key = random_bytes(32);
$binding = [
    'product' => 'studio',
    'tenant_id' => 41,
    'batch_id' => 73,
    'user_id' => 19,
    'matrix_row_id' => 'GENERIC-TABULAR-2026-09',
    'source_row_number' => 2,
    'preview_fingerprint' => hash('sha256', 'immutable preview'),
];
$cells = [
    'Title' => 'One https://images.example.test/a(b)[c].jpg?private=token and https://cdn.example.test/b.png',
    'Notes' => "Also ftp://files.example.test/private.tif\nNo URL here",
    'Count' => 7,
];
url_queue_check(museum_import_url_queue_contains($cells), 'absolute URLs must be detected before choosing the persistence path');
url_queue_check(!museum_import_url_queue_contains(['Title' => 'No remote image', 'Ref' => '[[museum-url:' . str_repeat('a', 64) . ']]']), 'opaque references must not be mistaken for plaintext URLs');
$created = museum_import_url_queue_extract($cells, $binding, $key);
url_queue_check(count($created['records'] ?? []) === 3, 'each absolute URL occurrence must own exactly one queue record');
url_queue_check(!array_key_exists('lease_tokens', $created), 'queue creation must not expose or persist a future worker lease token');
$persistedJson = json_encode($created['cells'] ?? [], JSON_UNESCAPED_SLASHES);
url_queue_check(is_string($persistedJson), 'sanitized cells must encode');
foreach (['https://', 'ftp://', 'private=token', '/a.jpg', '/private.tif'] as $forbidden) {
    url_queue_check(!str_contains($persistedJson, $forbidden), "sanitized persistence must remove {$forbidden}");
}
preg_match_all('/\[\[museum-url:([a-f0-9]{64})\]\]/', $persistedJson, $referenceMatches);
url_queue_check(count($referenceMatches[1] ?? []) === 3 && count(array_unique($referenceMatches[1])) === 3, 'URL placeholders must be unique 256-bit opaque references');

$plaintextUrls = [
    'https://images.example.test/a(b)[c].jpg?private=token',
    'https://cdn.example.test/b.png',
    'ftp://files.example.test/private.tif',
];
foreach ($created['records'] as $index => $record) {
    url_queue_check(($record['lease_token_hash'] ?? null) === null, 'unleased queue records must not contain a reusable worker token');
    $begun = museum_import_url_queue_begin_lease($record, static fn (): bool => true, static fn (array $before, array $after): bool => ($before['status'] ?? '') === 'queued' && ($after['status'] ?? '') === 'leased');
    $leaseToken = $begun['lease_token'] ?? '';
    $record = $begun['record'] ?? [];
    url_queue_check(is_string($leaseToken) && preg_match('/^[a-f0-9]{64}$/D', $leaseToken) === 1, 'worker lease tokens must contain 256 random bits');
    url_queue_check(($record['lease_token_hash'] ?? '') === hash('sha256', $leaseToken), 'only the lease token hash may be stored');
    url_queue_check(($record['attempt_count'] ?? null) === 1 && is_string($record['lease_expires_at'] ?? null), 'lease claim must durably bound one attempt and a sixty-second expiry');
    url_queue_check(!in_array($leaseToken, $record, true), 'raw lease token must not appear in a persistence record');
    $recordJson = json_encode($record, JSON_UNESCAPED_SLASHES);
    url_queue_check(is_string($recordJson) && !str_contains($recordJson, $plaintextUrls[$index]), 'plaintext URL must not appear in a persistence record');
    $lease = museum_import_url_queue_decrypt_lease($record, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => true);
    url_queue_check(($lease['url'] ?? '') === $plaintextUrls[$index], 'only a valid worker lease may recover URL plaintext');
    url_queue_check(($record['status'] ?? '') === 'leased', 'worker claim must advance the record to leased before decryption');
}

$begun = museum_import_url_queue_begin_lease($created['records'][0], static fn (): bool => true, static fn (): bool => true);
$record = $begun['record'];
$leaseToken = $begun['lease_token'];
$tamperedCiphertext = $record;
$tamperedCiphertext['ciphertext'] = substr_replace((string)$record['ciphertext'], ((string)$record['ciphertext'])[0] === 'A' ? 'B' : 'A', 0, 1);
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($tamperedCiphertext, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => true), 'decrypt');
$tamperedAad = $record;
$tamperedAad['aad_hash'] = str_repeat('0', 64);
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($tamperedAad, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => true), 'binding');
foreach (['product' => 'gallery', 'tenant_id' => 42, 'user_id' => 20] as $field => $wrongValue) {
    $wrongBinding = $binding;
    $wrongBinding[$field] = $wrongValue;
    url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($record, $leaseToken, $wrongBinding, $key, static fn (): bool => true, static fn (): bool => true), 'binding');
}
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($record, str_repeat('0', 64), $binding, $key, static fn (): bool => true, static fn (): bool => true), 'token');
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($record, $leaseToken, $binding, $key, static fn (): bool => false, static fn (): bool => true), 'author');
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($record, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => false), 'current');
url_queue_rejected(fn () => museum_import_url_queue_begin_lease($created['records'][1], static fn (): bool => false, static fn (): bool => true), 'author');
url_queue_rejected(fn () => museum_import_url_queue_begin_lease($created['records'][1], static fn (): bool => true, static fn (): bool => false), 'atomic');
$expired = $record;
$expired['lease_expires_at'] = '2000-01-01 00:00:00';
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($expired, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => true), 'expired');
$attemptsExhausted = $created['records'][1];
$attemptsExhausted['attempt_count'] = 3;
url_queue_rejected(fn () => museum_import_url_queue_begin_lease($attemptsExhausted, static fn (): bool => true, static fn (): bool => true), 'attempt');

$tooManyUrls = ['Images' => implode(' ', array_fill(0, MUSEUM_IMPORT_URL_MAX_PER_ROW + 1, 'https://example.test/a.jpg'))];
url_queue_rejected(fn () => museum_import_url_queue_extract($tooManyUrls, $binding, $key), 'count');
$hostileUrl = "https://user:pass@[2001:db8::1]:443/private(a)'b.jpg?sig=SECRET";
$hostileCreated = museum_import_url_queue_extract(['Image' => $hostileUrl . ', next https://münich.example/ö.jpg'], $binding, $key);
$hostilePersisted = json_encode($hostileCreated['cells'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
url_queue_check(is_string($hostilePersisted) && !str_contains($hostilePersisted, 'SECRET') && !str_contains($hostilePersisted, '2001:db8') && !str_contains($hostilePersisted, 'münich'), 'IPv6, userinfo, port, parentheses, apostrophe, IDN, punctuation, and multiple URLs must leave no plaintext suffix');
url_queue_rejected(fn () => museum_import_url_queue_assert_batch_count(MUSEUM_IMPORT_URL_MAX_PER_BATCH + 1), 'count');
$ambiguous = museum_import_url_queue_extract(['Image' => 'broken https://'], $binding, $key);
url_queue_check(!str_contains((string)json_encode($ambiguous['cells'], JSON_UNESCAPED_SLASHES), 'https://'), 'an ambiguous scheme delimiter must be removed rather than persisted');
$delimited = museum_import_url_queue_extract(['Image' => 'https://{SECRET}/x https://"QUOTED"/y'], $binding, $key);
$delimitedJson = (string)json_encode($delimited['cells'], JSON_UNESCAPED_SLASHES);
url_queue_check(!str_contains($delimitedJson, 'SECRET') && !str_contains($delimitedJson, 'QUOTED'), 'brace- and quote-delimited ambiguous URL-like secrets must be consumed rather than left as plaintext suffixes');
$adjacent = museum_import_url_queue_extract(['Image' => 'https://one.example/a,https://two.example/b'], $binding, $key);
url_queue_check(count($adjacent['records']) === 2 && !str_contains((string)json_encode($adjacent['cells'], JSON_UNESCAPED_SLASHES), 'https://'), 'adjacent absolute URLs must each own one record and leave no plaintext');

$references = $created['references'];
museum_import_url_queue_assert_browser_references($created['cells'], $references);
$reordered = $references;
[$reordered[0], $reordered[1]] = [$reordered[1], $reordered[0]];
url_queue_rejected(fn () => museum_import_url_queue_assert_browser_references($created['cells'], $reordered), 'order');
$resubmitted = $created['cells'];
$resubmitted['Title'] .= ' https://attacker.test/swap.jpg';
url_queue_rejected(fn () => museum_import_url_queue_assert_browser_references($resubmitted, $references), 'url');

$retry = museum_import_url_queue_transition($record, 'retry', $leaseToken, static fn (): bool => true);
url_queue_check(($retry['ciphertext'] ?? '') !== '' && ($retry['nonce'] ?? '') !== '' && ($retry['auth_tag'] ?? '') !== '', 'retryable state must retain sole URL ciphertext');
url_queue_rejected(fn () => museum_import_url_queue_transition($record, 'retry', $leaseToken, static fn (): bool => false), 'atomic');
$secondLease = museum_import_url_queue_begin_lease($retry, static fn (): bool => true, static fn (): bool => true);
url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($record, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => false), 'current');
url_queue_check((museum_import_url_queue_decrypt_lease($secondLease['record'], $secondLease['lease_token'], $binding, $key, static fn (): bool => true, static fn (): bool => true)['url'] ?? '') === $plaintextUrls[0], 'only the atomically current worker lease may decrypt');
url_queue_rejected(fn () => museum_import_url_queue_reap_expired_lease($secondLease['record'], static fn (): bool => true), 'expired');
$expiredSecondLease = $secondLease['record'];
$expiredSecondLease['lease_expires_at'] = '2000-01-01 00:00:00';
$reaped = museum_import_url_queue_reap_expired_lease($expiredSecondLease, static fn (): bool => true);
url_queue_check(($reaped['status'] ?? '') === 'retry' && array_key_exists('lease_token_hash', $reaped) && $reaped['lease_token_hash'] === null, 'only an atomic expired-lease reaper may recover an abandoned attempt');
foreach (['ready', 'failed', 'cancelled'] as $terminalStatus) {
    $terminal = museum_import_url_queue_transition($record, $terminalStatus, $leaseToken, static fn (): bool => true);
    url_queue_check(($terminal['status'] ?? '') === $terminalStatus, "{$terminalStatus} transition must be recorded");
    foreach (['ciphertext', 'nonce', 'auth_tag'] as $secretField) {
        url_queue_check(($terminal[$secretField] ?? null) === null, "{$terminalStatus} must destroy {$secretField}");
    }
    url_queue_rejected(fn () => museum_import_url_queue_decrypt_lease($terminal, $leaseToken, $binding, $key, static fn (): bool => true, static fn (): bool => true), 'terminal');
}

$redacted = museum_import_url_queue_redact_text('Failed https://images.example.test/private/a.jpg?secret=yes ' . $references[0]);
foreach (['https://', 'private', 'secret=yes', $references[0]] as $forbidden) {
    url_queue_check(!str_contains($redacted, $forbidden), 'logs, reports and browser errors must redact URL and opaque-reference details');
}

fwrite(STDOUT, "Secure import sole-copy URL queue passed.\n");

// Separators between URL list entries are not part of the downloaded URL.
foreach ([';', '; ', ',', ', ', "\n"] as $separator) {
    $expected=['https://images.example.test/one.jpg','https://images.example.test/two.jpg'];
    $list=museum_import_url_queue_extract(['Images'=>implode($separator,$expected)],$binding,$key);
    url_queue_check(count($list['records'])===2, 'two separated links remain two queue records');
    foreach($list['records'] as $i=>$queued) {
        $lease=museum_import_url_queue_begin_lease($queued,static fn()=>true,static fn()=>true);
        $decoded=museum_import_url_queue_decrypt_lease($lease['record'],$lease['lease_token'],$binding,$key,static fn()=>true,static fn()=>true);
        url_queue_check($decoded['url']===$expected[$i], 'URL list delimiter must not enter encrypted URL');
    }
}
foreach (['https://images.example.test/a;b,c.jpg?x=a;b,c&signed=1;', 'https://images.example.test/a.jpg,', 'https://images.example.test/a%3Bb%2Cc.jpg'] as $url) {
    $list=museum_import_url_queue_extract(['Images'=>$url],$binding,$key);
    $lease=museum_import_url_queue_begin_lease($list['records'][0],static fn()=>true,static fn()=>true);
    $decoded=museum_import_url_queue_decrypt_lease($lease['record'],$lease['lease_token'],$binding,$key,static fn()=>true,static fn()=>true);
    url_queue_check($decoded['url']===$url, 'valid standalone URL punctuation remains byte exact');
}

require_once dirname(__DIR__).'/public/app/import_provider_contract.php';
$one='https://images.example.test/one.jpg';$two='https://images.example.test/two.jpg';
$providerLists=[
    museum_import_transform_wix(['handle','fieldType','name','media'],[['work','PRODUCT','Work',$one],['work','MEDIA','',$two]])[0][3],
    museum_import_transform_shopify(['Handle','Title','Image Src'],[['work','Work',$one],['work','',$two]])[0][2],
    museum_import_transform_arternal(['imgurl','alternateviewurl'],[[$one,$two]])[0][0],
    museum_import_transform_woocommerce(['Type','Name','Images'],[['simple','Work',$one.', '.$two]])[0][2],
];
foreach($providerLists as $images) {
    $queued=museum_import_url_queue_extract(['Images'=>$images],$binding,$key);
    url_queue_check(array_column($queued['records'],'url_sha256')===[hash('sha256',$one),hash('sha256',$two)], 'actual provider grouped images queue exact download URLs in source order');
}
