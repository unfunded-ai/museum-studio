<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$js = file_get_contents($root . '/public/assets/record-tabs.js');

$needles = [
    "document.querySelector('.record-tabs')",
    "event.preventDefault()",
    'fetch(url.href',
    "document.querySelector('.record-tab-content')",
    "parsed.querySelector('.record-tab-content')",
    'history.pushState',
    "window.addEventListener('popstate'",
    "input[name=\"return_tab\"]",
    'location.href = url.href',
    "const cache = new Map()",
    "wireDynamicContent(content)",
];

foreach ($needles as $needle) {
    if (!str_contains((string) $js, $needle)) {
        throw new RuntimeException('Artwork partial-tab navigation contract missing: ' . $needle);
    }
}

fwrite(STDOUT, "Artwork partial tab navigation contract passed.\n");
