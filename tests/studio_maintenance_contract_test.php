<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$path = $root . '/public/app/studio_maintenance.php';
if (!is_file($path)) {
    fwrite(STDERR, "Missing deployed Studio maintenance runner.\n");
    exit(1);
}

$source = (string) file_get_contents($path);
$bootstrap = (string) file_get_contents($root . '/public/app/bootstrap.php');
$bootstrapChecks = [
    "PHP_SAPI === 'cli'" => 'bootstrap must recognize maintenance command-line requests',
    '!$isCli' => 'bootstrap must not redirect, emit HTTP headers, or start a browser session for maintenance commands',
];
foreach ($bootstrapChecks as $needle => $message) {
    if (!str_contains($bootstrap, $needle)) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}
$checks = [
    "PHP_SAPI !== 'cli'" => 'maintenance runner must refuse web requests',
    "require __DIR__ . '/bootstrap.php'" => 'maintenance runner must load the deployed Studio runtime',
    'purge_expired_artworks(' => 'maintenance runner must purge expired recovery records',
    'run_media_cleanup_jobs(' => 'maintenance runner must finish deferred file cleanup',
    "in_array('--migrate-private-media'" => 'maintenance runner must support the deployed legacy-media migration',
    'migrate_legacy_private_media(' => 'maintenance runner must invoke the bounded legacy-media migration',
    'prune_security_attempts(' => 'maintenance runner must prune stale abuse-control records',
    "GET_LOCK('museum-studio-maintenance'" => 'maintenance runner must serialize overlapping schedules',
];
foreach ($checks as $needle => $message) {
    if (!str_contains($source, $needle)) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$migrationPath = $root . '/public/app/private_media_migration.php';
if (!is_file($migrationPath)) {
    fwrite(STDERR, "Missing deployed private-media migration service.\n");
    exit(1);
}
$migration = (string) file_get_contents($migrationPath);
foreach (["function migrate_legacy_private_media(", 'FOR UPDATE', 'hash_file', 'queue_media_cleanup', 'artwork_wall_views'] as $needle) {
    if (!str_contains($migration, $needle)) {
        fwrite(STDERR, "Private-media migration service is missing required safety behavior: {$needle}\n");
        exit(1);
    }
}

foreach (['OR setting_value LIKE', 'media_decode_setting_path(', 'json_encode($new[\'path\']'] as $needle) {
    if (!str_contains($migration, $needle)) {
        fwrite(STDERR, "Private profile-media migration does not handle JSON-encoded settings safely: {$needle}\n");
        exit(1);
    }
}

echo "Studio maintenance deployment contract passed.\n";
