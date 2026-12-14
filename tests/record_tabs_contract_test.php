<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$css = file_get_contents($root . '/public/assets/record-tabs.css');
$js = file_get_contents($root . '/public/assets/record-tabs.js');
$runtime = file_get_contents($root . '/public/app/record_tabs_runtime.php');
$record = file_get_contents($root . '/public/app/record.php');

foreach ([
    '.record-tabs' => $css,
    // Apple-style segmented tabs (owner decision, 15 October 2026): one grey track, the chosen tab a raised white segment.
    'background: #e7e3dd' => $css,
    'border-radius: 12px' => $css,
    'border-radius: 9px' => $css,
    'background: #fff' => $css,
    'a.is-active' => $css,
    "setAttribute('role', 'tablist')" => $js,
    "setAttribute('role', 'tab')" => $js,
    "setAttribute('aria-selected'" => $js,
    "'record-tabs'" => $runtime,
    "class=\"record-tabs\"" => $record,
    "'facts' => 'Facts'" => $record,
    "'words' => 'Words'" => $record,
    "'images' => 'Images'" => $record,
    "'price' => 'Price'" => $record,
    "'interest' => 'Who wants it'" => $record,
    "'selling' => 'Selling & shipping'" => $record,
    "'paperwork' => 'Paperwork'" => $record,
    "'history' => 'History'" => $record,
] as $needle => $haystack) {
    if (!str_contains((string) $haystack, $needle)) {
        throw new RuntimeException('Artwork tabs contract missing: ' . $needle);
    }
}

if (str_contains($css, 'gallery-office')) {
    throw new RuntimeException('Shared Studio tab styling must not target Gallery Office selectors.');
}

if (str_contains($runtime, '\$page !== \'artwork\'')) {
    throw new RuntimeException('Shared Studio tab runtime must not be limited to artwork pages.');
}

if (!str_contains($css, 'box-shadow: 0 1px 3px rgba(26, 26, 25, .14), 0 0 0 1px rgba(26, 26, 25, .04)') || str_contains($css, 'border-bottom-color: var(--ink)')) {
    throw new RuntimeException('Studio section navigation must be the approved segmented tabs, with no leftover underline tabs.');
}

echo "Studio artwork tabs contract passed.\n";
