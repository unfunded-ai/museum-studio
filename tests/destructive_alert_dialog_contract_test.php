<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$bootstrap = file_get_contents($root . '/public/app/bootstrap.php');
$runtime = file_get_contents($root . '/public/app/destructive_alert_dialog_runtime.php');
$css = file_get_contents($root . '/public/assets/destructive-alert-dialog.css');
$js = file_get_contents($root . '/public/assets/destructive-alert-dialog.js');
$record = file_get_contents($root . '/public/app/record.php');
$modules = file_get_contents($root . '/public/app/modules.php');

foreach ([
    "require_once app_path('destructive_alert_dialog_runtime.php')" => $bootstrap,
    'destructive-alert-dialog.css' => $runtime,
    'destructive-alert-dialog.js' => $runtime,
    '<body class="app-page' => $runtime,
    '.museum-alert-layer' => $css,
    '.museum-alert-backdrop' => $css,
    '.museum-alert-dialog' => $css,
    '.museum-alert-cancel' => $css,
    '.museum-alert-action' => $css,
    'role="alertdialog"' => $js,
    'aria-modal="true"' => $js,
    'new WeakSet()' => $js,
    'remove_images[]' => $js,
    "fieldValue(form, 'module_action')" => $js,
    "fieldValue(form, 'record_section')" => $js,
    'form.reportValidity()' => $js,
    'form.requestSubmit' => $js,
    'input[type="submit"]' => $js,
    'button[type="submit"]' => $js,
    'Delete this artwork entry?' => $js,
    'Remove this person?' => $js,
    'Remove this offer?' => $js,
    'Delete this lookbook?' => $js,
    'Cancel this sale?' => $js,
    'Record the full refund?' => $js,
    'Remove this image?' => $js,
    'name="record_section" value="delete"' => $record,
    'name="remove_images[]"' => $record,
    'name="module_action" value="delete"' => $modules,
    'name="module_action" value="cancel"' => $modules,
    'name="module_action" value="refund"' => $modules,
] as $needle => $haystack) {
    if (!str_contains((string) $haystack, $needle)) {
        throw new RuntimeException('Destructive alert-dialog contract missing: ' . $needle);
    }
}


if (!str_contains($js, 'button:not([type]), button[type="submit"]')) {
    throw new RuntimeException('Only actual submit controls should trigger the destructive dialog automatically.');
}

if (str_contains($js, 'a[href') && str_contains($js, 'textContent') && str_contains($js, 'Cancel')) {
    throw new RuntimeException('Benign Cancel links must not be promoted to destructive confirmations by text alone.');
}

echo "Studio destructive alert-dialog contract passed.\n";
