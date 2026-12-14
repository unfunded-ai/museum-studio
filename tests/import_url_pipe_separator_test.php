<?php
declare(strict_types=1);
require __DIR__ . '/../public/app/import_url_queue.php';

function pipe_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
}

$key = random_bytes(32);
$binding = ['product'=>'studio', 'tenant_id'=>41, 'batch_id'=>73, 'user_id'=>19,
    'matrix_row_id'=>'AA-CSV-2026-09-ARTWORK', 'source_row_number'=>2,
    'preview_fingerprint'=>hash('sha256', 'pipe regression')];
$urls = ['https://images.example.test/front.jpg?sig=a%7Cb', 'https://images.example.test/detail.png'];
foreach (['|', ' | ', ',', ';', "\n"] as $separator) {
    $created = museum_import_url_queue_extract(['Image URL'=>implode($separator, $urls)], $binding, $key);
    pipe_check(count($created['records']) === 2, 'both images must reach the encrypted queue');
    foreach ($created['records'] as $index => $record) {
        $lease = museum_import_url_queue_begin_lease($record, static fn (): bool=>true, static fn (): bool=>true);
        $decoded = museum_import_url_queue_decrypt_lease($lease['record'], $lease['lease_token'], $binding, $key, static fn (): bool=>true, static fn (): bool=>true);
        pipe_check($decoded['url'] === $urls[$index], 'image address must exclude the separator and retain image order');
    }
    pipe_check(!str_contains(json_encode($created['cells']), 'images.example.test'), 'raw image addresses must remain encrypted');
}
$single = 'https://images.example.test/image.jpg?value=a|b,c;d&encoded=%7C';
$created = museum_import_url_queue_extract(['Image URL'=>$single], $binding, $key);
pipe_check(count($created['records']) === 1, 'punctuation within one address must not split it');
$lease = museum_import_url_queue_begin_lease($created['records'][0], static fn (): bool=>true, static fn (): bool=>true);
$decoded = museum_import_url_queue_decrypt_lease($lease['record'], $lease['lease_token'], $binding, $key, static fn (): bool=>true, static fn (): bool=>true);
pipe_check($decoded['url'] === $single, 'punctuation within one address must remain exact');
echo "PASS: pipe-separated image links preserve exact addresses, order and encryption.\n";
