<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$record = file_get_contents($root . '/public/app/record.php');
$index = file_get_contents($root . '/public/studio/index.php');
$css = file_get_contents($root . '/public/assets/app.css');

if ($record === false || $index === false || $css === false) {
    throw new RuntimeException('The editor contract source files could not be read.');
}

$requiredEditorCopy = [
    'Facts',
    'Words',
    'Images',
    'Price',
    'Who wants it',
    'Selling & shipping',
    'Paperwork',
    'History',
    'Preview this artwork',
    'If this sells, you keep',
    'What would you like to do with this work?',
    'render_artwork_ai_panel($user,$artwork)',
];

foreach ($requiredEditorCopy as $copy) {
    if (!str_contains($record, $copy)) {
        throw new RuntimeException('The approved editor contract is missing: ' . $copy);
    }
}

if (!str_contains($index, "url('artwork', ['id' =>")) {
    throw new RuntimeException('Artwork titles no longer open the approved artwork record.');
}

foreach (['grid-template-columns: 328px minmax(0, 1fr)', '.record-rail', '.record-tabs', '.record-token-field'] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('The approved editor layout contract is missing: ' . $rule);
    }
}

echo "Artwork editor design contract tests passed.\n";
