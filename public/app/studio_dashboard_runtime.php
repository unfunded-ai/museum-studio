<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Studio Today is progressively enhanced so the artist dashboard can evolve
 * so presentation logic stays out of the rest of the app. The output filter
 * only runs for the authenticated Studio root page and only injects assets
 * when the rendered page is actually the Studio dashboard.
 */
function studio_dashboard_runtime_asset(string $path): string
{
    $normalized = ltrim($path, '/');
    $file = public_path($normalized);
    $version = is_file($file) ? (string) filemtime($file) : APP_VERSION;
    return site_base_path() . '/' . $normalized . '?v=' . rawurlencode($version);
}

function studio_dashboard_runtime_install(): void
{
    if (PHP_SAPI === 'cli' || defined('STUDIO_FRONT_DOOR')) {
        return;
    }

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $page = (string) ($_GET['page'] ?? 'dashboard');
    if ($script !== 'index.php' || $page !== 'dashboard') {
        return;
    }

    ob_start(static function (string $html): string {
        if (!str_contains($html, 'workspace-main dash-page')) {
            return $html;
        }

        $css = '<link rel="stylesheet" href="' . h(studio_dashboard_runtime_asset('assets/studio-dashboard.css')) . '">'
            . "\n" . '<link rel="stylesheet" href="' . h(studio_dashboard_runtime_asset('assets/studio-dashboard-alignment.css')) . '">';
        $js = '<script src="' . h(studio_dashboard_runtime_asset('assets/studio-dashboard.js')) . '" defer></script>'
            . "\n" . '<script src="' . h(studio_dashboard_runtime_asset('assets/studio-dashboard-layout.js')) . '" defer></script>';

        if (str_contains($html, '</head>')) {
            $html = str_replace('</head>', $css . "\n</head>", $html);
        }
        if (str_contains($html, '</body>')) {
            $html = str_replace('</body>', $js . "\n</body>", $html);
        }
        return $html;
    });
}

studio_dashboard_runtime_install();
