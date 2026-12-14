<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

$GLOBALS['studio_ops_config'] = [
    'app_key' => str_repeat('media-contract-key-', 4),
    'media' => ['storage_path' => sys_get_temp_dir() . '/museum-media-contract'],
];

function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['studio_ops_config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) return $default;
        $value = $value[$part];
    }
    return $value;
}

function public_path(string $path = ''): string
{
    $base = dirname(__DIR__) . '/public';
    return $path === '' ? $base : $base . '/' . ltrim($path, '/\\');
}

require dirname(__DIR__) . '/public/app/media.php';

function media_contract(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$private = media_private_relative_path(17, 'artworks/91', 'jpg');
media_contract(preg_match('~^private/17/artworks/91/[a-f0-9]{40}\.jpg$~D', $private) === 1, 'Private artwork paths are tenant-scoped and random.');
media_contract(str_starts_with(media_absolute_path($private), rtrim((string) config('media.storage_path'), '/\\')), 'Private paths resolve below the configured non-public root.');
$wallPrivate = media_private_relative_path(17, 'wall-views/' . str_repeat('a', 48), 'png');
media_contract(preg_match('~^private/17/wall-views/[a-f0-9]{48}/[a-f0-9]{40}\.png$~D', $wallPrivate) === 1, 'Private wall-view paths are tenant and token scoped.');
media_contract(str_starts_with(media_absolute_path($wallPrivate), rtrim((string) config('media.storage_path'), '/\\')), 'Private wall-view paths resolve below the configured non-public root.');

foreach (['../secret.jpg', 'private/17/../../secret.jpg', 'uploads/17/../secret.jpg', '/etc/passwd'] as $unsafe) {
    try {
        media_absolute_path($unsafe);
        throw new RuntimeException('Unsafe path was accepted: ' . $unsafe);
    } catch (InvalidArgumentException) {
    }
}

$signature = media_artwork_signature(55, '2026-09-13 12:00:00', 'private/17/artworks/91/image.jpg');
media_contract(strlen($signature) === 43, 'Artwork URL signatures use a full 256-bit URL-safe MAC.');
media_contract(media_verify_artwork_signature(55, '2026-09-13 12:00:00', 'private/17/artworks/91/image.jpg', $signature), 'Valid media signatures verify.');
media_contract(!media_verify_artwork_signature(56, '2026-09-13 12:00:00', 'private/17/artworks/91/image.jpg', $signature), 'A signature cannot be moved to another database row.');

$source = file_get_contents(dirname(__DIR__) . '/public/app/artworks.php');
media_contract(is_string($source) && str_contains($source, 'media_store_uploaded_image'), 'Artwork uploads pass through the decoding and re-encoding pipeline.');
media_contract(!str_contains($source, "'uploads/' . \$studioId"), 'New artwork uploads are not written into the public web root.');

$htaccess = file_get_contents(dirname(__DIR__) . '/public/uploads/.htaccess');
media_contract(is_string($htaccess) && str_contains($htaccess, 'Require all denied'), 'Legacy public uploads are denied by Apache.');
$index = file_get_contents(dirname(__DIR__) . '/public/studio/index.php');
media_contract(is_string($index) && str_contains($index, "\$page === 'media'"), 'The authorized media delivery route is registered before login is required.');
media_contract(str_contains($index, "\$page === 'media-wall-view'"), 'Saved wall-view thumbnails need an authenticated media route.');
$mediaSource = file_get_contents(dirname(__DIR__) . '/public/app/media.php');

$wallViews = file_get_contents(dirname(__DIR__) . '/public/app/wall_views.php');
$modules = file_get_contents(dirname(__DIR__) . '/public/app/modules.php');
media_contract(is_string($wallViews) && str_contains($wallViews, "media_store_uploaded_image(\$studioId, 'wall-views/'"), 'Wall-view uploads must use the private image pipeline.');
media_contract(is_string($modules) && str_contains($modules, 'media_wall_view_url('), 'Artist messages must not render a raw wall-view storage path.');

$migration = file_get_contents(dirname(__DIR__) . '/public/app/private_media_migration.php');
media_contract(is_string($migration) && str_contains($migration, 'hash_file'), 'Legacy migration verifies each private copy.');
media_contract(str_contains($migration, 'FOR UPDATE') && str_contains($migration, 'queue_media_cleanup'), 'Legacy migration switches one locked database row at a time and queues old-file cleanup.');
media_contract(str_contains($migration, 'artwork_wall_views') && str_contains($migration, "'wall-views/'"), 'Legacy wall-view images must migrate out of the web root.');

if(function_exists('imagecreatetruecolor')){
    $source=tempnam(sys_get_temp_dir(),'museum-media-source-');$image=imagecreatetruecolor(3,2);imagefill($image,0,0,imagecolorallocate($image,120,80,40));imagejpeg($image,$source,90);imagedestroy($image);file_put_contents($source,'SECRET_TRAILING_METADATA',FILE_APPEND);
    $stored=media_store_uploaded_image(17,'artworks/91',['tmp_name'=>$source,'mime'=>'image/jpeg']);$safeBytes=(string)file_get_contents($stored['absolute_path']);
    media_contract(!str_contains($safeBytes,'SECRET_TRAILING_METADATA'),'Decoded artwork output retained metadata or appended payload bytes.');
    media_contract($stored['width']===3&&$stored['height']===2&&$stored['mime']==='image/jpeg','Safe derivative dimensions or MIME are wrong.');
    unlink($source);unlink($stored['absolute_path']);
}

echo "Studio private-media contract tests passed.\n";
