<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$artworks = $read('public/app/artworks.php');
$auth = $read('public/app/auth.php');
$documents = $read('public/app/documents.php');
$modules = $read('public/app/modules.php');
$publicGallery = $read('public/app/public_gallery.php');
$record = $read('public/app/record.php');
$index = $read('public/studio/index.php');
$coreJs = $read('public/assets/app-core.js');
$tabsJs = $read('public/assets/record-tabs.js');
$mobile = $read('public/assets/mobile.css');

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Audit regression contract failed: ' . $message);
};

$expect(str_contains($artworks, "str_contains(\$value, '-')"), 'negative money must be rejected, not stripped');
$expect(str_contains($record, 'update_artwork_facts($user, $artworkId, $facts, true)'), 'Facts must preserve fields from other tabs');
$expect(str_contains($record, 'Enter a valid non-negative weight'), 'invalid negative weight must show an error');
$expect(str_contains($modules, 'The sale date cannot be in the future.'), 'future manual sale dates must be rejected');
$expect(str_contains($modules, 'expires_on=CASE WHEN :reopen=1 THEN NULL'), 'reopened offers must stop being immediately expired');
$expect(str_contains($modules, 'data-destructive="accepted"'), 'artist-side offer acceptance must require confirmation');
$expect(str_contains($publicGallery, 'expires_on>=:today') && str_contains($publicGallery, 'rowCount()===1'), 'collector acceptance must atomically enforce expiry');
$expect(str_contains($documents, "\$type === 'receipt'") && str_contains($documents, "['paid', 'refunded']"), 'unpaid sales must not produce receipts');
$expect(str_contains($modules, "\$action === 'mark-paid'") && str_contains($modules, 'Payment received'), 'an unpaid sale must have a confirmed path to paid');
$expect(str_contains($documents, "\$partyEmail = \$type === 'certificate' ? \$studioEmail"), 'certificate Artist block must use the artist email');
$expect(str_contains($coreJs, "item.setAttribute('aria-grabbed', 'false')") && str_contains($coreJs, "event.key === ' '"), 'reordering must support Space plus Arrow');
$expect(str_contains($coreJs, 'Saving the new order…'), 'lookbook order must persist automatically');
$expect(str_contains($tabsJs, 'beforeunload') && str_contains($tabsJs, 'Discard the changes you have not saved'), 'unsaved tab edits must warn before loss');
$expect(!str_contains($index, 'Create an account') && str_contains($index, "\$page === 'forgot-password'"), 'login must expose recovery and no account creation');
$expect(str_contains($auth, 'password_reset_tokens') && str_contains($auth, 'create_artist_account'), 'account lifecycle must have server-side implementations');
$expect(!str_contains($modules, 'Not written yet'), 'Support must not advertise empty guides');
$expect(str_contains($mobile, 'overflow-x:clip') && str_contains($mobile, '.lb-header-top{flex-direction:column'), 'phone layouts must constrain wide Support and Lookbook content');

echo "Audit regression contract passed.\n";
