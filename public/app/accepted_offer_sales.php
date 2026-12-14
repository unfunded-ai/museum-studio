<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/** Offers still needing a sale, including older sales recorded without an offer link. */
function accepted_offers_needing_sale(int $studioId): array
{
    $statement = db()->prepare("SELECT p.*, c.name FROM private_prices p
        JOIN artworks a ON a.id=p.artwork_id AND a.studio_id=p.studio_id AND a.deleted_at IS NULL
        JOIN contacts c ON c.id=p.contact_id AND c.studio_id=p.studio_id
        WHERE p.studio_id=:studio_id AND p.status='accepted'
        AND NOT EXISTS (SELECT 1 FROM sales s WHERE s.studio_id=p.studio_id AND (s.private_price_id=p.id OR s.artwork_id=p.artwork_id) AND s.status IN ('paid','unpaid'))
        ORDER BY p.accepted_at DESC, p.id DESC");
    $statement->execute(['studio_id'=>$studioId]);
    return $statement->fetchAll();
}

/**
 * A taken offer that is re-opened, turned down, withdrawn or removed no longer holds the work
 * ("he changed his mind"), unless an open sale or another taken offer still does (25 Oct 2026).
 */
function private_price_release_hold(int $studioId, int $artworkId, string $now): void
{
    if (artwork_open_sale($studioId, $artworkId)) return;
    $other = db()->prepare("SELECT COUNT(*) FROM private_prices WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND status='accepted'");
    $other->execute(['studio_id' => $studioId, 'artwork_id' => $artworkId]);
    if ((int) $other->fetchColumn() > 0) return;
    db()->prepare("UPDATE artworks SET availability_status='available',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id AND availability_status='reserved'")
        ->execute(['updated_at' => $now, 'id' => $artworkId, 'studio_id' => $studioId]);
}

function accepted_offer_sale_url(array $offer): string
{
    return url('sales', ['artwork_id'=>(int)$offer['artwork_id'], 'private_price_id'=>(int)$offer['id']]) . '#record-a-sale';
}

function accepted_offer_sale_defaults(array $offer): array
{
    return [
        'private_price_id'=>(string)$offer['id'],
        'contact_id'=>(string)$offer['contact_id'],
        'artwork_amount'=>number_format((int)$offer['price_minor']/100, 2, '.', ''),
        'shipping_amount'=>($offer['shipping_price_mode'] ?? 'separate') === 'not_set' ? '' : number_format((int)$offer['shipping_minor']/100, 2, '.', ''),
    ];
}

/** Keep accepted terms unless the artist deliberately enters a different charge. */
function accepted_offer_sale_shipping(array $offer, mixed $amount): array
{
    if (!is_string($amount)) throw new InvalidArgumentException('Enter a valid shipping amount.');
    $charge = trim($amount) === '' ? null : shipping_pricing_amount($amount);
    if ($charge === null || $charge === (int)$offer['shipping_minor']) {
        return ['mode'=>$offer['shipping_price_mode'] ?? 'separate', 'charge_minor'=>(int)$offer['shipping_minor'], 'note'=>(string)($offer['shipping_terms_note'] ?? '')];
    }
    return ['mode'=>'separate', 'charge_minor'=>$charge, 'note'=>(string)($offer['shipping_terms_note'] ?? '')];
}
