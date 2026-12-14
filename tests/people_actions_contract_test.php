<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$runtime = file_get_contents($root . '/public/app/destructive_alert_dialog_runtime.php');
$css = file_get_contents($root . '/public/assets/people-actions.css');
$js = file_get_contents($root . '/public/assets/people-actions.js');

foreach ([
    'people-actions.css' => $runtime,
    'people-actions.js' => $runtime,
    "str_contains(\$html, 'people-page')" => $runtime,
    '.people-form-actions' => $css,
    'grid-template-columns: repeat(2, minmax(0, 1fr))' => $css,
    'margin-top: 28px' => $css,
    'min-height: 44px' => $css,
    '.people-form-actions .set-btn--danger' => $css,
    'order: 1' => $css,
    '.people-form-actions .people-save' => $css,
    'order: 2' => $css,
    '.people-row-actions' => $css,
    '.people-row-remove' => $css,
    "actionsHeading.textContent = 'Actions'" => $js,
    "button.textContent = 'Remove'" => $js,
    "action.value = 'delete'" => $js,
    "id.name = 'contact_id'" => $js,
    "formActions.insertBefore(remove, save)" => $js,
    "remove.removeAttribute('onclick')" => $js,
] as $needle => $haystack) {
    if (!str_contains((string) $haystack, $needle)) {
        throw new RuntimeException('People actions contract missing: ' . $needle);
    }
}


echo "Studio People actions contract passed.\n";
