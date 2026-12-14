<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function gallery_filter_category(array $work): string
{
    return strtolower(trim((string) ($work['category'] ?? '')));
}

/** Use only categories in the already visibility-checked catalogue. */
function gallery_filter_state(array $works, mixed $requested = null): array
{
    $labels = ['painting' => 'Paintings', 'sculpture' => 'Sculptures', 'photography' => 'Photography', 'drawing' => 'Drawings', 'collage' => 'Collages', 'mixed media' => 'Mixed media'];
    $present = [];
    foreach ($works as $work) {
        $key = gallery_filter_category($work);
        if ($key !== '') $present[$key] = $labels[$key] ?? trim((string) $work['category']);
    }
    $options = ['all' => 'Show all'] + array_intersect_key($labels, $present) + $present;
    $selected = is_string($requested) ? strtolower(trim($requested)) : 'all';
    return ['options' => $options, 'selected' => array_key_exists($selected, $options) ? $selected : 'all'];
}

/** Keep hosted Work pages quick and evenly divisible across two, three or four columns. */
function gallery_work_page_state(array $works, string $selected, mixed $requestedPage, int $pageSize = 24): array
{
    if ($pageSize < 1) {
        throw new InvalidArgumentException('Work page size must be positive.');
    }
    $filtered = $selected === 'all'
        ? array_values($works)
        : array_values(array_filter($works, static fn(array $work): bool => gallery_filter_category($work) === $selected));
    $total = count($filtered);
    $pages = max(1, (int) ceil($total / $pageSize));
    $requested = is_int($requestedPage) || (is_string($requestedPage) && ctype_digit($requestedPage))
        ? (int) $requestedPage
        : 1;
    $page = min($pages, max(1, $requested));
    return [
        'items' => array_slice($filtered, ($page - 1) * $pageSize, $pageSize),
        'page' => $page,
        'pages' => $pages,
        'total' => $total,
        'page_size' => $pageSize,
    ];
}

function gallery_work_page_url(string $route, array $context, int $page): string
{
    unset($context['work_page']);
    if ($page > 1) $context['work_page'] = $page;
    return url($route, $context);
}

function render_gallery_pagination(array $state, string $route, array $context = []): void
{
    $page = (int) ($state['page'] ?? 1);
    $pages = (int) ($state['pages'] ?? 1);
    if ($pages <= 1) return;
    ?><nav class="gallery-pagination" aria-label="Artwork pages">
      <?php if($page>1):?><a class="gallery-page-link gallery-page-previous" href="<?=h(gallery_work_page_url($route,$context,$page-1))?>">Previous</a><?php else:?><span class="gallery-page-link gallery-page-previous is-disabled" aria-disabled="true">Previous</span><?php endif?>
      <span class="gallery-page-status">Page <?=$page?> of <?=$pages?></span>
      <?php if($page<$pages):?><a class="gallery-page-link gallery-page-next" href="<?=h(gallery_work_page_url($route,$context,$page+1))?>">Next</a><?php else:?><span class="gallery-page-link gallery-page-next is-disabled" aria-disabled="true">Next</span><?php endif?>
    </nav><?php
}

function render_gallery_filters(array $state, string $page, array $context = [], bool $serverPaged = false): void
{
    ?><nav class="gallery-filters" aria-label="Filter works by type" data-gallery-filters<?=$serverPaged?' data-gallery-server-pages':''?>>
    <?php foreach ($state['options'] as $key => $label): ?>
      <a class="gallery-filter-chip" data-gallery-filter="<?=h($key)?>" aria-controls="gallery-artworks"<?= $key === $state['selected'] ? ' aria-current="true"' : '' ?> href="<?=h(url($page, $context + ($key === 'all' ? [] : ['kind' => $key])))?>"><?=h($label)?></a>
    <?php endforeach ?>
    </nav><span class="gallery-filter-announcement" role="status" aria-live="polite" data-gallery-filter-status></span>
    <script src="<?=h(asset_url('assets/gallery-filters.js'))?>" defer></script><?php
}
