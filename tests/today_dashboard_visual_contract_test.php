<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = file_get_contents($root . '/public/assets/app.js');
$searchCss = file_get_contents($root . '/public/assets/search.css');
$appCss = file_get_contents($root . '/public/assets/app.css');
$index = file_get_contents($root . '/public/studio/index.php');
$bootstrap = file_get_contents($root . '/public/app/bootstrap.php');
$runtime = file_get_contents($root . '/public/app/studio_dashboard_runtime.php');
$dashboardCss = file_get_contents($root . '/public/assets/studio-dashboard.css');
$dashboardJs = file_get_contents($root . '/public/assets/studio-dashboard.js');
$dashboardData = file_get_contents($root . '/public/studio/studio-dashboard-data.php');

if ($loader === false || $searchCss === false || $appCss === false || $index === false
    || $bootstrap === false || $runtime === false || $dashboardCss === false
    || $dashboardJs === false || $dashboardData === false) {
    throw new RuntimeException('Today dashboard visual sources could not be read.');
}

// Newest in the studio always uses four equal tracks. minmax(0,1fr) is
// deliberate: a long no-wrap title must never enlarge its grid column and,
// through the 4:5 image ratio, make one thumbnail larger than its neighbors.
foreach ([
    '.app-page .dash-recent{grid-template-columns:repeat(4,minmax(0,1fr))}',
    '.app-page .dash-recent>a{min-width:0}',
] as $rule) {
    if (!str_contains($loader, $rule)) {
        throw new RuntimeException('Today thumbnail equal-size loader rule is missing: ' . $rule);
    }
    if (!str_contains($searchCss, $rule)) {
        throw new RuntimeException('Today thumbnail equal-size stylesheet rule is missing: ' . $rule);
    }
}

foreach ([
    '.dash-recent-image{aspect-ratio:4/5;',
    '.dash-recent-image img{width:100%;height:100%;object-fit:cover;display:block}',
    '.dash-recent-title{font-size:14px;margin-top:9px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
] as $rule) {
    if (!str_contains($appCss, $rule)) {
        throw new RuntimeException('Today thumbnail frame/title contract is missing: ' . $rule);
    }
}

foreach ([
    'class="dash-recent"',
    'class="dash-recent-image"',
    'class="dash-recent-title"',
] as $rule) {
    if (!str_contains($index, $rule)) {
        throw new RuntimeException('Today newest-artwork markup is missing: ' . $rule);
    }
}

// Negative-path guard: the final acceptance layers may not regress to plain
// repeat(4,1fr), which lets long titles contribute a larger min-content track.
foreach ([$loader, $searchCss] as $finalLayer) {
    if (str_contains($finalLayer, '.app-page .dash-recent{grid-template-columns:repeat(4,1fr)}')) {
        throw new RuntimeException('Today newest-artwork grid regressed to title-dependent track sizing.');
    }
}

// The artist home redesign is deliberately isolated from Gallery Office. The
// bootstrap loads one tiny runtime, and that runtime injects the new assets
// only when the rendered page is the Studio dashboard.
if (!str_contains($bootstrap, "require_once app_path('studio_dashboard_runtime.php');")) {
    throw new RuntimeException('Studio dashboard runtime is not loaded by bootstrap.');
}
foreach ([
    "if (\$script !== 'index.php' || \$page !== 'dashboard')",
    "str_contains(\$html, 'workspace-main dash-page')",
    "assets/studio-dashboard.css",
    "assets/studio-dashboard.js",
] as $needle) {
    if (!str_contains($runtime, $needle)) {
        throw new RuntimeException('Studio-only dashboard runtime guard is missing: ' . $needle);
    }
}

// The home page must use the approved artist hierarchy: compact attention,
// actual sales as the hero visual, and independently sized building blocks.
foreach ([
    'Needs a little attention',
    'Your sales this year',
    'Sales value',
    'Works sold',
    'studio-home-upper',
    'studio-home-three',
    'studio-home-bottom',
    'studio-money-card',
] as $needle) {
    if (!str_contains($dashboardJs, $needle)) {
        throw new RuntimeException('Studio Today redesign marker is missing: ' . $needle);
    }
}
foreach ([
    '.studio-home-upper,',
    'align-items:start;',
    '.studio-sales-card',
    '.studio-home-enhanced .dash-keep,',
] as $needle) {
    if (!str_contains($dashboardCss, $needle)) {
        throw new RuntimeException('Studio Today natural-height layout rule is missing: ' . $needle);
    }
}

// The hero chart is grounded in authenticated Studio sales. It is not the old
// inventory-value history and must not count unpaid or refunded transactions.
foreach ([
    '$user = require_auth();',
    "s.status = 'paid'",
    's.refunded_minor = 0',
    "'painting' => 'painting'",
    "'sculpture' => 'sculpture'",
    "YEAR(COALESCE(s.sold_on, DATE(s.created_at)))",
] as $needle) {
    if (!str_contains($dashboardData, $needle)) {
        throw new RuntimeException('Studio sales data contract is missing: ' . $needle);
    }
}

if (str_contains($dashboardCss, 'gallery-office') || str_contains($dashboardJs, 'gallery-office')) {
    throw new RuntimeException('Studio Today assets may not target Gallery Office.');
}

echo "Today dashboard visual contract passed.\n";
