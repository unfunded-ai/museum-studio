<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

function selected_format_ok(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo "PASS: $label\n";
}

$path = dirname(__DIR__).'/public/app/signup-samples.json';
$sample = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$featured = null;
foreach ($sample['draft']['pages']['home']['content'] as $section) {
    if (($section['type'] ?? '') === 'FeaturedWorks') {
        $featured = $section['props'];
        break;
    }
}
selected_format_ok(is_array($featured), 'Homepage has a Featured works section');
selected_format_ok(($featured['link_to'] ?? 'artwork') === 'artwork', 'Every homepage selected work opens its individual artwork page');
$selectedIds = array_map('intval', $featured['artwork_ids'] ?? []);
selected_format_ok(count($selectedIds) === 3, 'Homepage selects exactly three works');

$artworks = [];
foreach ($sample['rows']['artworks'] as $artwork) {
    $artworks[(int) $artwork['id']] = $artwork;
}
$primaryImages = [];
foreach ($sample['rows']['artwork_images'] as $image) {
    if (($image['image_role'] ?? '') === 'primary') {
        $primaryImages[(int) $image['artwork_id']] = $image;
    }
}

foreach ($selectedIds as $id) {
    selected_format_ok(($artworks[$id]['category'] ?? '') === 'Painting', 'Selected work '.$id.' is a painting');
    $image = $primaryImages[$id] ?? null;
    selected_format_ok(is_array($image), 'Selected work '.$id.' has a primary image');
    $ratio = (int) $image['pixel_width'] / (int) $image['pixel_height'];
    selected_format_ok(abs($ratio - 0.8) <= 0.051, 'Selected work '.$id.' is within 0.051 of a 4:5 image ratio');
}

echo "Homepage selected-work format checks passed.\n";
