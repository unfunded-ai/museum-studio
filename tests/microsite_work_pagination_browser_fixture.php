<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

final class WorkPaginationBrowserStatement
{
    public function execute(array $parameters = []): bool { return true; }
    public function fetchAll(): array { return $GLOBALS['work_pagination_browser_works']; }
    public function fetch(): array|false { return false; }
    public function fetchColumn(): mixed { return false; }
}

final class WorkPaginationBrowserDatabase
{
    public function prepare(string $query): WorkPaginationBrowserStatement { return new WorkPaginationBrowserStatement(); }
}

function db(): WorkPaginationBrowserDatabase { return new WorkPaginationBrowserDatabase(); }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function url(string $page, array $args = []): string { return '/tests/microsite_work_pagination_browser_fixture.php?' . http_build_query(['route' => $page] + $args); }
function asset_url(string $path): string { return '/public/' . ltrim($path, '/'); }
function config(string $key, mixed $default = null): mixed { return $default; }
function current_user(): ?array { return null; }
function active_studio_id(): int { return 0; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $default; }
function decimal_display(mixed $value): string { return $value === null ? '' : (string) $value; }
function format_money(int $minor, string $currency): string { return $currency . ' ' . number_format($minor / 100, 2); }
function microsite_public_context(): array { return ['site' => ['slug' => 'alex-rowan'], 'studio' => ['id' => 1]]; }
function microsite_public_artist_name(): string { return 'Alex Rowan'; }
function microsite_public_link_context(): array
{
    return ['site' => 'alex-rowan', 'site_page' => 'work']
        + (isset($_GET['site_preview']) ? ['site_preview' => (string) $_GET['site_preview']] : [])
        + (isset($_GET['preview']) ? ['preview' => 1] : []);
}

require dirname(__DIR__) . '/public/app/public_gallery.php';

$works = [];
for ($id = 1; $id <= 49; $id++) {
    $works[] = [
        'id' => $id,
        'studio_id' => 1,
        'slug' => 'work-' . $id,
        'title' => 'Work ' . $id,
        'category' => $id <= 30 ? 'Painting' : 'Sculpture',
        'height' => 30,
        'width' => 24,
        'depth' => null,
        'dimension_unit' => 'in',
        'medium_materials' => 'Oil on canvas',
        'price_minor' => 100000 + $id,
        'currency_code' => 'USD',
        'record_status' => 'published',
        'availability_status' => 'available',
        'catalogue_status' => 'active',
        'public_site_visible' => 1,
        'primary_image' => '',
        'updated_at' => '2026-09-13 00:00:00',
    ];
}
$GLOBALS['work_pagination_browser_works'] = $works;
$GLOBALS['public_studio_slug'] = 'alex-rowan';
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Available works, Alex Rowan</title>
  <link rel="icon" href="data:,">
  <link rel="stylesheet" href="/public/assets/app.css">
  <link rel="stylesheet" href="/public/assets/microsite-public.css">
  <style>:root{--gallery-columns:3;--gallery-row-gap:46px;--gallery-column-gap:24px;--gallery-background:#fff;--gallery-text:#171716;--gallery-link:#4d594a;--gallery-heading:Inter;--gallery-body:Inter;--artist-line:#ddd8d1;--artist-muted:#6b665e;--artist-section-gap:64px}</style>
</head>
<body class="artist">
  <div class="artist-inner">
    <div class="artist-page-heading"><h1 class="artist-page-title">Available works</h1></div>
    <?php render_public_gallery_body(['id' => 1, 'slug' => 'alex-rowan', 'name' => 'Alex Rowan'], microsite_public_link_context()); ?>
  </div>
</body>
</html>
