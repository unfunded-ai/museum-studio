<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/microsite_data.php';

function image_text_continuation_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

$defaults = microsite_section_presentation_defaults('ImageWithText');
image_text_continuation_check(
    array_key_exists('secondary_heading', $defaults)
        && array_key_exists('secondary_body', $defaults),
    'Every image-and-text section supports an optional second text block'
);

$editorSource = (string) file_get_contents(dirname(__DIR__) . '/frontend/microsite/editor.jsx');
$editorBundle = (string) file_get_contents(dirname(__DIR__) . '/public/assets/microsite-editor.js');
foreach (['Quote text', 'Extra text', 'Heading above this text (optional)', 'Position beside the image', 'Add a quote beside this image'] as $label) {
    image_text_continuation_check(
        str_contains($editorSource, $label) && str_contains($editorBundle, $label),
        'CMS editor exposes ' . $label
    );
}

echo "Image-and-text continuation editor checks passed.\n";
