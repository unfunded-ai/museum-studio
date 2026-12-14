<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $contents = file_get_contents($root . '/' . $path);
    if (!is_string($contents)) throw new RuntimeException("Could not read {$path}.");
    return $contents;
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$index = $read('public/studio/index.php');
$bootstrap = $read('public/app/bootstrap.php');
$record = $read('public/app/record.php');
$gallery = $read('public/app/public_gallery.php');
$css = $read('public/assets/app.css');
$schema = $read('public/app/schema.php');

$assert(!is_file($root . '/public/app/commissions.php'), 'The retired Commission Requests runtime was restored.');
$assert(!is_file($root . '/docs/SUPPORT_COMMISSION_REQUESTS_2026-08-26.md'), 'The retired Commission Requests handbook was restored.');
foreach (['public-commission', "url('commissions')", '>Commissions<'] as $token) {
    $assert(!str_contains($index, $token), "A retired route or navigation entry was restored: {$token}");
}
foreach (['commissions.php', 'commission_requests_enabled'] as $token) {
    $assert(!str_contains($bootstrap . $record . $gallery, $token), "Retired product plumbing was restored: {$token}");
}
foreach (['Commission something similar', 'Save commission setting', 'store-commission', '.commission-public', '.commission-admin-layout'] as $token) {
    $assert(!str_contains($record . $gallery . $css, $token), "A retired interface surface was restored: {$token}");
}
$assert(str_contains($schema, '0012_artist_commission_requests'), 'The backward-compatible dormant migration must remain non-destructively applied.');

echo "Retired Commission Requests contract passed.\n";
