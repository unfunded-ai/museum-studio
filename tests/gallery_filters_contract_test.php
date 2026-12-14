<?php

declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/gallery_filters.php';
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function url(string $page, array $args = []): string { return './?' . http_build_query(['page' => $page] + $args); }
function asset_url(string $path): string { return $path; }
function check_filter(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$works = [['category'=>'Sculpture'],['category'=>'Painting'],['category'=>'Sculpture'],['category'=>'Drawing']];
$state = gallery_filter_state($works);
check_filter($state['selected'] === 'all', 'Show all must be the default.');
check_filter(array_keys($state['options']) === ['all','painting','sculpture','drawing'], 'Use distinct published categories with consistent labels/order.');
check_filter(gallery_filter_state($works, ' SCULPTURE ')['selected'] === 'sculpture', 'Normalize the selection.');
foreach (['absent', '<script>', ['painting'], 123] as $bad) {
    check_filter(gallery_filter_state($works, $bad)['selected'] === 'all', 'Invalid filters must fall back to all.');
}
check_filter(gallery_filter_state([], 'painting')['options'] === ['all'=>'Show all'], 'Do not invent empty categories.');
check_filter(gallery_filter_category(['category'=>' Painting ']) === 'painting', 'Normalize card categories.');
check_filter(gallery_filter_category([]) === '', 'Uncategorized works remain visible under Show all.');
$state = gallery_filter_state($works, 'painting');
ob_start(); render_gallery_filters($state, 'public-gallery', ['studio'=>'an-artist','site_page'=>'work']); $html = ob_get_clean();
check_filter(substr_count($html, 'aria-current="true"') === 1, 'Exactly one chip is selected.');
check_filter(str_contains($html, 'data-gallery-filter="painting" aria-controls="gallery-artworks" aria-current="true"'), 'Selection must be accessible.');
check_filter(str_contains($html, 'page=public-gallery&amp;studio=an-artist&amp;site_page=work&amp;kind=sculpture'), 'No-JavaScript links retain tenant and page context.');
check_filter(str_contains($html, 'role="status"'), 'Filter results must be announced.');
ob_start(); render_gallery_filters(gallery_filter_state([['category'=>'<b>custom</b>']]), 'gallery'); $escaped = ob_get_clean();
check_filter(!str_contains($escaped, '<b>custom</b>'), 'Custom categories must be escaped.');
$root = dirname(__DIR__);
$public = file_get_contents($root.'/public/app/public_gallery.php');
$preview = file_get_contents($root.'/public/app/modules.php');
$css = file_get_contents($root.'/public/assets/app.css');
foreach ([$public, $preview] as $source) {
    check_filter(str_contains($source, 'gallery_filter_state($works,$_GET[\'kind\']??null)'), 'Both surfaces must use the shared selection logic.');
    check_filter(str_contains($source, 'id="gallery-artworks"'), 'Both grids must be filterable.');
    check_filter(str_contains($source, "?' hidden':''"), 'Direct filter links must also work without JavaScript.');
}
check_filter(str_contains($css, '[data-gallery-category][hidden] { display:none!important; }'), 'Hidden cards must not retain grid slots.');
check_filter(str_contains($css, '.gallery-filter-chip:focus-visible'), 'Keyboard focus must remain visible.');
check_filter(str_contains($css, 'background:#e6e6e6; border-color:#b5b5b5; color:#262626;'), 'Active chips must use neutral gray, never a warm/tan tint.');
check_filter(str_contains($css, 'min-height:44px'), 'Phone chips must have comfortable tap targets.');
echo "Gallery filter contract passed.\n";
