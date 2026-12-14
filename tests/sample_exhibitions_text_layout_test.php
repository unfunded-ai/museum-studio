<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

function sample_exhibitions_layout_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}

$root = dirname(__DIR__);
$manifest = json_decode(
    (string) file_get_contents($root . '/public/app/signup-samples.json'),
    true,
    64,
    JSON_THROW_ON_ERROR
);
$sections = $manifest['draft']['pages']['exhibitions']['content'] ?? [];
$intro = null;
foreach ($sections as $section) {
    if (($section['props']['id'] ?? '') === 'exhibitions-introduction') {
        $intro = $section;
        break;
    }
}

sample_exhibitions_layout_check(is_array($intro), 'Exhibitions introduction exists');
sample_exhibitions_layout_check(($intro['type'] ?? '') === 'Text', 'Exhibitions introduction remains a standard Text section');
sample_exhibitions_layout_check(
    ($intro['props']['text_layout'] ?? 'reading') === 'wide',
    'Exhibitions introduction selects the shared wide one-column layout'
);

echo "Sample Exhibitions text layout checks passed.\n";
