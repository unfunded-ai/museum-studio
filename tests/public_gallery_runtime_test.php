<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

final class PublicGalleryFixtureStatement extends PDOStatement
{
    private array $params = [];

    public function __construct(private readonly string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (str_contains($this->sql, 'FROM studios s')) {
            return ['id' => 1, 'slug' => 'fixture-studio', 'name' => 'Fixture Studio', 'display_name' => 'Fixture Artist'];
        }
        if (str_contains($this->sql, 'FROM artworks WHERE id=')) {
            if ((int) ($this->params['id'] ?? 0) !== 7) return false;
            return [
                'id' => 7,
                'studio_id' => 1,
                'slug' => 'fixture-work',
                'title' => 'Fixture Work',
                'category' => 'Painting',
                'year_created' => 2026,
                'medium_materials' => 'Oil',
                'support_materials' => 'Canvas',
                'height' => 24,
                'width' => 18,
                'depth' => null,
                'dimension_unit' => 'in',
                'edition_text' => '',
                'availability_status' => $GLOBALS['fixture_artwork_status'] ?? 'available',
                'price_minor' => 120000,
                'currency_code' => 'USD',
                'record_status' => 'published',
                'public_site_visible' => 1,
                'public_description' => '',
                'catalog_caption' => '',
                'seo_title' => '',
                'seo_description' => '',
                'shipping_price_mode' => 'not_set',
                'shipping_charge_minor' => null,
                'shipping_terms_note' => '',
            ];
        }
        return false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (str_contains($this->sql, 'FROM artwork_images')) {
            return [['storage_path' => '/fixture-work.jpg']];
        }
        if (str_contains($this->sql, 'FROM artworks a LEFT JOIN artwork_images')) {
            return [[
                'id' => 7,
                'studio_id' => 1,
                'slug' => 'fixture-work',
                'title' => 'Fixture Work',
                'category' => 'Painting',
                'year_created' => 2026,
                'medium_materials' => 'Oil',
                'support_materials' => 'Canvas',
                'height' => 24,
                'width' => 18,
                'depth' => null,
                'dimension_unit' => 'in',
                'edition_text' => '',
                'availability_status' => $GLOBALS['fixture_artwork_status'] ?? 'available',
                'price_minor' => 120000,
                'currency_code' => 'USD',
                'record_status' => 'published',
                'public_site_visible' => 1,
                'primary_image' => '/fixture-work.jpg',
                'updated_at' => '2026-09-01 12:00:00',
            ]];
        }
        return [];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return false;
    }
}

final class PublicGalleryFixtureDatabase extends PDO
{
    public function __construct() {}

    public function prepare(string $sql, array $options = []): PDOStatement|false
    {
        return new PublicGalleryFixtureStatement($sql);
    }
}

function db(): PublicGalleryFixtureDatabase
{
    static $database;
    return $database ??= new PublicGalleryFixtureDatabase();
}

function current_user(): ?array { return null; }
function config(string $key, mixed $default = null): mixed { return $key === 'app.public_origin' ? 'https://art.example.org' : $default; }
function studio_setting(int $studioId, string $key, mixed $default = null): mixed { return $default; }
function active_studio_id(): int { return 0; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function asset_url(string $path): string { return '/' . ltrim($path, '/'); }
function absolute_url(string $path): string { return $path; }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['page' => $page] + $params); }
function decimal_display(mixed $value): string { return $value === null ? '' : (string) $value; }
function format_money(int $minor, string $currency): string { return $currency . ' ' . number_format($minor / 100, 2); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
function render_flashes(): void {}

require dirname(__DIR__) . '/public/app/payment_providers/provider.php';
require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/payment_checkout.php';

final class PdoPaymentDepartmentStore implements PaymentDepartmentStore
{
    public function __construct(mixed $database) {}
    public function loadPreference(int $studioId): ?array { return null; }
    public function loadConnections(int $studioId, string $environment): array { return []; }
    public function savePreference(array $preference, int $expectedVersion): void {}
    public function appendEvent(array $event): void {}
}

require_once dirname(__DIR__) . '/public/app/microsite_data.php';
require dirname(__DIR__) . '/public/app/public_gallery.php';

function render_fixture_route(string $route, array $query): string
{
    $_GET = ['page' => $route, 'studio' => 'fixture-studio'] + $query;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/?' . http_build_query($_GET);
    http_response_code(200);
    ob_start();
    if ($route === 'public-gallery') {
        render_public_gallery();
    } else {
        render_public_artwork();
    }
    return (string) ob_get_clean();
}

function check_public_root(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$standaloneGallery = render_fixture_route('public-gallery', []);
check_public_root(str_contains($standaloneGallery, '<main class="gallery-shell">'), 'The public gallery lost its main area.');
check_public_root((bool) preg_match('/fixture-work\.jpg\?v=[a-f0-9]{16}/', $standaloneGallery), 'Gallery image has no content revision for cache replacement.');

$standaloneArtwork = render_fixture_route('public-artwork', ['id' => 7]);
check_public_root(str_contains($standaloneArtwork, 'data-artwork-lightbox-open'), 'Existing standalone artwork pages cannot open the shared image viewer.');
check_public_root(str_contains($standaloneArtwork, 'aria-label="Close expanded artwork image"'), 'Artwork image viewer has no accessible close control.');

$GLOBALS['fixture_artwork_status'] = 'sold';
$soldGallery = render_fixture_route('public-gallery', []);
check_public_root(
    substr_count($soldGallery, 'class="artwork-sold-dot" aria-hidden="true"') === 1,
    'A sold catalogue card must show one decorative red sold dot.'
);
$soldArtwork = render_fixture_route('public-artwork', ['id' => 7]);
check_public_root(
    (bool) preg_match('/<div class="store-unavailable">Sold<span class="artwork-sold-dot" aria-hidden="true"><\/span><\/div>/', $soldArtwork),
    'A sold artwork page must put the decorative red dot immediately after Sold in the status box.'
);
check_public_root(
    substr_count($soldArtwork, 'class="artwork-sold-dot"') === 1,
    'A sold artwork page must not repeat the red dot beside the uppercase section label.'
);

$GLOBALS['fixture_artwork_status'] = 'reserved';
$reservedGallery = render_fixture_route('public-gallery', []);
$reservedArtwork = render_fixture_route('public-artwork', ['id' => 7]);
check_public_root(
    str_contains($reservedGallery, '>Reserved<') && !str_contains($reservedGallery, 'artwork-sold-dot'),
    'A reserved catalogue card must keep its label without receiving a sold dot.'
);
check_public_root(
    str_contains($reservedArtwork, '>Reserved<') && !str_contains($reservedArtwork, 'artwork-sold-dot'),
    'A reserved artwork page must keep its status without receiving a sold dot.'
);
$GLOBALS['fixture_artwork_status'] = 'available';

$missingArtwork = render_fixture_route('public-artwork', ['id' => 999]);
check_public_root(http_response_code() === 404, 'Missing artwork did not keep its 404 status.');

fwrite(STDOUT, "PASS: real public gallery and artwork routes render across success, sold, reserved and missing-artwork states.\n");
