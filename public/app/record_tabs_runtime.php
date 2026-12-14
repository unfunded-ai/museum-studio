<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Load one consistent tab treatment anywhere the studio screens expose
 * a horizontal section switcher.
 */
function studio_record_tabs_runtime_install(): void
{
    if (PHP_SAPI === 'cli') return;

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script !== 'index.php' || defined('STUDIO_FRONT_DOOR')) return;

    ob_start(static function (string $html): string {
        if (!str_contains($html, '<body class="app-page')) return $html;

        $tabClasses = ['record-tabs', 'lb-tabs', 'people-tabs', 'sup-tabs', 'drawer-tabs', 'settings-tabs'];
        $hasTabs = false;
        foreach ($tabClasses as $tabClass) {
            if (str_contains($html, $tabClass)) {
                $hasTabs = true;
                break;
            }
        }
        if (!$hasTabs) return $html;

        $cssFile = public_path('assets/record-tabs.css');
        $jsFile = public_path('assets/record-tabs.js');
        $emailJsFile = public_path('assets/record-email-protection.js');
        $cssVersion = is_file($cssFile) ? (string) filemtime($cssFile) : APP_VERSION;
        $jsVersion = is_file($jsFile) ? (string) filemtime($jsFile) : APP_VERSION;
        $emailJsVersion = is_file($emailJsFile) ? (string) filemtime($emailJsFile) : APP_VERSION;

        $css = '<link rel="stylesheet" href="' . site_base_path() . '/assets/record-tabs.css?v=' . rawurlencode($cssVersion) . '">';
        $js = '<script src="' . site_base_path() . '/assets/record-tabs.js?v=' . rawurlencode($jsVersion) . '" defer></script>';
        $emailJs = '<script src="' . site_base_path() . '/assets/record-email-protection.js?v=' . rawurlencode($emailJsVersion) . '" defer></script>';

        if (str_contains($html, '</head>')) {
            $html = str_replace('</head>', $css . "\n</head>", $html);
        }
        if (str_contains($html, '</body>')) {
            $html = str_replace('</body>', $js . "\n" . $emailJs . "\n</body>", $html);
        }
        return $html;
    });
}

studio_record_tabs_runtime_install();
