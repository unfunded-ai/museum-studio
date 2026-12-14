<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$runtime = file_get_contents($root . '/public/app/destructive_alert_dialog_runtime.php');
$css = file_get_contents($root . '/public/assets/lookbook-actions.css');
$js = file_get_contents($root . '/public/assets/lookbook-actions.js');

foreach ([
    "str_contains(\$html, 'lb-page')" => $runtime,
    'lookbook-actions.css' => $runtime,
    'lookbook-actions.js' => $runtime,
    '.lb-header-actions .set-btn' => $css,
    '.lb-works-actions' => $css,
    '.lb-delete' => $css,
    'background: transparent' => $css,
    'border: 0' => $css,
    "document.querySelector('.lb-page')" => $js,
    "document.querySelector('.lb-works-head')" => $js,
    "worksHead.querySelector('.lb-add')" => $js,
    "action.value = 'delete'" => $js,
    "name = 'lookbook_id'" => $js,
    'Delete lookbook' => $js,
    'csrf_token' => $js,
] as $needle => $haystack) {
    if (!str_contains((string) $haystack, $needle)) {
        throw new RuntimeException('Lookbook action hierarchy contract missing: ' . $needle);
    }
}

if (str_contains($js, "document.body?.classList.contains('lb-page')")) {
    throw new RuntimeException('Lookbook page class lives on the main content element, not the body.');
}

if (str_contains($js, 'More lookbook actions') || str_contains($js, 'general.remove()')) {
    throw new RuntimeException('Lookbook header must remain unchanged; do not move actions into a More menu.');
}

if (str_contains($css, 'gallery-office') || str_contains($js, 'gallery-office')) {
    throw new RuntimeException('Lookbook action polish must remain scoped to Studio lookbooks.');
}

echo "Studio lookbook action hierarchy contract passed.\n";
