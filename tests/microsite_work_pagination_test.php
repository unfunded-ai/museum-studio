<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function url(string $page, array $args = []): string
{
    return './?' . http_build_query(['page' => $page] + $args);
}

function asset_url(string $path): string
{
    return $path;
}

function check_pagination(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require dirname(__DIR__) . '/public/app/gallery_filters.php';

$works = [];
for ($id = 1; $id <= 49; $id++) {
    $works[] = ['id' => $id, 'category' => $id <= 30 ? 'Painting' : 'Sculpture'];
}

$first = gallery_work_page_state($works, 'all', 1);
check_pagination(array_column($first['items'], 'id') === [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24], 'The first Work page must contain exactly the first 24 works.');
check_pagination($first['page'] === 1 && $first['pages'] === 3 && $first['total'] === 49, 'The first Work page must report the complete three-page result.');

$second = gallery_work_page_state($works, 'all', 2);
check_pagination(array_column($second['items'], 'id') === [25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48], 'The second Work page must continue the saved order with 24 works.');

$last = gallery_work_page_state($works, 'all', 99);
check_pagination($last['page'] === 3 && array_column($last['items'], 'id') === [49], 'An excessive page number must settle on the final non-empty page.');
check_pagination(gallery_work_page_state($works, 'all', 'not-a-page')['page'] === 1, 'An invalid page number must safely use page one.');

$paintings = gallery_work_page_state($works, 'painting', 2);
check_pagination($paintings['total'] === 30 && $paintings['pages'] === 2, 'Pagination must count only the selected filter.');
check_pagination(array_column($paintings['items'], 'id') === [25, 26, 27, 28, 29, 30], 'Filtered pagination must retain the catalogue order.');

ob_start();
render_gallery_pagination($second, 'microsite-public', ['site' => 'alex-rowan', 'site_page' => 'work']);
$middleHtml = (string) ob_get_clean();
check_pagination(str_contains($middleHtml, 'aria-label="Artwork pages"'), 'Multiple pages must render accessible navigation.');
check_pagination(str_contains($middleHtml, '>Page 2 of 3<'), 'Pagination must state the current and total pages.');
check_pagination(str_contains($middleHtml, 'site=alex-rowan&amp;site_page=work">Previous</a>'), 'Previous from page two must use the clean page-one address.');
check_pagination(str_contains($middleHtml, 'site_page=work&amp;work_page=3">Next</a>'), 'Next must use a crawlable page address.');

ob_start();
render_gallery_pagination($paintings, 'microsite-public', ['site' => 'alex-rowan', 'site_page' => 'work', 'kind' => 'painting']);
$filteredHtml = (string) ob_get_clean();
check_pagination(str_contains($filteredHtml, 'kind=painting">Previous</a>'), 'Filtered pagination must retain the selected category.');
check_pagination(str_contains($filteredHtml, 'aria-disabled="true">Next</span>'), 'The last page must keep a visibly disabled Next control.');

ob_start();
render_gallery_pagination(gallery_work_page_state(array_slice($works, 0, 24), 'all', 1), 'microsite-public');
$singleHtml = (string) ob_get_clean();
check_pagination($singleHtml === '', 'A single Work page must not show useless pagination controls.');

echo "Microsite Work pagination behavior passed.\n";
