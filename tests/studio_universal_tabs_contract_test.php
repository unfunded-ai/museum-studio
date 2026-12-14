<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$css = file_get_contents($root . '/public/assets/record-tabs.css');
$js = file_get_contents($root . '/public/assets/record-tabs.js');
$runtime = file_get_contents($root . '/public/app/record_tabs_runtime.php');
$modules = file_get_contents($root . '/public/app/modules.php');
$settings = file_get_contents($root . '/public/app/settings_approved.php');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$tabClasses = ['record-tabs', 'lb-tabs', 'people-tabs', 'sup-tabs', 'drawer-tabs', 'settings-tabs'];
foreach ($tabClasses as $class) {
    $assert(str_contains($css, '.' . $class), "Shared tab CSS must cover {$class}.");
    $assert(str_contains($js, "'.{$class}'"), "Shared tab JS must enhance {$class}.");
    $assert(str_contains($runtime, "'{$class}'"), "Runtime must recognize {$class}.");
}

$assert(str_contains($modules, 'class="lb-tabs"'), 'Lookbook sections must remain a real tab group.');
$assert(str_contains($modules, 'class="people-tabs"'), 'People sections must remain a real tab group.');
$assert(str_contains($settings, 'class="drawer-tabs"'), 'Settings drawer sections must remain a real tab group.');

$assert(!str_contains($runtime, '\$page !== \'artwork\''), 'Tab runtime must not be limited to artwork pages.');
// Apple-style segmented tabs across Studio (owner decision, 15 October 2026, replacing underlined tabs).
$assert(str_contains($css, 'background: #e7e3dd') && str_contains($css, 'border-radius: 12px'), 'Studio tabs sit in one soft grey track.');
$assert(str_contains($css, 'a.is-active') && str_contains($css, 'background: #fff'), 'The chosen Studio tab is a raised white segment.');
$assert(!str_contains($css, 'border-bottom-color: var(--ink)'), 'No leftover underline tabs.');
$assert(str_contains($js, "setAttribute('role', 'tablist')"), 'Tab groups must receive tablist semantics.');
$assert(str_contains($js, "setAttribute('aria-selected'"), 'Tabs must expose selected state.');

fwrite(STDOUT, "Studio universal tabs contract: OK\n");
