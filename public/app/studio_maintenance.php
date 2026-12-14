<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/private_media_migration.php';

if (!installed()) {
    throw new RuntimeException('Museum.Studio is not installed.');
}

$limit = 100;
foreach ($argv as $argument) {
    if (preg_match('/^--limit=([0-9]+)$/D', $argument, $match)) {
        $limit = max(1, min(500, (int) $match[1]));
    }
}

$pdo = db();
$locked = false;
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    $locked = (int) $pdo->query("SELECT GET_LOCK('museum-studio-maintenance',0)")->fetchColumn() === 1;
    if (!$locked) exit(0);
}

try {
    $migration = null;
    if (in_array('--migrate-private-media', $argv, true)) {
        $migration = migrate_legacy_private_media($pdo, $limit);
    }
    $purged = purge_expired_artworks($pdo, $limit);
    $cleanup = run_media_cleanup_jobs($pdo, $limit);
    $securityAttemptsPruned = prune_security_attempts($pdo, $limit);
    echo json_encode([
        'at' => gmdate('c'),
        'expired_artworks_purged' => $purged,
        'media_cleanup_completed' => $cleanup['completed'],
        'media_cleanup_deferred' => $cleanup['deferred'],
        'security_attempts_pruned' => $securityAttemptsPruned,
        'private_media_migration' => $migration,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    if ($locked) $pdo->query("SELECT RELEASE_LOCK('museum-studio-maintenance')");
}
