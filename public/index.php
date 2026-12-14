<?php

declare(strict_types=1);

/**
 * The front door. The plain address of this install (mariapaints.example) is the artist's
 * public website: home, Work, About, artwork pages. The studio, where the artist signs in
 * and runs everything, is at /studio/.
 *
 * Website pages have clean addresses (/work, /about, /work/my-painting). A server that sends
 * unknown paths here (.htaccess on Apache, PHP's built-in server) serves them as they are;
 * on any other server the plain form (/?site_page=work, /?work=my-painting) works as well.
 */
define('STUDIO_FRONT_DOOR', true);

require __DIR__ . '/app/crash_error.php';
studio_crash_install();
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/entry_shared.php';

/** Send the visitor to another address. A form that was posted keeps its method (307). */
function front_door_redirect(string $location, bool $permanent): never
{
    $get = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
    header('Location: ' . $location, true, $get ? ($permanent ? 301 : 302) : 307);
    exit;
}

// A fresh install has no studio yet: the setup wizard is in the studio.
if (!installed()) {
    front_door_redirect(studio_base_path() . '/', false);
}

// Old addresses. /?page=... was the studio; /?page=microsite-public&site=... was the website.
$oldPage = $_GET['page'] ?? null;
if (is_string($oldPage) && $oldPage !== '') {
    $rest = array_diff_key($_GET, ['page' => 1, 'site' => 1, 'site_page' => 1, 'studio' => 1, 'slug' => 1, 'id' => 1]);
    $slug = is_string($_GET['slug'] ?? null) ? trim($_GET['slug']) : '';
    $workId = is_string($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
    if ($oldPage === 'microsite-public' && is_string($_GET['site'] ?? null)) {
        $sitePage = is_string($_GET['site_page'] ?? null) ? $_GET['site_page'] : 'home';
        front_door_redirect(website_url($sitePage, $rest), true);
    }
    // A work's own address: with the website named, or the older plain one without a studio named.
    if ($oldPage === 'public-artwork' && ($slug !== '' || $workId > 0) && (isset($_GET['site']) || !isset($_GET['studio']))) {
        front_door_redirect(website_url('artwork', $rest, $slug, $workId), true);
    }
    front_door_redirect(studio_base_path() . '/?' . (string) ($_SERVER['QUERY_STRING'] ?? ''), false);
}

// Which page of the website? A clean path first, the plain form second.
$base = site_base_path();
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = rawurldecode($path);
if ($base !== '' && str_starts_with($path, $base)) $path = substr($path, strlen($base));
$path = trim((string) preg_replace('~^/index\.php~', '', $path), '/');
$segments = $path === '' ? [] : explode('/', $path);

// Old sign-up addresses: there is no sign-up on a self-hosted copy, so they open the sign-in page.
if ($segments === ['signup'] || $segments === ['studio', 'signup']) {
    front_door_redirect(studio_base_path() . '/?page=login', false);
}

$sitePage = 'home';
$artworkSlug = '';
$artworkId = 0;
$known = ['work', 'about', 'exhibitions', 'press', 'contact'];
if ($segments === []) {
    $wanted = is_string($_GET['site_page'] ?? null) ? $_GET['site_page'] : 'home';
    $sitePage = in_array($wanted, array_merge(['home'], $known), true) ? $wanted : '';
    if (is_string($_GET['work'] ?? null) && $_GET['work'] !== '') { $artworkSlug = $_GET['work']; $sitePage = 'artwork'; }
    elseif (is_string($_GET['work_id'] ?? null) && (int) $_GET['work_id'] > 0) { $artworkId = (int) $_GET['work_id']; $sitePage = 'artwork'; }
} elseif (count($segments) === 1 && in_array($segments[0], $known, true)) {
    $sitePage = $segments[0];
} elseif (count($segments) === 2 && $segments[0] === 'work' && $segments[1] !== '') {
    $sitePage = 'artwork';
    $artworkSlug = $segments[1];
} else {
    $sitePage = '';
}
if ($sitePage === '') {
    http_response_code(404);
    echo 'Page not found.';
    exit;
}

// The install has one artist studio, the owner's. Its website is the root.
$statement = db()->query("SELECT s.*, u.display_name FROM studios s JOIN users u ON u.id = s.owner_user_id WHERE s.status = 'active' AND s.account_kind = 'artist' ORDER BY s.id LIMIT 1");
$studio = $statement ? $statement->fetch(PDO::FETCH_ASSOC) : false;
if (!$studio) {
    front_door_redirect(studio_base_path() . '/', false);
}
$statement = db()->prepare('SELECT slug FROM microsite_sites WHERE studio_id = ?');
$statement->execute([(int) $studio['id']]);
$siteSlug = (string) $statement->fetchColumn();
if ($siteSlug === '') {
    // No website made yet: the same Coming soon page.
    http_response_code(200);
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, follow, noarchive');
    $studio['display_name'] = studio_scoped_display_name((int) $studio['id'], (string) $studio['display_name']);
    microsite_render_offline(['studio_id' => (int) $studio['id']], $studio);
    exit;
}

$_GET['site'] = $siteSlug;
if ($sitePage === 'artwork') {
    $_GET['page'] = 'public-artwork';
    if ($artworkSlug !== '') $_GET['slug'] = $artworkSlug;
    else $_GET['id'] = (string) $artworkId;
} else {
    $_GET['page'] = 'microsite-public';
    $_GET['site_page'] = $sitePage;
}
microsite_route_public();
