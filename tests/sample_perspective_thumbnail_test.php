<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);

require dirname(__DIR__) . '/public/app/public_gallery.php';

function perspective_thumbnail_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

perspective_thumbnail_check(
    function_exists('public_artwork_thumbnail_target'),
    'Perspective thumbnail target helper exists'
);
perspective_thumbnail_check(
    function_exists('public_artwork_perspective_label'),
    'Perspective thumbnail CSS label helper exists'
);

$primary = 'assets/signup-samples/sculpture-01.webp?v=hero';
$placeholder = [
    'storage_path' => 'assets/signup-samples/sculpture-01.webp',
    'original_name' => 'css-perspective-05',
];
$ordinary = [
    'storage_path' => 'uploads/4/artworks/sculpture-side.webp',
    'original_name' => 'sculpture-side.webp',
];

perspective_thumbnail_check(
    public_artwork_perspective_label($placeholder) === 'This could be a 5th perspective',
    'Sample perspective wording is derived for a live CSS overlay'
);
perspective_thumbnail_check(
    public_artwork_thumbnail_target($placeholder, $primary, $primary) === $primary,
    'CSS perspective thumbnail opens the clean sculpture'
);
perspective_thumbnail_check(
    public_artwork_perspective_label($ordinary) === '',
    'Ordinary artwork photographs receive no placeholder wording'
);
perspective_thumbnail_check(
    public_artwork_thumbnail_target($ordinary, 'uploads/4/artworks/sculpture-side.webp?v=side', $primary) === 'uploads/4/artworks/sculpture-side.webp?v=side',
    'Ordinary artwork photographs still open themselves'
);
echo "Sample perspective thumbnail checks passed.\n";
