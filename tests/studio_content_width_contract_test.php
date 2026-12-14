<?php
declare(strict_types=1);

$layoutRoot = dirname(__DIR__);
$layoutCss = file_get_contents($layoutRoot . '/public/assets/studio-layout.css');
$layoutIndex = file_get_contents($layoutRoot . '/public/studio/index.php');
$layoutDashboard = file_get_contents($layoutRoot . '/public/assets/studio-dashboard.css');
if (!is_string($layoutCss) || !is_string($layoutIndex) || !is_string($layoutDashboard)) {
    throw new RuntimeException('Studio layout sources are missing.');
}
foreach ([
    '--studio-content-gutter: clamp(24px, 5vw, 72px)',
    'body.studio-purpose-enabled .app-shell > .workspace > main.workspace-main',
    'width: 100%', 'max-width: none', 'padding-inline: var(--studio-content-gutter)',
    '.artwork-form', '.record-editor', '.lb-header', '.lb-body', '.lb-look', '.lb-share',
    '.sup-guides', '.sup-guide-article', '.record-tab-form', '.record-two-panels',
    '.record-history-grid', '.record-rail', '.record-command', '.record-tab-content',
    '.artwork-form > .form-actions', 'margin-inline: 0',
    '@media (max-width: 720px)', '--studio-content-gutter: 20px',
    '@media (max-width: 430px)', '--studio-content-gutter: 16px',
] as $layoutRule) {
    if (!str_contains($layoutCss, $layoutRule)) {
        throw new RuntimeException('Shared Studio canvas rule missing: ' . $layoutRule);
    }
}
// Check the literal server-side guard without relying on JS class injection.
$layoutGuard = strpos($layoutIndex, "if (str_contains(\$bodyClass, 'studio-purpose-enabled'))");
$layoutAsset = strpos($layoutIndex, "asset_url('assets/studio-layout.css')");
$layoutEnd = strpos($layoutIndex, 'endif', $layoutGuard === false ? 0 : $layoutGuard);
if ($layoutGuard === false || $layoutAsset === false || $layoutEnd === false || $layoutAsset < $layoutGuard || $layoutAsset > $layoutEnd) {
    throw new RuntimeException('Studio canvas must be server-loaded inside the artist-only guard.');
}
if (preg_match('/\.workspace-main[^{}]*\{[^}]*max-width\s*:\s*\d+px/s', $layoutDashboard)) {
    throw new RuntimeException('Today must not reintroduce a page-specific canvas width.');
}
echo "Global Studio content-width contract passed.\n";
