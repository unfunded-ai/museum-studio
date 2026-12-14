<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__.'/private_data.php';
require_once __DIR__.'/sample_benchmark.php';

const STUDIO_MEDIA_MAX_PIXELS = 40000000;
const STUDIO_MEDIA_MAX_DIMENSION = 12000;

function media_storage_root(): string
{
    $configured = trim((string) config('media.storage_path', ''));
    return rtrim($configured !== '' ? $configured : private_data_path('studio-media'), '/\\');
}

function media_private_relative_path(int $studioId, string $area, string $extension): string
{
    $area = trim(str_replace('\\', '/', $area), '/');
    $extension = strtolower(trim($extension, ". \t\r\n"));
    if ($studioId < 1 || preg_match('~^[a-z0-9][a-z0-9_-]*(?:/[a-z0-9_-]+)*$~D', $area) !== 1 || !in_array($extension, ['jpg', 'png', 'webp'], true)) {
        throw new InvalidArgumentException('The private image destination is not valid.');
    }
    return 'private/' . $studioId . '/' . $area . '/' . bin2hex(random_bytes(20)) . '.' . $extension;
}

function media_absolute_path(string $storagePath): string
{
    $path = trim(str_replace('\\', '/', $storagePath));
    if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0") || str_contains('/' . $path . '/', '/../')) {
        throw new InvalidArgumentException('The image path is not valid.');
    }
    if (preg_match('~^private/[1-9][0-9]*/(?:artworks/[1-9][0-9]*|profile|wall-views/[a-f0-9]{48}|replies)/[a-f0-9]{40}\.(?:jpg|png|webp)$~D', $path) === 1) {
        return media_storage_root() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, substr($path, strlen('private/')));
    }
    if (preg_match('~^(?:uploads/[1-9][0-9]*/(?:[1-9][0-9]*|profile|wall-views/[a-f0-9]{48})/[A-Za-z0-9._-]+|assets/signup-samples/[A-Za-z0-9._/-]+)$~D', $path) === 1) {
        return public_path($path);
    }
    throw new InvalidArgumentException('The image path is outside Studio media storage.');
}

function media_mac(string $purpose, string $payload): string
{
    $key = (string) config('app_key', '');
    if (strlen($key) < 32) throw new RuntimeException('Studio media signing is not configured.');
    return rtrim(strtr(base64_encode(hash_hmac('sha256', $purpose . "\0" . $payload, $key, true)), '+/', '-_'), '=');
}

function media_artwork_signature(int $imageId, string $createdAt, string $storagePath): string
{
    return media_mac('artwork-image-v1', $imageId . '|' . $createdAt . '|' . $storagePath);
}

function media_verify_artwork_signature(int $imageId, string $createdAt, string $storagePath, string $provided): bool
{
    return $provided !== '' && hash_equals(media_artwork_signature($imageId, $createdAt, $storagePath), $provided);
}

function media_artwork_url(array $image, array $context = []): string
{
    $id = (int) ($image['id'] ?? 0);
    $path = (string) ($image['storage_path'] ?? '');
    $created = (string) ($image['created_at'] ?? '');
    if ($id < 1 || $path === '') return '';
    $params = ['id' => $id, 'token' => media_artwork_signature($id, $created, $path)];
    $lookbook = trim((string) ($context['lookbook'] ?? ''));
    if (preg_match('/^[a-f0-9]{48}$/D', $lookbook) === 1) $params['lookbook'] = $lookbook;
    return url('media', $params);
}

/** Resolve legacy view models that only contain storage_path without exposing it. */
function media_artwork_url_for_path(string $path, array $context = []): string
{
    $path = trim($path);
    if ($path === '') return '';
    $samplePath=str_starts_with($path, 'assets/signup-samples/');
    $studioId=(int)($context['studio_id']??0);
    if($samplePath&&$studioId<1)return '';
    $viewer=$samplePath&&function_exists('current_user')?current_user():null;
    $owner=is_array($viewer)&&(int)($viewer['studio_id']??0)===$studioId;
    $cacheKey = ($owner?'owner':'public') . '|' . $studioId . '|' . $path . '|' . (string) ($context['lookbook'] ?? '');
    static $cache = [];
    if (array_key_exists($cacheKey, $cache)) return $cache[$cacheKey];
    try {
        $query = db()->prepare('SELECT i.id,i.storage_path,i.created_at FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE i.storage_path=?'.($samplePath?' AND a.studio_id=?'.($owner?'':' AND a.deleted_at IS NULL'):'').($samplePath?" ORDER BY CASE WHEN a.deleted_at IS NULL THEN 0 ELSE 1 END,CASE WHEN a.record_status='published' AND a.public_site_visible=1 AND a.catalogue_status='active' AND i.is_public=1 THEN 0 ELSE 1 END,i.id LIMIT 1":' ORDER BY i.id LIMIT 1'));
        $query->execute($samplePath?[$path,$studioId]:[$path]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $cache[$cacheKey] = is_array($row) ? media_artwork_url($row, $context) : '';
    } catch (Throwable) {
        return $cache[$cacheKey] = '';
    }
}

function media_profile_signature(int $studioId, string $storagePath): string
{
    return media_mac('profile-image-v1', $studioId . '|' . $storagePath);
}

function media_profile_url(int $studioId, string $storagePath): string
{
    if ($studioId < 1 || trim($storagePath) === '') return '';
    return url('media-profile', ['studio' => $studioId, 'token' => media_profile_signature($studioId, $storagePath)]);
}

function media_decode_setting_path(mixed $stored): string
{
    if ($stored === null || $stored === false) return '';
    $raw = trim((string) $stored);
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE) return is_string($decoded) ? trim($decoded) : '';
    return $raw;
}

function media_wall_view_signature(int $viewId, string $createdAt, string $storagePath): string
{
    return media_mac('wall-view-image-v1', $viewId . '|' . $createdAt . '|' . $storagePath);
}

function media_wall_view_url(array $view, bool $includeCapability = false): string
{
    $id = (int) ($view['wall_view_id'] ?? $view['id'] ?? 0);
    $path = trim((string) ($view['wall_view_room_image'] ?? $view['room_image_path'] ?? ''));
    $created = (string) ($view['wall_view_created_at'] ?? $view['created_at'] ?? '');
    if ($id < 1 || $path === '') return '';
    $params = ['id' => $id, 'token' => media_wall_view_signature($id, $created, $path)];
    $capability = trim((string) ($view['public_token'] ?? ''));
    if ($includeCapability && preg_match('/^[a-f0-9]{48}$/D', $capability) === 1) $params['view'] = $capability;
    return url('media-wall-view', $params);
}

function media_route_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'Image not found.';
    exit;
}

function media_matches_hosted_studio(int $studioId): bool
{
    $hostStudioId=(int)($GLOBALS['microsite_hosted_studio_id']??0);
    return $hostStudioId<1||$hostStudioId===$studioId;
}

/**
 * Press day (23 Oct 2026): nginx sends the photo file itself after PHP has checked who may see it,
 * so a slow phone downloading a large photo no longer holds a PHP worker. Only active after the
 * "Photo delivery" workflow has set up nginx and written media-accel.json into the private data folder.
 * The internal addresses only work when PHP names them; visitors cannot open them directly.
 */
function media_accel_prefix(string $kind): ?string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $file = private_data_path('media-accel.json');
        if (is_file($file) && !is_link($file)) {
            $decoded = json_decode((string) @file_get_contents($file), true);
            if (is_array($decoded)) $map = $decoded;
        }
    }
    $prefix = $map[$kind] ?? null;
    return is_string($prefix) && preg_match('~^/__[a-z_]{3,40}/$~D', $prefix) === 1 ? $prefix : null;
}

/** The internal nginx address for a private Studio media file, or null to send it from PHP. */
function media_accel_location(string $storagePath): ?string
{
    $prefix = media_accel_prefix('studio_media');
    if ($prefix === null || !str_starts_with($storagePath, 'private/')) return null;
    if (preg_match('~^private/[1-9][0-9]*/(?:artworks/[1-9][0-9]*|profile|wall-views/[a-f0-9]{48}|replies)/[a-f0-9]{40}(?:\.w(?:640|1600))?\.(?:jpg|png|webp)$~D', $storagePath) !== 1) return null;
    return $prefix . substr($storagePath, strlen('private/'));
}

/** Public photos may be kept by caches and browsers up to 10 minutes. */
const STUDIO_PUBLIC_MEDIA_SECONDS = 600;

function media_send_file(string $storagePath, bool $public): never
{
    try {
        $file = media_absolute_path($storagePath);
    } catch (InvalidArgumentException) {
        media_route_not_found();
    }
    if (!is_file($file) || !is_readable($file)) media_route_not_found();
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) media_route_not_found();
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="image.' . ($mime === 'image/jpeg' ? 'jpg' : substr($mime, 6)) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . ($public ? 'public, max-age=' . STUDIO_PUBLIC_MEDIA_SECONDS : 'private, no-store'));
    $accel = media_accel_location($storagePath);
    if ($accel !== null) {
        header('X-Accel-Redirect: ' . $accel);
        exit;
    }
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
    exit;
}

function media_handle_artwork_route(): never
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') media_route_not_found();
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $token = trim((string) ($_GET['token'] ?? ''));
    if (!$id) media_route_not_found();
    $query = db()->prepare("SELECT i.id,i.artwork_id,i.storage_path,i.created_at,i.is_public,a.studio_id,a.deleted_at,a.record_status,a.catalogue_status,a.public_site_visible,a.is_sample,s.status studio_status FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id JOIN studios s ON s.id=a.studio_id WHERE i.id=? LIMIT 1");
    $query->execute([(int) $id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !media_matches_hosted_studio((int) $row['studio_id']) || !media_verify_artwork_signature((int) $row['id'], (string) $row['created_at'], (string) $row['storage_path'], $token)) media_route_not_found();
    $access = media_artwork_access($row, current_user());
    if (!$access['allowed'] && media_lookbook_allows_artwork((int) $row['id'], trim((string) ($_GET['lookbook'] ?? '')))) {
        $access = ['owner' => false, 'public' => false, 'allowed' => true];
    }
    if (!$access['allowed']) media_route_not_found();
    media_send_file((string) $row['storage_path'], $access['public'] && !$access['owner']);
}

function media_lookbook_allows_artwork(int $imageId, string $lookbookToken): bool
{
    if ($imageId < 1 || preg_match('/^[a-f0-9]{48}$/D', $lookbookToken) !== 1) return false;
    $query = db()->prepare("SELECT 1 FROM artwork_images i
        JOIN artworks a ON a.id=i.artwork_id AND a.deleted_at IS NULL AND a.is_sample=0
        JOIN lookbook_items li ON li.artwork_id=a.id
        JOIN lookbooks l ON l.id=li.lookbook_id AND l.studio_id=a.studio_id AND l.status='published'
        JOIN studios s ON s.id=a.studio_id AND s.status='active'
        WHERE i.id=? AND l.public_token=? LIMIT 1");
    $query->execute([$imageId, $lookbookToken]);
    if(!$query->fetchColumn())return false;
    $art=db()->prepare('SELECT a.* FROM artworks a JOIN artwork_images i ON i.artwork_id=a.id WHERE i.id=?');$art->execute([$imageId]);$row=$art->fetch(PDO::FETCH_ASSOC);
    return is_array($row)&&!sample_artwork_is_sample($row);
}

function media_artwork_access(array $row, ?array $viewer): array
{
    $owner = is_array($viewer) && (int) ($viewer['studio_id'] ?? 0) === (int) ($row['studio_id'] ?? 0);
    $sample=!empty($row['is_sample'])||sample_media_path_is_sample((string)($row['storage_path']??''));
    if(!$sample&&!empty($row['artwork_id'])&&function_exists('db'))$sample=sample_artwork_has_sample_media(db(),(int)$row['studio_id'],(int)$row['artwork_id']);
    $public = (string) ($row['studio_status'] ?? '') === 'active' && ($row['deleted_at'] ?? null) === null && (int) ($row['is_public'] ?? 0) === 1
        && (!$sample || showcase_sample_publication_allowed((int) ($row['studio_id'] ?? 0))) && (string) ($row['record_status'] ?? '') === 'published'
        && (string) ($row['catalogue_status'] ?? '') === 'active' && (int) ($row['public_site_visible'] ?? 0) === 1;
    return ['owner' => $owner, 'public' => $public, 'allowed' => $owner || $public];
}

function media_profile_is_published(int $studioId): bool
{
    try {
        $query = db()->prepare("SELECT COUNT(*) FROM microsite_sites m JOIN studios s ON s.id=m.studio_id WHERE m.studio_id=? AND s.status='active' AND m.published_json IS NOT NULL AND m.published_json LIKE '%\"kind\":\"portrait\"%'");
        $query->execute([$studioId]);
        return (int) $query->fetchColumn() > 0;
    } catch (Throwable) {
        return false;
    }
}

function media_handle_profile_route(): never
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') media_route_not_found();
    $studioId = filter_var($_GET['studio'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$studioId) media_route_not_found();
    $query = db()->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='profile_photo_path' LIMIT 1");
    $query->execute([(int) $studioId]);
    $path = media_decode_setting_path($query->fetchColumn());
    $token = trim((string) ($_GET['token'] ?? ''));
    if ($path === '' || $token === '' || !hash_equals(media_profile_signature((int) $studioId, $path), $token)) media_route_not_found();
    $viewer = current_user();
    $owner = is_array($viewer) && (int) ($viewer['studio_id'] ?? 0) === (int) $studioId;
    $public = media_profile_is_published((int) $studioId);
    if(!$owner&&!showcase_sample_publication_allowed((int)$studioId)&&sample_media_path_is_sample($path))media_route_not_found();
    if (!$owner && !$public) media_route_not_found();
    media_send_file($path, $public && !$owner);
}

function media_handle_wall_view_route(): never
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') media_route_not_found();
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) media_route_not_found();
    $query = db()->prepare('SELECT id,studio_id,public_token,room_image_path,created_at FROM artwork_wall_views WHERE id=? LIMIT 1');
    $query->execute([(int) $id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    $viewer = current_user();
    $token = trim((string) ($_GET['token'] ?? ''));
    $owner = is_array($viewer) && (int) ($viewer['studio_id'] ?? 0) === (int) ($row['studio_id'] ?? 0);
    $viewCapability = trim((string) ($_GET['view'] ?? ''));
    $collector = is_array($row) && preg_match('/^[a-f0-9]{48}$/D', $viewCapability) === 1
        && hash_equals((string) $row['public_token'], $viewCapability);
    if (!is_array($row) || !media_matches_hosted_studio((int) $row['studio_id']) || (!$owner && !$collector)
        || $token === '' || !hash_equals(media_wall_view_signature((int) $row['id'], (string) $row['created_at'], (string) $row['room_image_path']), $token)) {
        media_route_not_found();
    }
    media_send_file((string) $row['room_image_path'], false);
}

function media_store_uploaded_image(int $studioId, string $area, array $upload): array
{
    $mime = (string) ($upload['mime'] ?? '');
    $tmp = (string) ($upload['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) throw new InvalidArgumentException('The uploaded image could not be read.');
    $inputBytes=filesize($tmp);if($inputBytes===false||$inputBytes<1||$inputBytes>10*1024*1024)throw new InvalidArgumentException('Every image must be 10 MB or smaller.');
    $rawBytes=file_get_contents($tmp);
    if($rawBytes===false)throw new InvalidArgumentException('The uploaded image could not be read.');
    if(sample_media_bytes_are_sample($rawBytes))throw new InvalidArgumentException('This is sample artwork. Upload a photograph of your own work instead.');
    unset($rawBytes);
    if (in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
        if (!class_exists('Imagick') || !in_array('HEIC', Imagick::queryFormats('HEIC'), true)) throw new InvalidArgumentException('HEIC is not supported by this server yet. Convert this image to JPG and try again.');
        $extension = 'jpg';
    } else {
        $extension = match ($mime) {'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => throw new InvalidArgumentException('Use a JPG, PNG or WebP image.')};
    }
    $relative = media_private_relative_path($studioId, $area, $extension);
    $destination = media_absolute_path($relative);
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('The private image folder could not be created.');
    $partial = $destination . '.partial';
    try {
        if ($extension === 'jpg' && str_starts_with($mime, 'image/hei')) {
            $probe=new Imagick();$probe->pingImage($tmp);$probeWidth=$probe->getImageWidth();$probeHeight=$probe->getImageHeight();$probe->clear();
            if($probeWidth<1||$probeHeight<1||$probeWidth*$probeHeight>STUDIO_MEDIA_MAX_PIXELS||max($probeWidth,$probeHeight)>STUDIO_MEDIA_MAX_DIMENSION)throw new InvalidArgumentException('Images must be no more than 40 megapixels or 12,000 pixels on one side.');
            $image = new Imagick($tmp);
            $image->setIteratorIndex(0);
            $image->autoOrient();
            $image->stripImage();
            if ($image->getImageWidth() * $image->getImageHeight() > STUDIO_MEDIA_MAX_PIXELS) throw new InvalidArgumentException('Images must be 40 megapixels or smaller.');
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(90);
            if (!$image->writeImage($partial)) throw new RuntimeException('The image could not be safely stored.');
            $width = $image->getImageWidth(); $height = $image->getImageHeight();
            $image->clear();
        } else {
            if (!function_exists('imagecreatefromstring')) throw new RuntimeException('The image safety service is unavailable.');
            $probe=@getimagesize($tmp);$probeWidth=(int)($probe[0]??0);$probeHeight=(int)($probe[1]??0);
            if($probeWidth<1||$probeHeight<1||$probeWidth*$probeHeight>STUDIO_MEDIA_MAX_PIXELS||max($probeWidth,$probeHeight)>STUDIO_MEDIA_MAX_DIMENSION)throw new InvalidArgumentException('Images must be no more than 40 megapixels or 12,000 pixels on one side.');
            $bytes = file_get_contents($tmp);
            $source = $bytes === false ? false : @imagecreatefromstring($bytes);
            if (!$source) throw new InvalidArgumentException('The selected file is not a readable image.');
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $orientation = (int) (@exif_read_data($tmp)['Orientation'] ?? 1);
                if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($source, in_array($orientation, [4, 5], true) ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
                $angle = match ($orientation) {3 => 180, 5, 6 => -90, 7, 8 => 90, default => 0};
                if ($angle !== 0 && ($rotated = imagerotate($source, $angle, 0)) !== false) { imagedestroy($source); $source = $rotated; }
            }
            $width = imagesx($source); $height = imagesy($source);
            if ($width < 1 || $height < 1 || $width * $height > STUDIO_MEDIA_MAX_PIXELS || max($width, $height) > STUDIO_MEDIA_MAX_DIMENSION) {
                imagedestroy($source);
                throw new InvalidArgumentException('Images must be no more than 40 megapixels or 12,000 pixels on one side.');
            }
            $ok = match ($extension) {
                'jpg' => imagejpeg($source, $partial, 90),
                'png' => imagepng($source, $partial, 6),
                'webp' => function_exists('imagewebp') && imagewebp($source, $partial, 90),
            };
            imagedestroy($source);
            if (!$ok) throw new RuntimeException('The image could not be safely stored.');
        }
        if (!rename($partial, $destination)) throw new RuntimeException('The image could not be moved into private storage.');
        @chmod($destination, 0640);
        $actualMime = (new finfo(FILEINFO_MIME_TYPE))->file($destination) ?: '';
        $dimensions = @getimagesize($destination);
        if (!is_array($dimensions) || !in_array($actualMime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw new RuntimeException('The stored image did not pass its final safety check.');
        return ['path' => $relative, 'mime' => $actualMime, 'size' => filesize($destination), 'width' => (int) $dimensions[0], 'height' => (int) $dimensions[1], 'absolute_path' => $destination];
    } catch (Throwable $exception) {
        if (is_file($partial)) @unlink($partial);
        if (is_file($destination)) @unlink($destination);
        throw $exception;
    }
}

function queue_media_cleanup(PDO $pdo, int $studioId, string $storagePath, string $reason): void
{
    $path = trim($storagePath);
    if ($path === '' || str_starts_with($path, 'assets/signup-samples/')) return;
    media_absolute_path($path);
    $statement = $pdo->prepare("INSERT INTO media_cleanup_jobs (studio_id,storage_path,reason,status,created_at) VALUES (?,?,?,'pending',UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE status=IF(status='completed','pending',status),last_error=NULL");
    $statement->execute([$studioId, $path, substr($reason, 0, 64)]);
}

function media_discard_uncommitted(PDO $pdo, int $studioId, string $storagePath, string $reason): void
{
    try {
        $file = media_absolute_path($storagePath);
        if (!is_file($file) || @unlink($file)) return;
        queue_media_cleanup($pdo, $studioId, $storagePath, $reason);
    } catch (Throwable $exception) {
        error_log('Studio media cleanup could not be journaled: ' . $exception->getMessage());
    }
}

/** Coordinate backup reads with deferred file deletion. Call media_maintenance_unlock() in finally. */
function media_maintenance_lock(int $operation): mixed
{
    $lockPath = dirname(media_storage_root()) . DIRECTORY_SEPARATOR . '.studio-media-maintenance.lock';
    if (!is_dir(dirname($lockPath)) && !mkdir(dirname($lockPath), 0750, true) && !is_dir(dirname($lockPath))) {
        throw new RuntimeException('The private media maintenance lock could not be created.');
    }
    $handle = fopen($lockPath, 'c+b');
    if ($handle === false || !flock($handle, $operation)) {
        if (is_resource($handle)) fclose($handle);
        throw new RuntimeException('The private media maintenance lock could not be acquired.');
    }
    @chmod($lockPath, 0640);
    return $handle;
}

function media_maintenance_unlock(mixed $handle): void
{
    if (!is_resource($handle)) return;
    flock($handle, LOCK_UN);
    fclose($handle);
}

function run_media_cleanup_jobs(PDO $pdo, int $limit = 25): array
{
    $lock = media_maintenance_lock(LOCK_EX);
    try {
        $limit = max(1, min(100, $limit));
        $jobs = $pdo->query("SELECT id,studio_id,storage_path FROM media_cleanup_jobs WHERE status='pending' ORDER BY created_at,id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC);
        $result = ['completed' => 0, 'deferred' => 0];
        foreach ($jobs as $job) {
            try {
                $references = $pdo->prepare('SELECT COUNT(*) FROM artwork_images WHERE storage_path=?');
                $references->execute([$job['storage_path']]);
                $settings = $pdo->prepare("SELECT COUNT(*) FROM studio_settings WHERE studio_id=? AND setting_key='profile_photo_path' AND setting_value=?");
                $settings->execute([(int) $job['studio_id'], $job['storage_path']]);
                $wallViews = $pdo->prepare('SELECT COUNT(*) FROM artwork_wall_views WHERE studio_id=? AND room_image_path=?');
                $wallViews->execute([(int) $job['studio_id'], $job['storage_path']]);
                if ((int) $references->fetchColumn() > 0 || (int) $settings->fetchColumn() > 0 || (int) $wallViews->fetchColumn() > 0) { $result['deferred']++; continue; }
                $file = media_absolute_path((string) $job['storage_path']);
                if (is_file($file) && !unlink($file)) throw new RuntimeException('The file could not be removed.');
                $done = $pdo->prepare("UPDATE media_cleanup_jobs SET status='completed',attempts=attempts+1,last_error=NULL,completed_at=UTC_TIMESTAMP() WHERE id=?");
                $done->execute([(int) $job['id']]);
                $result['completed']++;
            } catch (Throwable $exception) {
                $failed = $pdo->prepare("UPDATE media_cleanup_jobs SET attempts=attempts+1,last_error=? WHERE id=?");
                $failed->execute([substr($exception->getMessage(), 0, 500), (int) $job['id']]);
                $result['deferred']++;
            }
        }
        return $result;
    } finally {
        media_maintenance_unlock($lock);
    }
}
