<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function auth_decode_setting(mixed $stored, mixed $default = null): mixed
{
    if ($stored === null || $stored === false) return $default;
    $decoded = json_decode((string) $stored, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $stored;
}

function studio_scoped_display_name(int $studioId, string $fallback): string
{
    if ($studioId < 1) return $fallback;
    try {
        $query = db()->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='public_artist_name' LIMIT 1");
        $query->execute([$studioId]);
        $stored = $query->fetchColumn();
        $displayName = trim((string) auth_decode_setting($stored, ''));
        return $displayName !== '' ? $displayName : $fallback;
    } catch (Throwable) {
        return $fallback;
    }
}

function account_scoped_display_name(array $account): string
{
    $fallback = (string) ($account['display_name'] ?? '');
    if (($account['account_kind'] ?? '') !== 'artist') return $fallback;
    return studio_scoped_display_name((int) ($account['studio_id'] ?? $account['id'] ?? 0), $fallback);
}
