<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$runtime = file_get_contents($root . '/public/app/studio_dashboard_runtime.php');
$alignment = file_get_contents($root . '/public/assets/studio-dashboard-alignment.css');
$layout = file_get_contents($root . '/public/assets/studio-dashboard-layout.js');

if ($runtime === false || $alignment === false || $layout === false) {
    throw new RuntimeException('Studio dashboard alignment sources could not be read.');
}

foreach ([
    'assets/studio-dashboard-alignment.css',
    'assets/studio-dashboard-layout.js',
] as $asset) {
    if (!str_contains($runtime, $asset)) {
        throw new RuntimeException('Studio Today alignment asset is not loaded: ' . $asset);
    }
}

foreach ([
    '.studio-home-lower-layout {',
    'width: 100%;',
    'grid-template-columns: repeat(3, minmax(0, 1fr));',
    '.studio-home-lower-left {',
    'grid-column: span 1;',
    'flex-direction: column;',
    '.studio-home-lower-right {',
    'grid-column: span 2;',
    'align-items: stretch;',
    '.studio-home-lower-top {',
    'grid-template-columns: repeat(2, minmax(0, 1fr)) !important;',
    '.studio-home-lower-recent {',
    'height: auto !important;',
    'min-height: 0 !important;',
] as $needle) {
    if (!str_contains($alignment, $needle)) {
        throw new RuntimeException('Studio Today packed alignment rule is missing: ' . $needle);
    }
}

foreach ([
    "root.querySelector('.studio-home-three')",
    "root.querySelector('.studio-home-bottom')",
    "layout.className = 'studio-home-lower-layout'",
    "left.className = 'studio-home-lower-left studio-home-three studio-home-bottom'",
    "right.className = 'studio-home-lower-right'",
    "top.className = 'studio-home-lower-top studio-home-three'",
    "recentWrap.className = 'studio-home-lower-recent studio-home-bottom'",
    'lower.replaceWith(layout);',
    'bottom.remove();',
] as $needle) {
    if (!str_contains($layout, $needle)) {
        throw new RuntimeException('Studio Today packed layout behavior is missing: ' . $needle);
    }
}

if (str_contains($alignment, 'gallery-office') || str_contains($layout, 'gallery-office')) {
    throw new RuntimeException('Studio Today alignment rules may not target Gallery Office.');
}

echo "Studio dashboard alignment contract passed.\n";
