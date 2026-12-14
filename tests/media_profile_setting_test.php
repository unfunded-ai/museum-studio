<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
function config(string $key, mixed $default = null): mixed { return $key === 'app_key' ? str_repeat('k', 48) : $default; }
function public_path(string $path = ''): string { return dirname(__DIR__) . '/public/' . ltrim($path, '/'); }
function url(string $page, array $params = []): string { return '?' . http_build_query(['page' => $page] + $params); }
require dirname(__DIR__) . '/public/app/media.php';

function profile_setting_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$legacy = 'uploads/42/profile/portrait.jpg';
profile_setting_check(media_decode_setting_path($legacy) === $legacy, 'Legacy raw profile paths must remain readable during migration.');
profile_setting_check(media_decode_setting_path(json_encode($legacy, JSON_THROW_ON_ERROR)) === $legacy, 'JSON-encoded profile paths must decode before signing and reading.');
profile_setting_check(media_decode_setting_path('false') === '', 'Non-string JSON settings must not become filesystem paths.');

$signed = media_profile_url(42, media_decode_setting_path(json_encode($legacy, JSON_THROW_ON_ERROR)));
profile_setting_check(str_contains($signed, 'studio=42') && str_contains($signed, 'token='), 'A stored profile path must produce a signed media URL.');

echo "Studio profile media setting test passed.\n";
