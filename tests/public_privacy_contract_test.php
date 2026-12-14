<?php

declare(strict_types=1);

/**
 * Nothing private may reach a collector.
 *
 * The public pages select artworks and lookbooks with a wildcard, so every
 * private column on those tables is sitting in scope on a page anyone can
 * open. Nothing is leaking today, but only because no line prints it, and a
 * single well meaning fallback is enough to change that.
 *
 * On 2026-08-18 exactly that had happened. The public artwork page fell back
 * to the concept note when a work had no description, so a collector was shown
 * whatever private working note the artist had jotted down on Add a work. The
 * artist was never told it could be published and could not even edit it from
 * the Words tab.
 *
 * This test exists so that mistake cannot be made twice.
 */

$root = dirname(__DIR__);
$public = file_get_contents($root . '/public/app/public_gallery.php');

function privacy_contract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Public privacy contract failed: ' . $message);
    }
}

/**
 * Artwork columns the artist fills in for themselves or for the AI, never for
 * a collector. If one of these is ever printed on a public page, that is a
 * privacy fault, not a formatting preference.
 */
$privateArtworkFields = [
    'concept_note'          => 'the private note the artist writes on Add a work',
    'ai_guidance'           => 'the artist\'s instructions to the AI',
    'visual_interpretation' => 'the AI\'s working notes about the image',
    'warnings'              => 'the artist\'s notes to themselves before publishing',
    'readiness_checks'      => 'internal readiness state',
    'ai_provider'           => 'which AI service was used',
    'ai_model'              => 'which AI model was used',
    'ai_status'             => 'internal AI state',
    'created_by_user_id'    => 'internal user identifiers',
];

foreach ($privateArtworkFields as $field => $why) {
    privacy_contract(
        !str_contains($public, "['" . $field . "']"),
        $field . ' must never appear on a public page, it is ' . $why
    );
}

/**
 * Offer sheets carry the money. private_note is the artist's own reminder and
 * discount_percent reveals how soft the asking price is. Neither belongs in
 * front of the person being quoted, and the query must not pull them in with a
 * wildcard either.
 */
foreach (['private_note', 'discount_percent'] as $field) {
    privacy_contract(
        !str_contains($public, "offer['" . $field . "']"),
        $field . ' must never be shown to the person receiving the offer'
    );
}

privacy_contract(
    !str_contains($public, 'SELECT p.*'),
    'the offer sheet must name its columns, so a new private column is not published by default'
);

/**
 * A private price link is meant for one person. Share previews would render
 * the work and its discounted price in every chat window the link travels
 * through, including ones the artist never sent it to.
 */
$offerSection = substr($public, (int) strpos($public, "render_public_head('A price for"));
privacy_contract(
    !str_contains(substr($offerSection, 0, 400), "'image'=>"),
    'the private offer sheet must not carry a share image'
);

echo "Public privacy contract passed." . PHP_EOL;
