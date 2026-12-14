<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$schema = file_get_contents($root . '/public/app/schema.php');
$wallViews = file_get_contents($root . '/public/app/wall_views.php');
$public = file_get_contents($root . '/public/app/public_gallery.php');
$modules = file_get_contents($root . '/public/app/modules.php');
$index = file_get_contents($root . '/public/studio/index.php');
$javascript = file_get_contents($root . '/public/assets/wall-view.js');
$css = file_get_contents($root . '/public/assets/app.css');
foreach (compact('schema', 'wallViews', 'public', 'modules', 'index', 'javascript', 'css') as $name => $source) {
    if ($source === false) throw new RuntimeException('Wall-view source could not be read: ' . $name);
}

foreach ([
    '0013_artwork_wall_views', 'CREATE TABLE IF NOT EXISTS artwork_wall_views',
    'UNIQUE KEY uq_wall_view_token', 'UNIQUE KEY uq_wall_view_tenant_id',
    'FOREIGN KEY (studio_id, primary_artwork_id) REFERENCES artworks(studio_id, id)',
    'wall_view_id', 'fk_gallery_inquiry_wall_view', 'chk_wall_view_measurement',
] as $token) {
    if (!str_contains($schema, $token)) throw new RuntimeException('Missing wall-view schema contract: ' . $token);
}

foreach ([
    "if (\$page === 'public-wall-view')", 'http_response_code(410)',
] as $token) {
    if (!str_contains($index, $token)) throw new RuntimeException('Missing wall-view route contract: ' . $token);
}

foreach ([
    'See it on your wall', 'Photograph of your wall', 'Mark one known distance',
    'Compare on the wall', 'Compare no more than four works at once',
    'Save wall view', 'Include with an inquiry', 'wall_view_eligible_artworks',
    "header('Referrer-Policy: no-referrer')", 'noindex, nofollow, noarchive',
    "AND a.record_status='published'", "AND a.public_site_visible=1",
    "WHERE id=:id AND studio_id=:studio_id",
] as $token) {
    if (!str_contains($wallViews, $token)) throw new RuntimeException('Missing wall-view workflow contract: ' . $token);
}

foreach ([
    'data-wall-measurement', 'scalePixelsPerUnit', 'Math.hypot',
    "placements.length < 4", "conversion(String(artwork.dimension_unit), unitInput.value)",
    'setPointerCapture', 'data-save-calibration',
] as $token) {
    if (!str_contains($javascript, $token)) throw new RuntimeException('Missing accurate-scale interaction contract: ' . $token);
}

if (str_contains($public, 'public_wall_view_link($art)') || str_contains($public, 'name="wall_view_token"') || str_contains($index, '    render_public_wall_view();')) {
    throw new RuntimeException('Deferred room previews must have no public entry or active route.');
}
if (!str_contains($public, 'primary_artwork_id=:artwork_id AND saved_at IS NOT NULL')) {
    throw new RuntimeException('An unsaved or cross-artwork wall view can be attached to an inquiry.');
}
if (!str_contains($modules, 'wall_view_token') || !str_contains($modules, 'Collector wall view')) {
    throw new RuntimeException('The artist cannot open the collector wall view from Messages.');
}
foreach (['.wall-view-layout{', '.wall-view-stage{', '.wall-view-artwork{', '@media(max-width:640px)', '.inquiry-wall-view{'] as $token) {
    if (!str_contains($css, $token)) throw new RuntimeException('Missing wall-view visual contract: ' . $token);
}

echo "Wall-view contract test passed.\n";
