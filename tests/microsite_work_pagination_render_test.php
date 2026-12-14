<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

final class WorkPaginationStatement
{
    public function execute(array $parameters = []): bool { return true; }
    public function fetchAll(): array { return $GLOBALS['work_pagination_works']; }
    public function fetch(): array|false { return false; }
    public function fetchColumn(): mixed { return false; }
}

final class WorkPaginationDatabase
{
    public function prepare(string $query): WorkPaginationStatement { return new WorkPaginationStatement(); }
}

function db(): WorkPaginationDatabase { return new WorkPaginationDatabase(); }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function url(string $page, array $args = []): string { return './?' . http_build_query(['page' => $page] + $args); }
function asset_url(string $path): string { return './' . $path; }
function config(string $key, mixed $default = null): mixed { return $default; }
function current_user(): ?array { return null; }
function active_studio_id(): int { return 0; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $default; }
function decimal_display(mixed $value): string { return $value === null ? '' : (string) $value; }
function format_money(int $minor, string $currency): string { return $currency . ' ' . number_format($minor / 100, 2); }
function microsite_public_context(): array { return ['site' => ['slug' => 'alex-rowan'], 'studio' => ['id' => 1]]; }
function microsite_public_artist_name(): string { return 'Alex Rowan'; }
function microsite_public_link_context(): array { return ['site' => 'alex-rowan', 'site_page' => 'work']; }

require dirname(__DIR__) . '/public/app/public_gallery.php';

function check_render(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function pagination_works(int $count): array
{
    $works = [];
    for ($id = 1; $id <= $count; $id++) {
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
            'primary_image' => '/work-' . $id . '.jpg',
            'updated_at' => '2026-09-13 00:00:00',
        ];
    }
    return $works;
}

function render_work_page(array $query): string
{
    $_GET = $query;
    ob_start();
    render_public_gallery_body(['id' => 1, 'slug' => 'alex-rowan', 'name' => 'Alex Rowan'], microsite_public_link_context());
    return (string) ob_get_clean();
}

$GLOBALS['public_studio_slug'] = 'alex-rowan';
$GLOBALS['work_pagination_works'] = pagination_works(49);
$second = render_work_page(['work_page' => '2']);
check_render(substr_count($second, 'class="gallery-work"') === 24, 'The rendered second page must contain 24 artwork cards.');
check_render(str_contains($second, '>Work 25<') && str_contains($second, '>Work 48<'), 'The rendered second page must preserve catalogue order.');
check_render(!str_contains($second, '>Work 24<') && !str_contains($second, '>Work 49<'), 'The rendered second page must exclude adjacent pages.');
check_render(str_contains($second, '>Page 2 of 3<'), 'The rendered Work page must include its page position.');
check_render(str_contains($second, 'site=alex-rowan&amp;site_page=work&amp;work_page=3'), 'The rendered Next link must retain microsite context.');

$paintings = render_work_page(['kind' => 'painting', 'work_page' => '2']);
check_render(substr_count($paintings, 'class="gallery-work"') === 6, 'Filtered page two must contain only its six remaining paintings.');
check_render(str_contains($paintings, '>Work 25<') && str_contains($paintings, '>Work 30<') && !str_contains($paintings, '>Work 31<'), 'Filtered pagination must not leak another category.');
check_render(str_contains($paintings, 'kind=painting') && str_contains($paintings, 'aria-disabled="true">Next</span>'), 'Filtered navigation must retain its category and final-page state.');

$GLOBALS['work_pagination_works'] = pagination_works(24);
$single = render_work_page([]);
check_render(substr_count($single, 'class="gallery-work"') === 24, 'A complete single page must retain all 24 works.');
check_render(!str_contains($single, 'class="gallery-pagination"'), 'A single page must not render pagination controls.');

echo "Microsite Work pagination renderer passed.\n";
