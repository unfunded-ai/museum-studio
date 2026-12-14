<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$css = file_get_contents($root . '/public/assets/search.css');
if ($css === false) {
    throw new RuntimeException('Studio search/global-shell stylesheet could not be read.');
}

$marker = '/* Museum.Studio compact button system, 2026-08-26.';
$start = strpos($css, $marker);
if ($start === false) {
    throw new RuntimeException('Studio compact button system is missing.');
}
// Inspect the compact-button block only, not subsequent page-layout rules.
$end = strpos($css, '/* Studio Sales right rail + global help-card correction', $start);
if ($end === false) throw new RuntimeException('Compact button block boundary is missing.');
$compact = substr($css, $start, $end - $start);

foreach ([
    // The shared Studio header uses the approved compact Search control.
    // Gallery retains its existing larger Search control through scoped CSS.
    '--global-action-width:124px;',
    '--global-action-height:38px;',
    'body.app-page:not(.gallery-office-page) .button,',
    'body.app-page:not(.gallery-office-page) .sale-action,',
    'body.app-page:not(.gallery-office-page) .set-btn,',
    'body.app-page:not(.gallery-office-page) .people-save,',
    'body.app-page:not(.gallery-office-page) .record-publish,',
    'body.app-page:not(.gallery-office-page) .stats-close,',
    'min-height:32px!important;',
    'font-size:12px!important;',
    'body.app-page:not(.gallery-office-page) .sale-action{',
    'font-size:11.5px!important;',
    'body.app-page:not(.gallery-office-page) .global-search-button,',
    'body.app-page:not(.gallery-office-page) .dash-add{',
    'width:120px!important;',
    'height:36px!important;',
    'body.app-page:not(.gallery-office-page) .workspace-main>.page-heading .works-action,',
    'width:134px!important;',
    'height:32px!important;',
    'grid-template-columns:56px minmax(0,1fr) 150px 120px!important;',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Studio compact button rule is missing: ' . $rule);
    }
}

// The owner asked for buttons specifically. Do not let this global scale pass
// spill into navigation, tabs, chips, toggles or form controls.
foreach ([
    '.nav-item',
    '.record-tabs',
    '.settings-tabs',
    '.lb-tabs',
    '.lb-chip',
    '.set-toggle',
    'input,',
    'select,',
    'textarea',
    '.gallery-office-page .button',
] as $rejected) {
    if (str_contains($compact, $rejected)) {
        throw new RuntimeException('Studio compact button system leaked into a non-button or Gallery control: ' . $rejected);
    }
}

// Icon dimensions are intentionally not part of the compact pass. The button
// boxes and labels get quieter while the existing icon system remains intact.
if (preg_match('/compact button system[\s\S]*?\bsvg\s*\{/i', $compact)) {
    throw new RuntimeException('Studio compact button system must not resize icons.');
}

echo "Studio compact button scale contract passed.\n";
