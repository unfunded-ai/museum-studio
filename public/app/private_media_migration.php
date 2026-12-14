<?php

declare(strict_types=1);

/** @return array{artwork_images:int,profile_images:int,wall_view_images:int} */
function legacy_private_media_counts(PDO $pdo): array
{
    return [
        'artwork_images' => (int) $pdo->query("SELECT COUNT(*) FROM artwork_images WHERE storage_path LIKE 'uploads/%'")->fetchColumn(),
        'profile_images' => (int) $pdo->query("SELECT COUNT(*) FROM studio_settings WHERE setting_key='profile_photo_path' AND (setting_value LIKE 'uploads/%' OR setting_value LIKE '\"uploads/%')")->fetchColumn(),
        'wall_view_images' => (int) $pdo->query("SELECT COUNT(*) FROM artwork_wall_views WHERE room_image_path LIKE 'uploads/%'")->fetchColumn(),
    ];
}

/** @param array<string,mixed> $row */
function migrate_one_legacy_artwork_image(PDO $pdo, array $row): void
{
    $old = (string) $row['storage_path'];
    $new = null;
    try {
        $source = media_absolute_path($old);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $new = media_store_uploaded_image((int) $row['studio_id'], 'artworks/' . (int) $row['artwork_id'], ['tmp_name' => $source, 'mime' => $mime]);
        $hash = hash_file('sha256', $new['absolute_path']);
        if ($hash === false || !hash_equals($hash, hash('sha256', (string) file_get_contents($new['absolute_path'])))) throw new RuntimeException('The private copy failed its hash verification.');
        $pdo->beginTransaction();
        $locked = $pdo->prepare('SELECT storage_path FROM artwork_images WHERE id=? FOR UPDATE');
        $locked->execute([(int) $row['id']]);
        if ((string) $locked->fetchColumn() !== $old) throw new RuntimeException('The image changed while it was being migrated.');
        $update = $pdo->prepare('UPDATE artwork_images SET storage_path=?,mime_type=?,size_bytes=?,pixel_width=?,pixel_height=? WHERE id=? AND storage_path=?');
        $update->execute([$new['path'], $new['mime'], $new['size'], $new['width'], $new['height'], (int) $row['id'], $old]);
        if ($update->rowCount() !== 1) throw new RuntimeException('The image record could not be switched safely.');
        queue_media_cleanup($pdo, (int) $row['studio_id'], $old, 'private-media-migrated');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_array($new)) { try { queue_media_cleanup($pdo, (int) $row['studio_id'], (string) $new['path'], 'media-migration-rolled-back'); } catch (Throwable) {} }
        throw $exception;
    }
}

/** @param array<string,mixed> $row */
function migrate_one_legacy_setting_image(PDO $pdo, array $row): void
{
    $stored = (string) $row['setting_value'];
    $old = media_decode_setting_path($stored);
    if ($old === '' || !str_starts_with($old, 'uploads/')) throw new RuntimeException('The stored profile image path is not a legacy public path.');
    $new = null;
    try {
        $source = media_absolute_path($old);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $new = media_store_uploaded_image((int) $row['studio_id'], 'profile', ['tmp_name' => $source, 'mime' => $mime]);
        $hash = hash_file('sha256', $new['absolute_path']);
        if ($hash === false || !hash_equals($hash, hash('sha256', (string) file_get_contents($new['absolute_path'])))) throw new RuntimeException('The private copy failed its hash verification.');
        $pdo->beginTransaction();
        $locked = $pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='profile_photo_path' FOR UPDATE");
        $locked->execute([(int) $row['studio_id']]);
        if ((string) $locked->fetchColumn() !== $stored) throw new RuntimeException('The profile image changed while it was being migrated.');
        $update = $pdo->prepare("UPDATE studio_settings SET setting_value=?,updated_at=UTC_TIMESTAMP() WHERE studio_id=? AND setting_key='profile_photo_path' AND setting_value=?");
        $update->execute([json_encode($new['path'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int) $row['studio_id'], $stored]);
        if ($update->rowCount() !== 1) throw new RuntimeException('The profile image record could not be switched safely.');
        queue_media_cleanup($pdo, (int) $row['studio_id'], $old, 'private-media-migrated');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_array($new)) { try { queue_media_cleanup($pdo, (int) $row['studio_id'], (string) $new['path'], 'media-migration-rolled-back'); } catch (Throwable) {} }
        throw $exception;
    }
}

/** @param array<string,mixed> $row */
function migrate_one_legacy_wall_view_image(PDO $pdo, array $row): void
{
    $old = (string) $row['room_image_path'];
    $new = null;
    try {
        $source = media_absolute_path($old);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $new = media_store_uploaded_image((int) $row['studio_id'], 'wall-views/' . (string) $row['public_token'], ['tmp_name' => $source, 'mime' => $mime]);
        $hash = hash_file('sha256', $new['absolute_path']);
        if ($hash === false || !hash_equals($hash, hash('sha256', (string) file_get_contents($new['absolute_path'])))) throw new RuntimeException('The private copy failed its hash verification.');
        $pdo->beginTransaction();
        $locked = $pdo->prepare('SELECT room_image_path FROM artwork_wall_views WHERE id=? FOR UPDATE');
        $locked->execute([(int) $row['id']]);
        if ((string) $locked->fetchColumn() !== $old) throw new RuntimeException('The wall-view image changed while it was being migrated.');
        $update = $pdo->prepare('UPDATE artwork_wall_views SET room_image_path=?,room_image_mime=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND room_image_path=?');
        $update->execute([$new['path'], $new['mime'], (int) $row['id'], $old]);
        if ($update->rowCount() !== 1) throw new RuntimeException('The wall-view image record could not be switched safely.');
        queue_media_cleanup($pdo, (int) $row['studio_id'], $old, 'private-media-migrated');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_array($new)) { try { queue_media_cleanup($pdo, (int) $row['studio_id'], (string) $new['path'], 'media-migration-rolled-back'); } catch (Throwable) {} }
        throw $exception;
    }
}

/** @return array{migrated:int,failed:int,remaining:array{artwork_images:int,profile_images:int,wall_view_images:int}} */
function migrate_legacy_private_media(PDO $pdo, int $limit = 100): array
{
    $limit = max(1, min(1000, $limit));
    $migrated = 0; $failed = 0; $processed = 0;
    $images = $pdo->query("SELECT i.id,i.storage_path,a.id artwork_id,a.studio_id FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE i.storage_path LIKE 'uploads/%' ORDER BY i.id LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($images as $row) {
        $processed++;
        try { migrate_one_legacy_artwork_image($pdo, $row); $migrated++; }
        catch (Throwable $exception) { error_log('Artwork media migration failed for image ' . (int) $row['id'] . ': ' . $exception->getMessage()); $failed++; }
    }
    $remainingLimit = max(0, $limit - $processed);
    if ($remainingLimit > 0) {
        $profiles = $pdo->query("SELECT studio_id,setting_value FROM studio_settings WHERE setting_key='profile_photo_path' AND (setting_value LIKE 'uploads/%' OR setting_value LIKE '\"uploads/%') ORDER BY studio_id LIMIT {$remainingLimit}")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($profiles as $row) {
            $processed++;
            try { migrate_one_legacy_setting_image($pdo, $row); $migrated++; }
            catch (Throwable $exception) { error_log('Profile media migration failed for studio ' . (int) $row['studio_id'] . ': ' . $exception->getMessage()); $failed++; }
        }
    }
    $remainingLimit = max(0, $limit - $processed);
    if ($remainingLimit > 0) {
        $wallViews = $pdo->query("SELECT id,studio_id,public_token,room_image_path FROM artwork_wall_views WHERE room_image_path LIKE 'uploads/%' ORDER BY id LIMIT {$remainingLimit}")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($wallViews as $row) {
            try { migrate_one_legacy_wall_view_image($pdo, $row); $migrated++; }
            catch (Throwable $exception) { error_log('Wall-view media migration failed for view ' . (int) $row['id'] . ': ' . $exception->getMessage()); $failed++; }
        }
    }
    run_media_cleanup_jobs($pdo, $limit);
    return ['migrated' => $migrated, 'failed' => $failed, 'remaining' => legacy_private_media_counts($pdo)];
}
