<?php

declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/recently_deleted.php';

function recovery_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$deletedAt = new DateTimeImmutable('2026-09-13 18:30:00', new DateTimeZone('UTC'));
recovery_check(artwork_recovery_deadline($deletedAt)->format('Y-m-d H:i:s') === '2026-10-13 18:30:00', 'Artwork recovery must last exactly 30 days.');
recovery_check(artwork_recovery_days_left('2026-09-20 12:00:00', $deletedAt) === 7, 'The recovery screen should round a partial remaining day up for the artist.');
recovery_check(artwork_recovery_days_left('2026-09-13 18:29:59', $deletedAt) === 0, 'An expired work must show no recovery time.');

echo "Artwork recovery policy contract passed.\n";
