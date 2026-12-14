<?php

declare(strict_types=1);

// Owner decision 15 October 2026: the Certificate of Authenticity in Studio uses the
// same design as the free maker at museum.studio/certificate. Artist name at the top
// left with studio and website smaller beneath, portrait or landscape chosen on the
// page, paper from the studio's country, a blank line to sign by hand, and the place
// and date the artist types printed on its own line. No automatic certificate date
// and no Museum.Studio mark on a paying artist's certificate.

define('STUDIO_OPS', true);
$root = dirname(__DIR__);
require $root.'/public/app/ui_text.php';

$GLOBALS['coa_paper'] = 'Letter';
$GLOBALS['coa_settings'] = ['public_artist_name' => 'Alex Rowan', 'profile_website' => 'https://alexrowan.museum.studio/', 'studio_city' => 'Los Angeles'];
function studio_setting(int $studioId, string $key, mixed $default = null): mixed
{
    return array_key_exists($key, $GLOBALS['coa_settings']) ? $GLOBALS['coa_settings'][$key] : $default;
}
// The artist's Museum.Studio website, for the address fallback.
$GLOBALS['coa_site'] = null;
$GLOBALS['coa_host'] = 'alexrowan.museum.studio';
function db(): ?PDO { return null; }
function microsite_get(?PDO $pdo, int $studioId): ?array { return $GLOBALS['coa_site']; }
function microsite_install_host(): string { return $GLOBALS['coa_host']; }
function studio_artist_host_parts(string $host): ?array { return preg_match('/^([a-z0-9-]+)\.(museum\.studio|museum\.one)$/', $host, $m) ? [$m[1], $m[2]] : null; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function studio_format_date(string $format, string|int $value, ?int $studioId = null): string { return 'October 15, 2026'; }
function decimal_display(mixed $value): string { return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'); }
function studio_paper(int $studioId, string $countryCode = ''): string { return $GLOBALS['coa_paper']; }
function asset_url(string $path): string { return '/'.$path; }
function url(string $route, array $args = []): string { return '/?r='.$route; }
function public_versioned_image_url(string $path, mixed $updatedAt = '', array $context = []): string { return '/image.jpg'; }

require $root.'/public/app/certificate.php';

$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: {$message}\n"); }
};

$user = ['studio_id' => 1, 'display_name' => 'Alex Rowan', 'studio_name' => 'Alex Rowan Studio', 'country_code' => 'US'];
$art = ['id' => 5, 'title' => 'Red Line at Midnight', 'inventory_id' => 'AR-2026-010', 'year_created' => 2026, 'medium_materials' => 'Oil on canvas', 'support_materials' => 'Canvas', 'edition_text' => 'Unique, 1 of 1', 'height' => 68, 'width' => 48, 'depth' => null, 'dimension_unit' => 'in', 'images' => [['image_role' => 'primary', 'storage_path' => 'x']], 'updated_at' => ''];

$render = static function () use ($user, $art): string { ob_start(); render_artwork_certificate($user, $art); return (string) ob_get_clean(); };
$html = $render();

$check(str_contains($html, '<p class="coa-artist">Alex Rowan</p>'), 'the artist name opens the top left');
$check(str_contains($html, '<div class="coa-sub"><p>Alex Rowan Studio</p><p>alexrowan.museum.studio</p></div>'), 'studio and website sit beneath the name, smaller');
$check(str_contains($html, 'value="portrait" checked') && str_contains($html, 'value="landscape"'), 'the artist chooses portrait or landscape');
$check(preg_match('/<input type="text" value="" [^>]*placeholder="October 15, 2026" data-coa-date>/', $html) === 1, 'the date starts empty for the artist to type, with an example');
$check(str_contains($html, 'data-coa-city') && str_contains($html, 'value="Los Angeles"'), 'the city comes from the studio and can be changed');
$check(str_contains($html, '<p class="coa-line"></p>'), 'the signature line stays blank for the pen');
$check(str_contains($html, 'data-coa-place>Los Angeles</p>') && str_contains($html, 'Place and date'), 'place and date print on their own line');
$check(!str_contains($html, 'Certificate date'), 'no automatic certificate date');
$check(!str_contains($html, 'Created with Museum.Studio') && !str_contains($html, 'provenance ledger'), 'no Museum.Studio mark on a paying artist\'s certificate');
$check(str_contains($html, '<th scope="row">Edition</th><td>Unique, 1 of 1</td>'), 'edition details print when the record has them');
$check(str_contains($html, 'This document certifies that the work described above is an original artwork by Alex Rowan.'), 'the statement matches the free maker');
$check(!str_contains($html, ' coa-a4') && str_contains($html, 'data-paper="Letter"'), 'a Letter country prints on US Letter');

// Which web address prints under the name.
$GLOBALS['coa_settings']['profile_website'] = 'https://www.rowanpaints.com/';
$check(certificate_website(1) === 'www.rowanpaints.com', 'the artist\'s own site from Settings, You prints as typed, without https');
$GLOBALS['coa_settings']['profile_website'] = '';
$check(certificate_website(1) === '', 'no website typed and no Museum.Studio website: nothing prints');
$GLOBALS['coa_site'] = ['studio_id' => 1, 'is_online' => true, 'published' => ['pages' => []]];
$GLOBALS['coa_host'] = 'artist.example.com';
$check(certificate_website(1) === 'artist.example.com', 'an online website prints the address it is served from');
$GLOBALS['coa_site']['is_online'] = false;
$check(certificate_website(1) === '', 'a website that is offline does not print');
$GLOBALS['coa_settings']['profile_website'] = 'https://alexrowan.museum.studio/';

$GLOBALS['coa_paper'] = 'A4';
$a4 = $render();
$check(str_contains($a4, '@page{size:A4;margin:0}') && str_contains($a4, 'coa-document coa-a4') && str_contains($a4, 'data-paper="A4"'), 'an A4 country prints on A4');

$css = (string) file_get_contents($root.'/public/assets/certificate.css');
$js = (string) file_get_contents($root.'/public/assets/certificate.js');
$check(str_contains($css, '.coa-page.coa-land{width:792pt;height:612pt') && str_contains($css, '.coa-a4 .coa-page.coa-land{width:842pt;height:595pt}'), 'landscape sheets are Letter and A4 turned sideways');
$check(str_contains($css, '.coa-land .coa-media{order:1'), 'in landscape the photograph sits on the left');
$check(str_contains($js, "' landscape;margin:0}'") && str_contains($js, 'data-coa-print') && str_contains($js, 'needDate'), 'landscape prints sideways and printing waits for the date');

if ($failures > 0) {
    exit(1);
}
fwrite(STDOUT, "PASS: the Studio certificate uses the free maker's design, with portrait or landscape and a typed place and date.\n");
