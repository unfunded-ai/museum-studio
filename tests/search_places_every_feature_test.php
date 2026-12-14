<?php
declare(strict_types=1);

// Issue #764: every feature is findable in Search's "Go to", each word opens
// its exact place, "settings" finds Settings first, and Help guides on the current
// Help site are accepted.
define('STUDIO_OPS', true);

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['db']->exec("CREATE TABLE studios(id INTEGER PRIMARY KEY, account_kind TEXT)");
$GLOBALS['db']->exec("INSERT INTO studios VALUES(1,'artist')");
function db(): PDO { return $GLOBALS['db']; }
function studio_setting(int $studioId, string $key, mixed $default = null): mixed { return $default; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function flash(string $type, string $message): void {}
function redirect(string $location): never { throw new RuntimeException('redirect ' . $location); }
function url(string $page = 'dashboard', array $params = []): string { return './?' . http_build_query(['page' => $page] + $params); }
function get_artwork(int $studioId, int $artworkId): ?array { return null; }
function current_user(): ?array { return null; }

require dirname(__DIR__) . '/public/app/studio_hosts.php';
require dirname(__DIR__) . '/public/app/search.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: {$message}\n";
};
$user = ['studio_id' => 1, 'account_kind' => 'artist'];
$top = static function (string $query) use ($user): ?array {
    return studio_search_places($user, studio_search_parse_query($query), [])[0] ?? null;
};
$query = static function (string $url): array { parse_str((string) parse_url($url, PHP_URL_QUERY), $q); return $q; };

// 1. Each word opens its place.
$cases = [
    'Import' => [['import', 'spreadsheet', 'csv', 'Artlogic', 'Artwork Archive'], ['page' => 'migrations']],
    'Export' => [['export', 'download', 'records', 'backup'], ['page' => 'settings', 'section' => 'account']],
    'Status and availability' => [['status', 'availability', 'for sale', 'on hold'], ['page' => 'artworks']],
    'Public prices' => [['public price'], ['page' => 'artworks']],
    'Web address' => [['web address', 'url'], ['page' => 'microsite', 'screen' => 'address']],
    'Search & sharing' => [['search and sharing', 'google', 'sharing'], ['page' => 'microsite', 'screen' => 'sharing']],
    'Exhibitions page' => [['exhibitions'], ['page' => 'microsite', 'screen' => 'exhibitions']],
    'Contact page' => [['contact page'], ['page' => 'microsite', 'screen' => 'contact']],
    'Local dates and numbers' => [['date format', 'dates', 'number format'], ['page' => 'settings', 'section' => 'selling']],
    'Secondary currency' => [['secondary currency', 'second currency'], ['page' => 'settings', 'section' => 'selling']],
    'Paper size' => [['paper', 'A4', 'US Letter'], ['page' => 'settings', 'section' => 'selling']],
    'Shipping prices' => [['shipping prices', 'shipping price list', 'rates', 'shipping rates'], ['page' => 'settings', 'section' => 'selling']],
    'Tax at checkout' => [['checkout tax', 'sales tax'], ['page' => 'settings', 'section' => 'selling']],
    'Shipping label and Shipping summary' => [['address label', 'shipping summary'], ['page' => 'artworks']],
    'Commissions' => [['commissions', 'journal', 'commission journal'], ['page' => 'sales', 'view' => 'commissions']],
    'Rental agreement' => [['agreement', 'contract'], ['page' => 'sales', 'view' => 'rentals']],
    'Sign out' => [['sign out', 'log out'], ['page' => 'logout']],
];
foreach ($cases as $title => [$words, $opens]) {
    foreach ($words as $word) {
        $found = $top($word);
        $check(($found['title'] ?? '') === $title, "\"{$word}\" finds {$title} first (found " . ($found['title'] ?? 'nothing') . ')');
        $check(array_intersect_assoc($opens, $query((string) $found['url'])) === $opens, "\"{$word}\" opens " . http_build_query($opens));
    }
}

// From an artwork, Price-tab and Paperwork-tab features open that artwork's tab.
foreach (['status' => 'price', 'public price' => 'price', 'shipping summary' => 'paperwork'] as $word => $tab) {
    $found = studio_search_places($user, studio_search_parse_query($word), ['type' => 'artwork', 'id' => 42])[0] ?? [];
    $check(['page' => 'artwork', 'id' => '42', 'tab' => $tab] === array_intersect_key($query((string) ($found['url'] ?? '')), ['page' => 1, 'id' => 1, 'tab' => 1]), "From an artwork, \"{$word}\" opens its {$tab} tab");
}

// Statistics stays reachable; "date format" no longer lands on Studio.
$check(($top('statistics')['title'] ?? '') === 'Statistics', '"statistics" still finds Statistics');
$check(($top('date format')['title'] ?? '') !== 'Settings: Studio', '"date format" no longer opens Settings › Studio');
$check(($top('shipping prices')['title'] ?? '') !== 'Price', '"shipping prices" no longer opens an artwork\'s Price tab');
$check(($top('sign out')['action'] ?? null) === 'sign-out', 'Sign out is marked so the page posts its own Sign out form');
$js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/search.js');
$check(str_contains($js, "item.action === 'sign-out'") && str_contains($js, 'form[action*="page=logout"]'), 'Search signs out through the page\'s Sign out form');

// "at" and "from" are ignored like "the" and "to".
$check(($top('import from artlogic')['title'] ?? '') === 'Import', '"import from artlogic" finds Import');
$check(($top('tax at checkout')['title'] ?? '') === 'Tax at checkout', '"tax at checkout" finds Tax at checkout');

// 2. "settings" is read as Settings, never as "getting".
$settings = $top('settings');
$check(str_starts_with((string) ($settings['title'] ?? ''), 'Settings'), '"settings" finds Settings first (found ' . ($settings['title'] ?? 'nothing') . ')');
$check(($top('comission')['title'] ?? '') === 'Add a commission', 'A misspelled "comission" still finds Add a commission');

// 3. Help guides from the current Help site are accepted.
$check(studio_help_guide_url_ok('https://support.museum.studio/documentation/rent-out-a-work/'), 'A guide from support.museum.studio is accepted');
$check(!studio_help_guide_url_ok('https://support.example.com/documentation/rent-out-a-work/'), 'A Help address on another host is not accepted');
$check(!studio_help_guide_url_ok('https://evil.example/documentation/x/'), 'Another site is refused');
$check(!studio_help_guide_url_ok('https://support.museum.studio.evil.example/documentation/x/'), 'A look-alike address is refused');

echo "Search finds every feature: passed.\n";
