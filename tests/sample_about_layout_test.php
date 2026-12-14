<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

function sample_about_layout_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

$manifest = json_decode(
    (string) file_get_contents(dirname(__DIR__) . '/public/app/signup-samples.json'),
    true,
    64,
    JSON_THROW_ON_ERROR
);
$sections = $manifest['draft']['pages']['about']['content'] ?? [];
$byId = [];
foreach ($sections as $section) $byId[$section['props']['id'] ?? ''] = $section;

$method = $byId['about-practice'] ?? [];
$portrait = $byId['about-portrait'] ?? [];

sample_about_layout_check(
    ($portrait['props']['secondary_style'] ?? '') === 'quote'
        && ($portrait['props']['secondary_align'] ?? '') === 'center'
        && ($portrait['props']['secondary_position'] ?? '') === 'lower',
    'Portrait note uses the shared Quote, Centre and Lower beside image choices'
);

sample_about_layout_check(
    ($method['type'] ?? '') === 'ImageWithText'
        && ($method['props']['heading'] ?? '') === 'Material and method'
        && ($method['props']['position'] ?? '') === 'right'
        && ($method['props']['alt'] ?? '') === 'Alex Rowan working on a large painting in his studio',
    'Second studio photograph sits to the right of Material and method'
);
sample_about_layout_check(
    ($method['props']['secondary_heading'] ?? '') === 'Exhibitions, collections and current work'
        && ($method['props']['secondary_body'] ?? '') !== ''
        && !isset($byId['about-studio']),
    'Exhibitions copy uses the standard second text block in the same editable section'
);

echo "Sample About layout checks passed.\n";
