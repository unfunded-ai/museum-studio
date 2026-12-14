<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/studio_hosts.php';

/**
 * Where the artist's website lives: on the address where Museum.Studio is
 * installed. Nothing here picks a host by name. The website is the plain
 * address of this install (mariapaints.example, /work, /about ...); the studio is /studio.
 */
function microsite_install_origin(): string
{
    return studio_canonical_origin();
}

/** The host (and port, if any) of this install, as shown on printed pieces and labels. */
function microsite_install_host(): string
{
    $origin = microsite_install_origin();
    return $origin === '' ? '' : (string) parse_url($origin, PHP_URL_HOST) . (($port = parse_url($origin, PHP_URL_PORT)) ? ':' . $port : '');
}

/** The full address of one artist's published website on this install. */
function microsite_site_url(array $site, array $query = []): string
{
    return microsite_install_origin() . website_url((string) ($query['site_page'] ?? 'home'), array_diff_key($query, ['site_page' => 1]));
}

/**
 * Where this install lives on its web address: '' for a plain address such as
 * mariapaints.example, '/art' when it sits in a sub-folder. Found from the running
 * script, so it is right for the website (index.php) and for the studio (studio/index.php).
 */
function site_base_path(): string
{
    if (PHP_SAPI === 'cli') return '';
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('~^(.*)/studio/(?:signup/)?[^/]+\.php$~D', $script, $match) === 1) return rtrim($match[1], '/');
    $dir = str_replace('\\', '/', dirname($script));
    return $dir === '/' || $dir === '.' ? '' : rtrim($dir, '/');
}

/** The studio's own address: /studio on this install. */
function studio_base_path(): string
{
    return site_base_path() . '/studio';
}

/**
 * Website addresses are clean (/work, /about, /work/my-painting) on a server that sends
 * unknown paths to index.php: Apache and LiteSpeed through the shipped .htaccess, and PHP's
 * built-in server on its own. Other servers (nginx) turn it on with 'app' => ['clean_urls' => true]
 * after adding the one try_files line from the install notes. Otherwise the plain
 * ?site_page=work form is used, which works everywhere.
 */
function website_clean_urls(): bool
{
    $configured = config('app.clean_urls', null);
    if (is_bool($configured)) return $configured;
    $software = strtolower((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''));
    return PHP_SAPI === 'cli' || str_contains($software, 'apache') || str_contains($software, 'litespeed') || str_contains($software, 'development server');
}

/**
 * An address on the artist's public website, from the site root: 'home', 'work', 'about',
 * 'exhibitions', 'press', 'contact', or 'artwork' (with the work's slug or id).
 */
function website_url(string $page = 'home', array $query = [], string $slug = '', int $artworkId = 0): string
{
    $base = site_base_path();
    $clean = website_clean_urls();
    // Which site and which studio are no longer part of an address: the install has one website.
    $query = array_diff_key($query, ['page' => 1, 'site' => 1, 'site_page' => 1, 'studio' => 1]);
    if ($page === 'artwork') {
        if ($slug !== '') {
            $path = $clean ? $base . '/work/' . rawurlencode($slug) : $base . '/';
            if (!$clean) $query = ['work' => $slug] + $query;
        } else {
            $path = $base . '/';
            $query = ['work_id' => $artworkId] + $query;
        }
    } elseif ($page === 'home' || $page === '') {
        $path = $base . '/';
    } elseif ($clean) {
        $path = $base . '/' . $page;
    } else {
        $path = $base . '/';
        $query = ['site_page' => $page] + $query;
    }
    $queryString = http_build_query($query);
    return $queryString === '' ? $path : $path . '?' . $queryString;
}
