<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = file_get_contents($root . '/public/assets/app.js');
$core = file_get_contents($root . '/public/assets/app-core.js');
$mobile = file_get_contents($root . '/public/assets/mobile.css');
$index = file_get_contents($root . '/public/studio/index.php');
$appCss = file_get_contents($root . '/public/assets/app.css');
$bootstrap = file_get_contents($root . '/public/app/bootstrap.php');
$requestSecurity = file_get_contents($root . '/public/app/request_security.php');

foreach (compact('loader', 'core', 'mobile', 'index', 'appCss', 'bootstrap', 'requestSecurity') as $name => $source) {
    if ($source === false) {
        throw new RuntimeException('Mobile contract source could not be read: ' . $name);
    }
}

foreach ([
    "input[name=\"primary_image\"][data-image-input]",
    "setAttribute('capture', 'environment')",
    "save.textContent = 'Save draft'",
    "ai.classList.add('button--secondary')",
    'assets/app-core.js',
    'assets/mobile.css',
    '.mobile-tabbar{display:none!important}',
    '.form-actions{bottom:calc(84px + env(safe-area-inset-bottom))}',
] as $needle) {
    if (!str_contains($loader, $needle)) {
        throw new RuntimeException('Approved mobile behavior is missing: ' . $needle);
    }
}

foreach ([
    'wireImageValidation',
    'studioReorder',
    '[data-drawer]',
    '[data-password-toggle]',
    '[data-picker-search]',
] as $needle) {
    if (!str_contains($core, $needle)) {
        throw new RuntimeException('Existing application behavior was not preserved in app-core.js: ' . $needle);
    }
}

foreach ([
    '@media(max-width:720px)',
    '.artwork-form>.form-section:nth-of-type(2){order:1}',
    '.artwork-table--approved .artwork-row>*:nth-child(8){display:grid!important}',
    '.drawer-tabs{flex-wrap:nowrap;overflow-x:auto',
    '.lb-grid{grid-template-columns:repeat(2,minmax(0,1fr))',
    '.gal-works{grid-template-columns:1fr',
    'env(safe-area-inset-bottom)',
    'min-height:44px',
] as $needle) {
    if (!str_contains($mobile, $needle)) {
        throw new RuntimeException('Approved mobile layout contract is missing: ' . $needle);
    }
}

foreach ([
    "['Today', 'home', 'dashboard', url()]",
    "['Sales', 'receipt', 'sales', url('sales')]",
    "['Add', 'plus', 'artwork-new', url('artwork-new')]",
    "['Lookbooks', 'book', 'lookbooks', url('lookbooks')]",
    'class="mobile-tabbar"',
] as $needle) {
    if (!str_contains($index, $needle)) {
        throw new RuntimeException('Approved phone navigation is missing: ' . $needle);
    }
}

foreach (['.mobile-tabbar', '.mobile-tab--add', 'env(safe-area-inset-bottom)'] as $needle) {
    if (!str_contains($appCss, $needle)) {
        throw new RuntimeException('Approved phone navigation styling is missing: ' . $needle);
    }
}

if (!str_contains($requestSecurity, "'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=()'")) {
    throw new RuntimeException('The approved phone camera path is blocked by the Permissions-Policy header.');
}

foreach (['#1a1a19', '#f4f2ef', '#b0400d', '#e2ded8', '#cfcac2'] as $color) {
    if (!str_contains($mobile, $color)) {
        throw new RuntimeException('Approved mobile palette token is missing: ' . $color);
    }
}

if (str_contains($mobile, '#0000ff') || str_contains($mobile, 'dodgerblue')) {
    throw new RuntimeException('An unapproved blue accent entered the mobile layer.');
}

if (str_contains($mobile, '·') || str_contains($loader, '·')) {
    throw new RuntimeException('A prohibited middot entered the phone-specific layer.');
}

echo "Museum.Studio mobile layout contract tests passed.\n";
