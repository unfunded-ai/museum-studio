<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/studio_formats.php';

function studio_validate_timezone(string $zone): string
{
    if (!in_array($zone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
        throw new InvalidArgumentException('Choose a valid time zone.');
    }
    return $zone;
}

function studio_timezone(?int $studioId = null): DateTimeZone
{
    $studioId ??= (int) (current_user()['studio_id'] ?? 0);
    $zone = $studioId > 0 ? (string) studio_setting($studioId, 'time_zone', 'UTC') : 'UTC';
    try { return new DateTimeZone(studio_validate_timezone($zone)); }
    catch (InvalidArgumentException) { return new DateTimeZone('UTC'); }
}

// Timestamps are stored in UTC. Date-only fields are civil dates, never instants.
// Written-out dates follow the studio's date style (Settings, Selling).
function studio_format_date(string $format, string|int $value, ?int $studioId = null): string
{
    if (preg_match('/^(?:j [MF]|[MF] j)/', $format) === 1) {
        $format = studio_date_pattern($format, studio_date_style($studioId));
    }
    try {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format($format);
        }
        if ($value === '') return '';
        $date = is_int($value) ? new DateTimeImmutable('@'.$value) : new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(studio_timezone($studioId))->format($format);
    } catch (Exception) { return ''; }
}

function studio_today(?int $studioId = null): string
{
    return studio_format_date('Y-m-d', time(), $studioId);
}
