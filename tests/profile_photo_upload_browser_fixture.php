<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const PROFILE_PHOTO_TEST_ROOT = '/tmp/museum-profile-photo-browser';

function config(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'app_key' => str_repeat('profile-fixture-key-', 4),
        'media.storage_path' => PROFILE_PHOTO_TEST_ROOT . '/private-media',
        default => $default,
    };
}

function public_path(string $path = ''): string
{
    return rtrim(PROFILE_PHOTO_TEST_ROOT, '/') . ($path === '' ? '' : '/' . ltrim($path, '/'));
}

require dirname(__DIR__) . '/public/app/media.php';
require dirname(__DIR__) . '/public/app/artworks.php';

$asset = basename((string) ($_GET['asset'] ?? ''));
if ($asset !== '') {
    $path = PROFILE_PHOTO_TEST_ROOT . '/private-media/99/profile/' . $asset;
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/png');
    readfile($path);
    exit;
}

$cleanup = basename((string) ($_GET['cleanup'] ?? ''));
if ($cleanup !== '') {
    $path = PROFILE_PHOTO_TEST_ROOT . '/private-media/99/profile/' . $cleanup;
    if (is_file($path)) unlink($path);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'clean';
    exit;
}

$status = 'ready';
$message = '';
$storedName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $normalized = normalize_upload($_FILES['profile_photo'] ?? []);
        $stored = store_profile_photo(99, $normalized);
        $storedPath = (string) ($stored['path'] ?? '');
        $storedName = basename($storedPath);
        $status = is_file(media_absolute_path($storedPath)) ? 'stored' : 'missing';
    } catch (Throwable $error) {
        http_response_code(422);
        $status = 'error';
        $message = $error->getMessage();
    }
}
?><!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body>
  <form method="post" enctype="multipart/form-data">
    <input data-profile-photo-input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp">
    <button type="submit">Save photo</button>
  </form>
  <div data-upload-status="<?=htmlspecialchars($status, ENT_QUOTES)?>" data-file-name="<?=htmlspecialchars($storedName, ENT_QUOTES)?>"><?=htmlspecialchars($message, ENT_QUOTES)?></div>
  <?php if ($status === 'stored'): ?><img data-saved-photo alt="Saved portrait" src="?asset=<?=rawurlencode($storedName)?>"><?php endif ?>
</body>
</html>
