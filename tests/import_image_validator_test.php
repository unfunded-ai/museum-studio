<?php
declare(strict_types=1);

function image_validator_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function image_png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/** @param list<array{0:string,1:string}> $extraChunks */
function image_png(int $width = 1, int $height = 1, array $extraChunks = []): string
{
    $bytes = "\x89PNG\r\n\x1a\n";
    $bytes .= image_png_chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0));
    foreach ($extraChunks as [$type, $data]) {
        $bytes .= image_png_chunk($type, $data);
    }
    $bytes .= image_png_chunk('IDAT', gzcompress("\x00\x00\x00\x00\xFF", 9));
    $bytes .= image_png_chunk('IEND', '');
    return $bytes;
}

function image_fixture(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'museum-image-');
    if ($path === false || file_put_contents($path, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not create image fixture.');
    }
    return $path;
}

function image_gd_fixture_bytes(string $format): string
{
    image_validator_check(function_exists('imagecreatetruecolor'), 'GD full raster decoder must be available');
    $image = imagecreatetruecolor(1, 1);
    image_validator_check($image instanceof GdImage, 'GD fixture image must be created');
    imagefilledrectangle($image, 0, 0, 0, 0, imagecolorallocate($image, 30, 80, 120));
    ob_start();
    $written = match ($format) {
        'jpeg' => imagejpeg($image, null, 90),
        'webp' => imagewebp($image, null, 90),
        default => imagepng($image),
    };
    $bytes = ob_get_clean();
    imagedestroy($image);
    image_validator_check($written && is_string($bytes) && $bytes !== '', "GD {$format} fixture must encode");
    return $bytes;
}

function image_jpeg_segment(int $marker, string $data): string
{
    return "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
}

function image_jpeg(int $width = 1, int $height = 1, string $metadata = ''): string
{
    $bytes = "\xFF\xD8";
    while ($metadata !== '') {
        $chunk = substr($metadata, 0, 60000);
        $metadata = substr($metadata, strlen($chunk));
        $bytes .= image_jpeg_segment(0xE1, $chunk);
    }
    $bytes .= image_jpeg_segment(0xC0, pack('CnnC', 8, $height, $width, 1) . "\x01\x11\x00");
    $bytes .= image_jpeg_segment(0xDA, "\x01\x01\x00\x00\x3F\x00");
    return $bytes . "\x01\x02\xFF\x00\x03\xFF\xD9";
}

function image_webp_chunk(string $type, string $data): string
{
    return $type . pack('V', strlen($data)) . $data . ((strlen($data) % 2) === 1 ? "\0" : '');
}

function image_webp(int $width = 1, int $height = 1, int $flags = 0, array $extraChunks = []): string
{
    $vp8x = chr($flags) . "\0\0\0"
        . substr(pack('V', $width - 1), 0, 3)
        . substr(pack('V', $height - 1), 0, 3);
    $body = 'WEBP' . image_webp_chunk('VP8X', $vp8x);
    foreach ($extraChunks as [$type, $data]) $body .= image_webp_chunk($type, $data);
    $vp8 = "\x00\x00\x00\x9D\x01\x2A" . pack('v', $width) . pack('v', $height);
    $body .= image_webp_chunk('VP8 ', $vp8);
    return 'RIFF' . pack('V', strlen($body)) . $body;
}

function image_rejected(string $bytes, string $expectedMessage): void
{
    $path = image_fixture($bytes);
    try {
        museum_import_validate_image_file($path);
        image_validator_check(false, "expected image rejection containing {$expectedMessage}");
    } catch (InvalidArgumentException|RuntimeException $exception) {
        image_validator_check(str_contains($exception->getMessage(), $expectedMessage), "image rejection must explain {$expectedMessage}; got {$exception->getMessage()}");
    } finally {
        @unlink($path);
    }
}

$module = __DIR__ . '/../public/app/import_image_validator.php';
image_validator_check(is_file($module), 'bounded image validator module must exist');
require_once $module;

$validBytes = image_png();
$validPath = image_fixture($validBytes);
try {
    $validated = museum_import_validate_image_file($validPath);
    image_validator_check(($validated['mime_type'] ?? '') === 'image/png', 'valid PNG must be signature-identified');
    image_validator_check(($validated['width'] ?? 0) === 1 && ($validated['height'] ?? 0) === 1, 'valid PNG dimensions must be structural');
    image_validator_check(($validated['size'] ?? 0) === strlen($validBytes), 'validated PNG must retain exact byte size');
    image_validator_check(($validated['sha256'] ?? '') === hash('sha256', $validBytes), 'validated PNG must retain exact SHA-256');
} finally {
    @unlink($validPath);
}

image_rejected($validBytes . '<script>', 'trailing');
image_rejected(image_png(1, 1, [['acTL', pack('NN', 2, 0)]]), 'animated');
image_rejected(image_png(12001, 1), '12,000');
image_rejected(image_png(10001, 10001), '100 megapixels');
image_rejected(image_png(1, 1, [['tEXt', str_repeat('m', 2097153)]]), '2 MB');
image_rejected(image_png(1, 1, [['aaAa', str_repeat('m', 2097153)]]), '2 MB');
image_rejected(image_png(1, 1, [['tEXt', str_repeat("\x89PNG\r\n\x1a\n", 9)]]), 'nesting');
$corruptPng = "\x89PNG\r\n\x1a\n"
    . image_png_chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
    . image_png_chunk('IDAT', 'not-a-zlib-stream')
    . image_png_chunk('IEND', '');
image_rejected($corruptPng, 'decode');
image_rejected(image_png(10000, 7000), '256 MiB');

$badCrc = $validBytes;
$badCrc[29] = chr(ord($badCrc[29]) ^ 1);
image_rejected($badCrc, 'CRC');
image_rejected("\x00\x00\x00\x18ftypheic" . str_repeat("\0", 64), 'HEIC');
image_rejected(str_repeat('x', 20 * 1024 * 1024 + 1), '20 MB');
image_rejected('<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', 'Unsupported');
image_rejected("%PDF-1.7\n", 'Unsupported');
image_rejected("PK\x03\x04" . str_repeat("\0", 32), 'Unsupported');
$tooManyPngChunks = array_fill(0, 4096, ['tEXt', '']);
image_rejected(image_png(1, 1, $tooManyPngChunks), '4,096');

$validJpeg = image_gd_fixture_bytes('jpeg');
$jpegPath = image_fixture($validJpeg);
try {
    $validated = museum_import_validate_image_file($jpegPath);
    image_validator_check(($validated['mime_type'] ?? '') === 'image/jpeg', 'valid JPEG must be signature-identified');
    image_validator_check(($validated['width'] ?? 0) === 1 && ($validated['height'] ?? 0) === 1, 'valid JPEG dimensions must be structural');
} finally {
    @unlink($jpegPath);
}
image_rejected($validJpeg . 'trailing', 'trailing');
image_rejected(substr($validJpeg, 0, -2), 'EOI');
image_rejected(image_jpeg(12001, 1), '12,000');
image_rejected(image_jpeg(1, 1, str_repeat('m', 2097153)), '2 MB');
$duplicateFrame = "\xFF\xD8"
    . image_jpeg_segment(0xC0, pack('CnnC', 8, 1, 1, 1) . "\x01\x11\x00")
    . image_jpeg_segment(0xC2, pack('CnnC', 8, 1, 1, 1) . "\x01\x11\x00")
    . image_jpeg_segment(0xDA, "\x01\x01\x00\x00\x3F\x00")
    . "\x01\xFF\xD9";
image_rejected($duplicateFrame, 'exactly one frame');
$markerFlood = "\xFF\xD8" . str_repeat(image_jpeg_segment(0xE1, ''), 4096) . "\xFF\xD9";
image_rejected($markerFlood, '4,096');

$validWebp = image_gd_fixture_bytes('webp');
$webpPath = image_fixture($validWebp);
try {
    $validated = museum_import_validate_image_file($webpPath);
    image_validator_check(($validated['mime_type'] ?? '') === 'image/webp', 'valid WebP must be signature-identified');
    image_validator_check(($validated['width'] ?? 0) === 1 && ($validated['height'] ?? 0) === 1, 'valid WebP dimensions must be structural');
} finally {
    @unlink($webpPath);
}
image_rejected($validWebp . 'trailing', 'RIFF size');
image_rejected(image_webp(1, 1, 0x02), 'animated');
image_rejected(image_webp(1, 1, 0, [['ANIM', str_repeat("\0", 6)]]), 'animated');
image_rejected(image_webp(12001, 1), '12,000');
image_rejected(image_webp(1, 1, 0, [['EXIF', str_repeat('m', 2097153)]]), '2 MB');
$webpChunkFlood = array_fill(0, 1024, ['JUNK', '']);
image_rejected(image_webp(1, 1, 0, $webpChunkFlood), '1,024');

$previousParentSecret = getenv('MUSEUM_IMPORT_PARENT_SECRET');
putenv('MUSEUM_IMPORT_PARENT_SECRET=must-not-reach-worker');
$environmentCommand = [
    PHP_BINARY,
    '-r',
    'if (getenv("MUSEUM_IMPORT_PARENT_SECRET") !== false) { exit(9); } echo json_encode(["mime_type"=>"image/png","width"=>1,"height"=>1]);',
];
try {
    $environmentResult = museum_import_run_decode_worker($environmentCommand, '', 1.0);
    image_validator_check(($environmentResult['mime_type'] ?? '') === 'image/png', 'decoder worker must receive a minimal environment without parent process secrets');
} finally {
    if ($previousParentSecret === false) {
        putenv('MUSEUM_IMPORT_PARENT_SECRET');
    } else {
        putenv('MUSEUM_IMPORT_PARENT_SECRET=' . $previousParentSecret);
    }
}

$slowCommand = [PHP_BINARY, '-r', 'stream_get_contents(STDIN); usleep(3000000); echo "{}";'];
$deadlineStarted = microtime(true);
$deadlineRejected = false;
try {
    museum_import_run_decode_worker($slowCommand, 'slow-decode-fixture', 0.2);
} catch (RuntimeException $exception) {
    $deadlineRejected = str_contains($exception->getMessage(), 'time limit');
}
image_validator_check($deadlineRejected && microtime(true) - $deadlineStarted < 1.5, 'full decode worker must be forcibly terminated at its wall-clock deadline');
$blockedInputCommand = [PHP_BINARY, '-r', 'usleep(3000000);'];
$blockedInputStarted = microtime(true);
$blockedInputRejected = false;
$blockedInputMessage = '';
try {
    museum_import_run_decode_worker($blockedInputCommand, str_repeat('x', 2 * 1024 * 1024), 0.2);
} catch (RuntimeException $exception) {
    $blockedInputMessage = $exception->getMessage();
    $blockedInputRejected = str_contains($exception->getMessage(), 'time limit');
}
$blockedInputElapsed = microtime(true) - $blockedInputStarted;
image_validator_check(
    $blockedInputRejected && $blockedInputElapsed < 1.5,
    'decoder deadline must include a worker that never reads its prepared input (message=' . $blockedInputMessage . ', elapsed=' . number_format($blockedInputElapsed, 3) . 's)'
);

fwrite(STDOUT, "Secure import image validator passed.\n");
