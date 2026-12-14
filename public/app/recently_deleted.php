<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function artwork_recovery_deadline(DateTimeImmutable $deletedAt): DateTimeImmutable
{
    return $deletedAt->setTimezone(new DateTimeZone('UTC'))->modify('+30 days');
}

function artwork_recovery_days_left(string $purgeAfter, ?DateTimeImmutable $now = null): int
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $deadline = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $purgeAfter, new DateTimeZone('UTC'));
    if (!$deadline) return 0;
    $seconds = $deadline->getTimestamp() - $now->getTimestamp();
    return $seconds <= 0 ? 0 : (int) ceil($seconds / 86400);
}

function list_recently_deleted_artworks(int $studioId): array
{
    $query = db()->prepare("SELECT a.id,a.inventory_id,a.title,a.deleted_at,a.delete_purge_after,i.storage_path AS primary_image
        FROM artworks a
        LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0
        WHERE a.studio_id=? AND a.deleted_at IS NOT NULL AND a.delete_purge_after>UTC_TIMESTAMP()
        ORDER BY a.deleted_at DESC,a.id DESC");
    $query->execute([$studioId]);
    return $query->fetchAll();
}

function restore_deleted_artwork(array $user, int $artworkId): void
{
    if (function_exists('studio_artwork_limit_lock')) studio_artwork_limit_lock((int)$user['studio_id']);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT * FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE');
        $query->execute([$artworkId, (int) $user['studio_id']]);
        $artwork = $query->fetch();
        if (!is_array($artwork) || strtotime((string) $artwork['delete_purge_after']) <= time()) {
            throw new InvalidArgumentException('That work is no longer available to restore.');
        }
        $paid = $pdo->prepare("SELECT 1 FROM sales WHERE studio_id=? AND artwork_id=? AND status='paid' LIMIT 1");
        $paid->execute([(int)$user['studio_id'], $artworkId]);
        $availability = $artwork['availability_status'] === 'sold' || $paid->fetchColumn() ? 'sold' : 'not_for_sale';
        $update = $pdo->prepare("UPDATE artworks SET deleted_at=NULL,deleted_by_user_id=NULL,delete_purge_after=NULL,record_status='draft',catalogue_status='active',availability_status=?,public_site_visible=0,published_at=NULL,updated_at=UTC_TIMESTAMP() WHERE id=? AND studio_id=? AND deleted_at IS NOT NULL");
        $update->execute([$availability, $artworkId, (int) $user['studio_id']]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Artwork restore lost its lock.');
        audit_event_required($pdo, 'artwork.restored', (int) $user['id'], (int) $user['studio_id'], ['artwork_id' => $artworkId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function handle_recently_deleted(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    verify_csrf();
    require_capability($user, 'artworks.manage');
    try {
        restore_deleted_artwork($user, (int) ($_POST['artwork_id'] ?? 0));
        flash('success', 'The work was restored as a private draft. Its old offers stay closed.');
    } catch (Throwable $exception) {
        flash('error', $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'That work could not be restored. Nothing else was changed.');
    }
    redirect(url('recently-deleted'));
}

function render_recently_deleted(array $user): void
{
    $works = list_recently_deleted_artworks((int) $user['studio_id']);
    render_app_start($user, 'Recently deleted', 'recently-deleted');
    ?>
    <div class="page-heading works-page-heading"><div><a class="back-link" href="<?=h(url('artworks'))?>">← Back to Your works</a><p class="eyebrow">RECOVERY FOLDER</p><h1>Recently deleted</h1><p>Removed works stay here for 30 days. Restore puts a work back as a private draft and does not reopen old offers.</p></div></div>
    <?php if($works===[]):?>
      <section class="empty-panel"><div class="empty-mark"><?=icon('image')?></div><div><h2>Nothing to recover.</h2><p>Works you remove will wait here for 30 days before Museum.Studio clears them automatically.</p><a class="text-link" href="<?=h(url('artworks'))?>">Return to Your works</a></div></section>
    <?php else:?>
      <section class="artwork-list-panel recovery-list" aria-label="Recently deleted artworks">
        <?php foreach($works as $work):$days=artwork_recovery_days_left((string)$work['delete_purge_after']);?>
          <article class="artwork-row recovery-row">
            <div class="artwork-thumb"><?php if(!empty($work['primary_image'])):?><img src="<?=h(public_versioned_image_url((string)$work['primary_image'],$work['deleted_at']??''))?>" alt=""><?php else:?><?=icon('image')?><?php endif?></div>
            <div class="artwork-row-main"><strong><?=h($work['title'])?></strong><small><?=h($work['inventory_id'])?> · Removed <?=h(studio_format_date('M j, Y',(string)$work['deleted_at'],(int)$user['studio_id']))?></small></div>
            <div class="recovery-time"><strong><?=$days?> day<?=$days===1?'':'s'?> left</strong><small>Then cleared automatically</small></div>
            <form method="post" action="<?=h(url('recently-deleted'))?>"><?=csrf_field()?><input type="hidden" name="artwork_id" value="<?=(int)$work['id']?>"><button class="button button--secondary" type="submit">Restore</button></form>
          </article>
        <?php endforeach?>
      </section>
    <?php endif;
    render_app_end();
}

function purge_expired_artworks(PDO $pdo, int $limit = 100): int
{
    $limit = max(1, min(500, $limit));
    $ids = $pdo->query("SELECT id FROM artworks WHERE deleted_at IS NOT NULL AND delete_purge_after<=UTC_TIMESTAMP() ORDER BY delete_purge_after,id LIMIT {$limit}")->fetchAll(PDO::FETCH_COLUMN);
    $purged = 0;
    foreach ($ids as $id) {
        $pdo->beginTransaction();
        try {
            $row = $pdo->prepare('SELECT id,studio_id,title FROM artworks WHERE id=? AND deleted_at IS NOT NULL AND delete_purge_after<=UTC_TIMESTAMP() LIMIT 1 FOR UPDATE');
            $row->execute([(int) $id]);
            $artwork = $row->fetch();
            if (!is_array($artwork)) { $pdo->rollBack(); continue; }
            foreach (['sales', 'commission_requests', 'gallery_rental_items'] as $table) {
                $guard = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE artwork_id=?");
                $guard->execute([(int) $id]);
                if ((int) $guard->fetchColumn() > 0) throw new RuntimeException('Retained financial or historical record prevents purge.');
            }
            $paths = $pdo->prepare('SELECT storage_path FROM artwork_images WHERE artwork_id=?');
            $paths->execute([(int) $id]);
            foreach ($paths->fetchAll(PDO::FETCH_COLUMN) as $path) {
                if (str_starts_with((string) $path, 'assets/signup-samples/')) continue;
                $pdo->prepare("INSERT IGNORE INTO media_cleanup_jobs (studio_id,storage_path,reason,status,created_at) VALUES (?,?,?,'pending',UTC_TIMESTAMP())")
                    ->execute([(int) $artwork['studio_id'], (string) $path, 'artwork_retention_purge']);
            }
            $wallPaths = $pdo->prepare('SELECT room_image_path FROM artwork_wall_views WHERE primary_artwork_id=?');
            $wallPaths->execute([(int) $id]);
            foreach ($wallPaths->fetchAll(PDO::FETCH_COLUMN) as $path) {
                $pdo->prepare("INSERT IGNORE INTO media_cleanup_jobs (studio_id,storage_path,reason,status,created_at) VALUES (?,?,?,'pending',UTC_TIMESTAMP())")
                    ->execute([(int) $artwork['studio_id'], (string) $path, 'wall_view_retention_purge']);
            }
            // Unsold generated previews are reproducible and their non-cascading
            // foreign key must not turn a 30-day recovery promise into forever.
            $pdo->prepare('DELETE FROM sale_documents WHERE artwork_id=? AND sale_id IS NULL')->execute([(int) $id]);
            $pdo->prepare("DELETE FROM payment_checkouts WHERE artwork_id=? AND payment_state='pending' AND sale_id IS NULL AND (expires_at<=UTC_TIMESTAMP() OR checkout_state IN ('failed','cancelled','expired'))")->execute([(int) $id]);
            $pdo->prepare('UPDATE gallery_inquiries gi JOIN artwork_wall_views wv ON wv.id=gi.wall_view_id AND wv.primary_artwork_id=? SET gi.wall_view_id=NULL')->execute([(int) $id]);
            $pdo->prepare('DELETE FROM artwork_wall_views WHERE primary_artwork_id=?')->execute([(int) $id]);
            audit_event_required($pdo, 'artwork.purged', null, (int) $artwork['studio_id'], ['artwork_id' => (int) $id]);
            $pdo->prepare('DELETE FROM artworks WHERE id=? AND deleted_at IS NOT NULL')->execute([(int) $id]);
            $pdo->commit();
            $purged++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Artwork retention purge skipped id ' . (int) $id . ': ' . get_class($exception));
        }
    }
    return $purged;
}
