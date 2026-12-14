<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Load one consistent destructive confirmation layer across the signed-in
 * studio screens.
 */
function studio_destructive_alert_dialog_runtime_install(): void
{
    if (PHP_SAPI === 'cli') return;

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script !== 'index.php' || defined('STUDIO_FRONT_DOOR')) return;

    ob_start(static function (string $html): string {
        if (!str_contains($html, '<body class="app-page')) return $html;

        $cssFile = public_path('assets/destructive-alert-dialog.css');
        $jsFile = public_path('assets/destructive-alert-dialog.js');
        $cssVersion = is_file($cssFile) ? (string) filemtime($cssFile) : APP_VERSION;
        $jsVersion = is_file($jsFile) ? (string) filemtime($jsFile) : APP_VERSION;

        $css = '<link rel="stylesheet" href="' . site_base_path() . '/assets/destructive-alert-dialog.css?v=' . rawurlencode($cssVersion) . '">';
        $js = '<script src="' . site_base_path() . '/assets/destructive-alert-dialog.js?v=' . rawurlencode($jsVersion) . '" data-cancel-sale-copy="' . htmlspecialchars(t('sales.cancel.dialog_description', 'The unpaid sale will be canceled and kept in your history. No refund is recorded, and the artwork becomes available again.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" defer></script>';

        if (str_contains($html, 'people-page')) {
            $peopleCssFile = public_path('assets/people-actions.css');
            $peopleJsFile = public_path('assets/people-actions.js');
            $peopleCssVersion = is_file($peopleCssFile) ? (string) filemtime($peopleCssFile) : APP_VERSION;
            $peopleJsVersion = is_file($peopleJsFile) ? (string) filemtime($peopleJsFile) : APP_VERSION;
            $css .= "\n" . '<link rel="stylesheet" href="' . site_base_path() . '/assets/people-actions.css?v=' . rawurlencode($peopleCssVersion) . '">';
            $js .= "\n" . '<script src="' . site_base_path() . '/assets/people-actions.js?v=' . rawurlencode($peopleJsVersion) . '" defer></script>';
        }

        if (str_contains($html, 'lb-page')) {
            $lookbookCssFile = public_path('assets/lookbook-actions.css');
            $lookbookJsFile = public_path('assets/lookbook-actions.js');
            $lookbookCssVersion = is_file($lookbookCssFile) ? (string) filemtime($lookbookCssFile) : APP_VERSION;
            $lookbookJsVersion = is_file($lookbookJsFile) ? (string) filemtime($lookbookJsFile) : APP_VERSION;
            $css .= "\n" . '<link rel="stylesheet" href="' . site_base_path() . '/assets/lookbook-actions.css?v=' . rawurlencode($lookbookCssVersion) . '">';
            $js .= "\n" . '<script src="' . site_base_path() . '/assets/lookbook-actions.js?v=' . rawurlencode($lookbookJsVersion) . '" defer></script>';
        }

        if (str_contains($html, '</head>')) {
            $html = str_replace('</head>', $css . "\n</head>", $html);
        }
        if (str_contains($html, '</body>')) {
            $html = str_replace('</body>', $js . "\n</body>", $html);
        }
        return $html;
    });
}

studio_destructive_alert_dialog_runtime_install();
