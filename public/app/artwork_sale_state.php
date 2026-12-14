<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/** Publication and availability are separate: a private work can still be sold or held. */
function artwork_inventory_state(array $artwork): string
{
    $availability = (string)($artwork['availability_status'] ?? 'not_set');
    if (in_array($availability, ['sold', 'reserved'], true)) return $availability;
    return ($artwork['record_status'] ?? '') === 'published' && $availability === 'available' ? 'available' : 'draft';
}

function artwork_open_sale(int $studioId, int $artworkId, bool $forUpdate = false): ?array
{
    $query = db()->prepare("SELECT id,status FROM sales WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND status IN ('paid','unpaid') ORDER BY id DESC LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
    $query->execute(['studio_id'=>$studioId, 'artwork_id'=>$artworkId]);
    return $query->fetch() ?: null;
}

/** Called inside a transaction so two submissions cannot sell the same work. */
function lock_artwork_for_sale(int $studioId, int $artworkId, bool $privateOffer = false): array
{
    $query = db()->prepare('SELECT * FROM artworks WHERE studio_id=:studio_id AND id=:id AND deleted_at IS NULL FOR UPDATE');
    $query->execute(['studio_id'=>$studioId, 'id'=>$artworkId]);
    $artwork = $query->fetch();
    if (!$artwork) throw new InvalidArgumentException('Choose an artwork.');
    if (($artwork['availability_status'] ?? '') === 'sold' || artwork_open_sale($studioId, $artworkId, true)) {
        throw new InvalidArgumentException('This work already has a sale. Open Sales to manage its payment and delivery.');
    }
    if ($privateOffer && ($artwork['record_status'] ?? '') !== 'published') {
        throw new InvalidArgumentException('Publish this work before offering a private price.');
    }
    return $artwork;
}

/** Keep lookbook choices separate; only new sale/offer forms use this filter. */
function sale_artwork_choices(int $studioId, bool $privateOffer = false): array
{
    $published = $privateOffer ? " AND a.record_status='published'" : '';
    $query = db()->prepare("SELECT a.* FROM artworks a WHERE a.studio_id=:studio_id AND a.deleted_at IS NULL AND a.catalogue_status<>'archived' AND a.availability_status<>'sold' {$published} AND NOT EXISTS (SELECT 1 FROM sales s WHERE s.studio_id=a.studio_id AND s.artwork_id=a.id AND s.status IN ('paid','unpaid')) ORDER BY a.title,a.id");
    $query->execute(['studio_id'=>$studioId]);
    return $query->fetchAll();
}
