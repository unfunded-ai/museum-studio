<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Photos in replies (16 October 2026).
 *
 * - Up to 4 photos with a reply, from this work's photos in Studio or from the
 *   artist's computer or phone. The browser shrinks big phone photos first; the
 *   server always resizes again (long side 1600 px) and keeps only a WebP copy.
 *   The artist's full-size originals are never sent anywhere.
 * - The photos are kept with the conversation only, in the private media folder
 *   (private/{studio}/replies/), never on the website. Studio shows them only to
 *   the signed-in studio owner, through a signed link. The collector gets them
 *   in the email only, as JPG photos inside the email (Outlook on Windows cannot
 *   show WebP).
 * - Photos in a collector's emailed answer are kept the same way. Anything else
 *   in their email is not kept, and the conversation says so.
 */

const REPLY_PHOTOS_MAX = 4;
const REPLY_PHOTO_LONG_SIDE = 1600;
const REPLY_PHOTO_MAX_BYTES = 25 * 1024 * 1024;
/** Smaller images in an email are its signature icons and logos, not photos. */
const REPLY_PHOTO_MIN_SIDE = 160;

/** The private media helpers, loaded when a photo is handled (Studio's pages already have them). */
function reply_photos_media(): void
{
    require_once __DIR__ . '/media.php';
}

/** A php.ini size such as "8M" in bytes, 0 when unknown or unlimited. */
function reply_photo_ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || !preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) return 0;
    return (int) $m[1] * match (strtolower($m[2])) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
}

/** The largest single photo this server accepts in one upload: 25 MB, or less when the server is set lower. */
function reply_photo_upload_limit(): int
{
    $server = reply_photo_ini_bytes((string) ini_get('upload_max_filesize'));
    return $server > 0 ? min(REPLY_PHOTO_MAX_BYTES, $server) : REPLY_PHOTO_MAX_BYTES;
}

/** The one plain line for each way a photo can be refused. */
function reply_photo_message(string $key, int $bytes = REPLY_PHOTO_MAX_BYTES): string
{
    $mb = rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.');
    return match ($key) {
        'too_many' => t('reply_photos.too_many', 'Add up to {max} photos to one reply.', ['max' => REPLY_PHOTOS_MAX]),
        'too_large' => t('reply_photos.too_large', 'That photo is larger than {mb} MB. Choose a smaller one.', ['mb' => $mb]),
        'too_large_together' => t('reply_photos.too_large_together', 'These photos are too large to send together. Remove one and try again.'),
        'unsupported' => t('reply_photos.unsupported', 'That file is not a photo Studio can use. Choose a JPG, PNG or WebP photo.'),
        'heic' => t('reply_photos.heic', 'Studio cannot read this HEIC photo yet. Save it as a JPG and try again.'),
        'too_big_pixels' => t('reply_photos.too_big_pixels', 'That photo has too many pixels. Choose one under 40 megapixels.'),
        'not_this_work' => t('reply_photos.not_this_work', 'That photo is not one of this work\'s photos.'),
        default => t('reply_photos.failed', 'That photo could not be added. Try again.'),
    };
}

/** The photos chosen in a reply form: files from this computer or phone, and this work's photos by id. */
function reply_photos_from_request(): array
{
    $files = [];
    $raw = $_FILES['reply_photos'] ?? null;
    if (is_array($raw) && isset($raw['error'])) {
        $count = is_array($raw['error']) ? count($raw['error']) : 1;
        for ($i = 0; $i < $count; $i++) {
            $error = (int) (is_array($raw['error']) ? $raw['error'][$i] : $raw['error']);
            if ($error === UPLOAD_ERR_NO_FILE) continue;
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException(reply_photo_message('too_large', reply_photo_upload_limit()));
            $tmp = (string) (is_array($raw['tmp_name']) ? $raw['tmp_name'][$i] : $raw['tmp_name']);
            if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) throw new InvalidArgumentException(reply_photo_message('failed'));
            $files[] = ['tmp_name' => $tmp, 'size' => (int) (is_array($raw['size']) ? $raw['size'][$i] : $raw['size'])];
        }
    }
    $work = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['reply_work_photos'] ?? [])), static fn (int $id): bool => $id > 0)));
    return ['files' => $files, 'work' => $work];
}

/**
 * Resizes and stores every chosen photo as a private WebP. Returns the stored
 * photos in the order chosen (this work's photos first). Refuses calmly, with one
 * plain line, before anything is stored when a photo cannot be used.
 */
function reply_photos_prepare(int $studioId, ?int $artworkId, array $chosen): array
{
    reply_photos_media();
    $files = (array) ($chosen['files'] ?? []);
    $work = array_values(array_unique(array_map('intval', (array) ($chosen['work'] ?? []))));
    if (count($files) + count($work) > REPLY_PHOTOS_MAX) throw new InvalidArgumentException(reply_photo_message('too_many'));
    if (!$files && !$work) return [];
    $sources = [];
    if ($work) {
        if (!$artworkId) throw new InvalidArgumentException(reply_photo_message('not_this_work'));
        $own = reply_photos_work_images($studioId, $artworkId);
        $byId = array_column($own, null, 'id');
        foreach ($work as $imageId) {
            if (!isset($byId[$imageId])) throw new InvalidArgumentException(reply_photo_message('not_this_work'));
            $sources[] = ['file' => media_absolute_path((string) $byId[$imageId]['storage_path']), 'source' => 'artwork'];
        }
    }
    foreach ($files as $file) {
        $size = is_file((string) ($file['tmp_name'] ?? '')) ? (int) filesize((string) $file['tmp_name']) : 0;
        if ($size > REPLY_PHOTO_MAX_BYTES) throw new InvalidArgumentException(reply_photo_message('too_large'));
        $sources[] = ['file' => (string) ($file['tmp_name'] ?? ''), 'source' => 'upload'];
    }
    $stored = [];
    try {
        foreach ($sources as $source) {
            $bytes = is_file($source['file']) ? file_get_contents($source['file']) : false;
            if ($bytes === false || $bytes === '') throw new InvalidArgumentException(reply_photo_message('failed'));
            $stored[] = reply_photo_store($studioId, $bytes, $source['source']);
        }
    } catch (Throwable $fault) {
        reply_photos_discard($stored);
        throw $fault;
    }
    return $stored;
}

/** This work's photos in Studio, for the "This work's photos" choice. Only this studio's own work. */
function reply_photos_work_images(int $studioId, ?int $artworkId): array
{
    if (!$artworkId) return [];
    $query = db()->prepare('SELECT i.id,i.storage_path,i.created_at FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id
        WHERE i.artwork_id=:artwork_id AND a.studio_id=:studio_id AND a.deleted_at IS NULL ORDER BY i.sort_order,i.id LIMIT 24');
    $query->execute(['artwork_id' => $artworkId, 'studio_id' => $studioId]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * One photo: read, turned upright, resized to 1600 px on the long side (never
 * enlarged), flattened onto white and kept as WebP in the private replies folder.
 */
function reply_photo_store(int $studioId, string $bytes, string $source): array
{
    reply_photos_media();
    if (strlen($bytes) > REPLY_PHOTO_MAX_BYTES) throw new InvalidArgumentException(reply_photo_message('too_large'));
    $image = reply_photo_decode($bytes);
    try {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, REPLY_PHOTO_LONG_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    } finally {
        imagedestroy($image);
    }
    if (!function_exists('imagewebp')) throw new RuntimeException('This server cannot write WebP photos.');
    $relative = media_private_relative_path($studioId, 'replies', 'webp');
    $destination = media_absolute_path($relative);
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('The private photo folder could not be created.');
    $partial = $destination . '.partial';
    try {
        if (!imagewebp($canvas, $partial, 82)) throw new RuntimeException('The photo could not be saved.');
        if (!rename($partial, $destination)) throw new RuntimeException('The photo could not be moved into private storage.');
        @chmod($destination, 0640);
        if (((new finfo(FILEINFO_MIME_TYPE))->file($destination) ?: '') !== 'image/webp') throw new RuntimeException('The saved photo did not pass its final check.');
    } catch (Throwable $fault) {
        if (is_file($partial)) @unlink($partial);
        if (is_file($destination)) @unlink($destination);
        throw $fault;
    } finally {
        imagedestroy($canvas);
    }
    return ['path' => $relative, 'width' => $newWidth, 'height' => $newHeight, 'size' => (int) filesize($destination), 'source' => $source];
}

/** A readable photo as a GD image, upright. JPG, PNG, WebP, GIF, and HEIC where the server can read it. */
function reply_photo_decode(string $bytes): GdImage
{
    reply_photos_media();
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
    if (in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
        if (!class_exists('Imagick') || !in_array('HEIC', Imagick::queryFormats('HEIC'), true)) throw new InvalidArgumentException(reply_photo_message('heic'));
        try {
            $heic = new Imagick();
            $heic->readImageBlob($bytes);
            $heic->setIteratorIndex(0);
            if ($heic->getImageWidth() * $heic->getImageHeight() > STUDIO_MEDIA_MAX_PIXELS) throw new InvalidArgumentException(reply_photo_message('too_big_pixels'));
            $heic->autoOrient();
            $heic->setImageFormat('jpeg');
            $bytes = $heic->getImageBlob();
            $heic->clear();
        } catch (ImagickException) {
            throw new InvalidArgumentException(reply_photo_message('heic'));
        }
        $mime = 'image/jpeg';
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) throw new InvalidArgumentException(reply_photo_message('unsupported'));
    $probe = @getimagesizefromstring($bytes);
    $width = (int) ($probe[0] ?? 0);
    $height = (int) ($probe[1] ?? 0);
    if ($width < 1 || $height < 1) throw new InvalidArgumentException(reply_photo_message('unsupported'));
    if ($width * $height > STUDIO_MEDIA_MAX_PIXELS || max($width, $height) > STUDIO_MEDIA_MAX_DIMENSION) throw new InvalidArgumentException(reply_photo_message('too_big_pixels'));
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) throw new InvalidArgumentException(reply_photo_message('unsupported'));
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $orientation = (int) (@exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes))['Orientation'] ?? 1);
        if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($image, in_array($orientation, [4, 5], true) ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        $angle = match ($orientation) { 3 => 180, 5, 6 => -90, 7, 8 => 90, default => 0 };
        if ($angle !== 0 && ($turned = imagerotate($image, $angle, 0)) !== false) { imagedestroy($image); $image = $turned; }
    }
    return $image;
}

/** Removes stored photos that never made it onto a saved reply. */
function reply_photos_discard(array $stored): void
{
    reply_photos_media();
    foreach ($stored as $photo) {
        try { $file = media_absolute_path((string) ($photo['path'] ?? '')); } catch (Throwable) { continue; }
        if (is_file($file)) @unlink($file);
    }
}

/** Keeps the stored photos with one line of a conversation. $saleId is set for a commission, for its timeline. */
function reply_photos_attach(int $studioId, string $area, int $messageId, ?int $saleId, string $sender, array $stored): void
{
    if (!$stored || $messageId < 1 || !in_array($area, ['message', 'commission'], true)) return;
    $insert = db()->prepare('INSERT INTO reply_photos (studio_id,area,message_id,sale_id,sender,source,sort_order,storage_path,pixel_width,pixel_height,size_bytes,created_at)
        VALUES (:studio_id,:area,:message_id,:sale_id,:sender,:source,:sort_order,:storage_path,:pixel_width,:pixel_height,:size_bytes,:created_at)');
    foreach (array_values($stored) as $order => $photo) {
        $insert->execute([
            'studio_id' => $studioId, 'area' => $area, 'message_id' => $messageId, 'sale_id' => $saleId, 'sender' => $sender,
            'source' => (string) $photo['source'], 'sort_order' => $order, 'storage_path' => (string) $photo['path'],
            'pixel_width' => (int) $photo['width'], 'pixel_height' => (int) $photo['height'], 'size_bytes' => (int) $photo['size'],
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}

/** Photos for the given conversation lines, by line id. */
function reply_photos_for(int $studioId, string $area, array $messageIds): array
{
    $messageIds = array_values(array_filter(array_map('intval', $messageIds), static fn (int $id): bool => $id > 0));
    if (!$messageIds) return [];
    try {
        $query = db()->prepare('SELECT id,message_id,storage_path,pixel_width,pixel_height,created_at FROM reply_photos WHERE studio_id=? AND area=? AND message_id IN (' . implode(',', array_fill(0, count($messageIds), '?')) . ') ORDER BY message_id,sort_order,id');
        $query->execute(array_merge([$studioId, $area], $messageIds));
    } catch (Throwable) {
        return [];
    }
    $byLine = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $photo) $byLine[(int) $photo['message_id']][] = $photo;
    return $byLine;
}

/** Every photo in a commission's conversation, oldest first, for its timeline. */
function reply_photos_for_commission(int $studioId, int $saleId): array
{
    try {
        $query = db()->prepare("SELECT id,message_id,sender,storage_path,pixel_width,pixel_height,created_at FROM reply_photos WHERE studio_id=? AND area='commission' AND sale_id=? ORDER BY created_at,message_id,sort_order,id");
        $query->execute([$studioId, $saleId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

/* ---------- Showing them, only to the signed-in studio owner ---------- */

function reply_photo_signature(array $photo): string
{
    reply_photos_media();
    return media_mac('reply-photo-v1', (int) $photo['id'] . '|' . (string) $photo['created_at'] . '|' . (string) $photo['storage_path']);
}

function reply_photo_url(array $photo): string
{
    return url('reply-photo', ['id' => (int) $photo['id'], 'token' => reply_photo_signature($photo)]);
}

/** The photos under a line of the conversation, each opening full size in a new tab. */
function reply_photos_html(array $photos): string
{
    if (!$photos) return '';
    $html = '<div class="reply-photos reply-photos--' . min(count($photos), REPLY_PHOTOS_MAX) . '">';
    foreach ($photos as $index => $photo) {
        $url = reply_photo_url($photo);
        $html .= '<a class="reply-photo" href="' . h($url) . '" target="_blank" rel="noopener"><img src="' . h($url) . '" width="' . (int) $photo['pixel_width'] . '" height="' . (int) $photo['pixel_height'] . '" loading="lazy" alt="' . h(t('reply_photos.alt', 'Photo {number}', ['number' => $index + 1])) . '"></a>';
    }
    return $html . '</div>';
}

/** Where a viewer may not see the photos (the collector's commission page), one quiet line instead. */
function reply_photos_count_line(int $count): string
{
    if ($count < 1) return '';
    return '<p class="reply-photos-note">' . h($count === 1 ? t('reply_photos.count_one', '1 photo, sent by email') : t('reply_photos.count', '{count} photos, sent by email', ['count' => $count])) . '</p>';
}

/** ?page=reply-photo&id=&token=. The signed-in owner of the studio only; everyone else gets "not found". */
function reply_photo_handle_route(): never
{
    reply_photos_media();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') media_route_not_found();
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $token = trim((string) ($_GET['token'] ?? ''));
    if (!$id || $token === '') media_route_not_found();
    $viewer = current_user();
    if (!is_array($viewer)) media_route_not_found();
    $query = db()->prepare('SELECT id,studio_id,storage_path,created_at FROM reply_photos WHERE id=? LIMIT 1');
    $query->execute([(int) $id]);
    $photo = $query->fetch(PDO::FETCH_ASSOC);
    if (!reply_photo_viewer_allowed(is_array($photo) ? $photo : null, $viewer, $token)) media_route_not_found();
    media_send_file((string) $photo['storage_path'], false);
}

/** True only for the signed-in owner of the photo's studio holding the photo's own signed link. */
function reply_photo_viewer_allowed(?array $photo, ?array $viewer, string $token): bool
{
    if (!is_array($photo) || !is_array($viewer) || $token === '') return false;
    if ((int) ($viewer['studio_id'] ?? 0) < 1 || (int) $viewer['studio_id'] !== (int) $photo['studio_id']) return false;
    return hash_equals(reply_photo_signature($photo), $token);
}

/* ---------- In the email: JPG photos inside the email ---------- */

/** One stored WebP as JPG bytes for the email. */
function reply_photo_jpeg(string $storagePath): string
{
    reply_photos_media();
    $image = @imagecreatefromwebp(media_absolute_path($storagePath));
    if (!$image instanceof GdImage) throw new RuntimeException('A reply photo could not be read for the email.');
    ob_start();
    $ok = imagejpeg($image, null, 86);
    $jpeg = (string) ob_get_clean();
    imagedestroy($image);
    if (!$ok || $jpeg === '') throw new RuntimeException('A reply photo could not be made into a JPG.');
    return $jpeg;
}

/** The stored photos as the email's attachments: JPG, each shown inside the email by its content id. */
function reply_photos_email_attachments(array $stored): array
{
    $attachments = [];
    foreach (array_values($stored) as $index => $photo) {
        $attachments[] = [
            'filename' => 'photo-' . ($index + 1) . '.jpg', 'content_type' => 'image/jpeg',
            'content' => base64_encode(reply_photo_jpeg((string) $photo['path'])),
            'content_id' => 'photo' . ($index + 1) . '.' . bin2hex(random_bytes(6)),
            'width' => (int) $photo['width'], 'height' => (int) $photo['height'],
        ];
    }
    return $attachments;
}

/** The photos for the HTML email, placed under the words. */
function reply_photos_email_html(array $attachments): string
{
    $html = '';
    foreach ($attachments as $index => $file) {
        $width = min(560, (int) $file['width']);
        $height = (int) round($width * (int) $file['height'] / max(1, (int) $file['width']));
        $html .= '<p style="margin:0 0 12px"><img src="cid:' . h((string) $file['content_id']) . '" width="' . $width . '" height="' . $height . '" alt="' . h(t('reply_photos.alt', 'Photo {number}', ['number' => $index + 1])) . '" style="display:block;max-width:100%;height:auto;border:0;border-radius:4px"></p>';
    }
    return $html;
}

/** One plain line for the text version of the email. */
function reply_photos_email_text(int $count): string
{
    if ($count < 1) return '';
    return $count === 1 ? t('reply_photos.email_one', '1 photo is attached.') : t('reply_photos.email_many', '{count} photos are attached.', ['count' => $count]);
}

/* ---------- Photos in a collector's emailed answer ---------- */

/**
 * The photos in a received email, kept the same way (resized, WebP), up to 4.
 * Returns [stored photos, how many things were left out]. Everything that is not
 * a photo is left out and not kept anywhere. Small images (signature icons and
 * logos) are passed over without being counted.
 */
function reply_photos_from_email(int $studioId, array $event): array
{
    $data = (array) ($event['data'] ?? []);
    $listed = array_values(array_filter((array) ($data['attachments'] ?? []), 'is_array'));
    if (!$listed) return [[], 0];
    $emailId = trim((string) ($data['email_id'] ?? $data['id'] ?? ''));
    // Resend's webhook names the attachments only; their files come from its attachments list.
    $needFetch = array_filter($listed, static fn (array $file): bool => !isset($file['content']) && !isset($file['download_url']));
    if ($needFetch && $emailId !== '' && preg_match('/^[A-Za-z0-9\-]{1,80}$/', $emailId)) {
        $fetched = reply_photos_fetch_received_attachments($emailId);
        if ($fetched) $listed = $fetched;
    }
    $stored = [];
    $leftOut = 0;
    foreach ($listed as $file) {
        $type = strtolower(trim((string) ($file['content_type'] ?? $file['ContentType'] ?? '')));
        if (!str_starts_with($type, 'image/')) { $leftOut++; continue; }
        if (count($stored) >= REPLY_PHOTOS_MAX) { $leftOut++; continue; }
        $bytes = reply_photos_received_bytes($file);
        if ($bytes === '' || strlen($bytes) > REPLY_PHOTO_MAX_BYTES) { $leftOut++; continue; }
        $probe = @getimagesizefromstring($bytes);
        if (is_array($probe) && max((int) $probe[0], (int) $probe[1]) < REPLY_PHOTO_MIN_SIDE) continue;
        try {
            $stored[] = reply_photo_store($studioId, $bytes, 'email');
        } catch (Throwable $fault) {
            error_log('Reply photo from email not kept: ' . $fault->getMessage());
            $leftOut++;
        }
    }
    return [$stored, $leftOut];
}

/** The bytes of one received attachment: carried in the event, or downloaded from the mail provider. */
function reply_photos_received_bytes(array $file): string
{
    $content = $file['content'] ?? $file['Content'] ?? null;
    if (is_string($content) && $content !== '') {
        $bytes = base64_decode($content, true);
        return is_string($bytes) ? $bytes : '';
    }
    $url = (string) ($file['download_url'] ?? '');
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    // Resend hands out download links on its own hosts: resend.com and, for received files, cdn.resend.app.
    $resendHost = in_array($host, ['resend.com', 'resend.app'], true) || str_ends_with($host, '.resend.com') || str_ends_with($host, '.resend.app');
    if (!str_starts_with($url, 'https://') || !$resendHost) return '';
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        // Resend's download link may pass the file on to its storage: follow up to 3 steps, HTTPS only.
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => REPLY_PHOTO_MAX_BYTES,
        CURLOPT_HTTPHEADER => ['User-Agent: StudioOperations/' . APP_VERSION],
    ]);
    $bytes = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    return is_string($bytes) && $status >= 200 && $status < 300 ? $bytes : '';
}

/** Resend: GET /emails/receiving/{email_id}/attachments, each with a download_url valid for an hour. */
function reply_photos_fetch_received_attachments(string $emailId): array
{
    if (!function_exists('mail_provider') || mail_provider() !== 'resend' || mail_receiving_api_key() === '') return [];
    $handle = curl_init('https://api.resend.com/emails/receiving/' . rawurlencode($emailId) . '/attachments?limit=100');
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . mail_receiving_api_key(), 'User-Agent: StudioOperations/' . APP_VERSION],
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($response) || $status < 200 || $status >= 300) return [];
    $decoded = json_decode($response, true);
    return is_array($decoded) && is_array($decoded['data'] ?? null) ? array_values(array_filter($decoded['data'], 'is_array')) : [];
}

/** The plain line kept in the conversation when something in a person's email was not kept. */
function reply_photos_left_out_line(int $leftOut): string
{
    return $leftOut === 1
        ? t('reply_photos.left_out_one', 'Their email also had 1 file that was not kept. Studio keeps up to {max} photos from an email and nothing else.', ['max' => REPLY_PHOTOS_MAX])
        : t('reply_photos.left_out', 'Their email also had {count} files that were not kept. Studio keeps up to {max} photos from an email and nothing else.', ['count' => $leftOut, 'max' => REPLY_PHOTOS_MAX]);
}

/** Words for a line that is only photos, so the conversation and the inbox have something to show. */
function reply_photos_only_words(int $count): string
{
    return $count === 1 ? t('reply_photos.only_one', 'Sent 1 photo.') : t('reply_photos.only', 'Sent {count} photos.', ['count' => $count]);
}

/* ---------- The photo button and its choices ---------- */

/**
 * The photo button that sits beside "Aa". It opens two choices: this work's
 * photos (one tap each) and a file picker (on a phone, the camera can be used).
 * Chosen photos show as small thumbnails above Send, each with a quiet ×.
 * Hidden without JavaScript, like the Aa button.
 */
function reply_photos_button(): string
{
    $label = t('reply_photos.button', 'Add photos');
    return '<button class="reply-format-toggle reply-photos-toggle" type="button" data-reply-photos-toggle aria-expanded="false" aria-label="' . h($label) . '" title="' . h($label) . '" hidden>' . icon('image') . '</button>';
}

/** The choices panel and the chosen-photo strip. Place it inside the form, above the Send row. */
function reply_photos_picker(int $studioId, ?int $artworkId): string
{
    reply_photos_media();
    $images = reply_photos_work_images($studioId, $artworkId);
    $upload = reply_photo_upload_limit();
    $post = reply_photo_ini_bytes((string) ini_get('post_max_size'));
    $html = '<div class="reply-photos-picker" data-reply-photos hidden'
        . ' data-max="' . REPLY_PHOTOS_MAX . '" data-max-bytes="' . REPLY_PHOTO_MAX_BYTES . '" data-upload-bytes="' . $upload . '" data-post-bytes="' . $post . '"'
        . ' data-too-many="' . h(reply_photo_message('too_many')) . '"'
        . ' data-too-large="' . h(reply_photo_message('too_large')) . '"'
        . ' data-too-large-upload="' . h(reply_photo_message('too_large', $upload)) . '"'
        . ' data-too-large-together="' . h(reply_photo_message('too_large_together')) . '"'
        . ' data-unsupported="' . h(reply_photo_message('unsupported')) . '"'
        . ' data-remove="' . h(t('reply_photos.remove', 'Remove this photo')) . '">'
        . '<div class="reply-photos-menu" data-reply-photos-menu role="group" aria-label="' . h(t('reply_photos.choices', 'Add photos')) . '" hidden>'
        . '<p class="reply-photos-menu-title">' . h(t('reply_photos.work', 'This work\'s photos')) . '</p>';
    if ($images) {
        $html .= '<div class="reply-photos-work">';
        foreach ($images as $index => $image) {
            $html .= '<button class="reply-photos-work-photo" type="button" data-work-photo="' . (int) $image['id'] . '" aria-pressed="false" aria-label="' . h(t('reply_photos.work_photo', 'Photo {number} of this work', ['number' => $index + 1])) . '"><img src="' . h(media_artwork_url($image)) . '" alt="" loading="lazy"></button>';
        }
        $html .= '</div>';
    } else {
        $html .= '<p class="reply-photos-none">' . h(t('reply_photos.work_none', 'This work has no photos in Studio yet.')) . '</p>';
    }
    $html .= '<label class="reply-photos-device">' . icon('camera') . '<span>' . h(t('reply_photos.device', 'Add from your computer or phone')) . '</span>'
        . '<input class="visually-hidden" type="file" data-reply-photos-input accept="image/*" multiple></label>'
        . '</div>'
        . '<p class="reply-photos-error" data-reply-photos-error role="alert" hidden></p>'
        . '<ul class="reply-photos-chosen" data-reply-photos-chosen aria-label="' . h(t('reply_photos.chosen', 'Photos with this reply')) . '"></ul>'
        . '<input type="file" name="reply_photos[]" data-reply-photos-files multiple hidden>'
        . '</div>';
    return $html;
}
