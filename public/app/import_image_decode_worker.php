<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    http_response_code(404);
    exit(1);
}
if (!function_exists('imagecreatefromstring') || !function_exists('getimagesizefromstring')) exit(2);
$input = fopen('php://stdin', 'rb');
$bytes = is_resource($input) ? stream_get_contents($input, 20 * 1024 * 1024 + 1) : false;
if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 20 * 1024 * 1024) exit(3);
set_error_handler(static fn (): bool => true);
try {
    $image = imagecreatefromstring($bytes);
    $information = getimagesizefromstring($bytes);
} finally {
    restore_error_handler();
}
if (!$image instanceof GdImage || !is_array($information)) exit(4);
$result = [
    'mime_type' => isset($information[2]) ? image_type_to_mime_type((int)$information[2]) : '',
    'width' => imagesx($image),
    'height' => imagesy($image),
];
imagedestroy($image);
echo json_encode($result, JSON_THROW_ON_ERROR);
