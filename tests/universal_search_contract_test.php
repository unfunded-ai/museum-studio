<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$service = file_get_contents($root . '/public/app/search.php');
$endpoint = file_get_contents($root . '/public/studio/search.php');
$loader = file_get_contents($root . '/public/assets/app.js');
$client = file_get_contents($root . '/public/assets/search.js');
$css = file_get_contents($root . '/public/assets/search.css');

foreach (['service' => $service, 'endpoint' => $endpoint, 'loader' => $loader, 'client' => $client, 'css' => $css] as $name => $content) {
    if ($content === false) {
        throw new RuntimeException("Universal Search {$name} source could not be read.");
    }
}

define('STUDIO_OPS', true);
require $root . '/public/app/search.php';

$now = new DateTimeImmutable('2026-08-19', new DateTimeZone('UTC'));
$domains = ['works', 'people', 'sales', 'documents', 'lookbooks', 'private-prices'];
$activeDomains = static function (array $parsed) use ($domains): array {
    return array_values(array_filter($domains, static fn (string $domain): bool => studio_search_should_search_domain($domain, $parsed)));
};

$id = studio_search_parse_query('SO-000005', $now);
if ($id['identifier'] !== 'SO-000005') throw new RuntimeException('Exact artwork references are not parsed.');

$under = studio_search_parse_query('works under 5000', $now);
if ($under['max_price_minor'] !== 500000 || $activeDomains($under) !== ['works']) {
    throw new RuntimeException('Price constraints are not resolved as a work search.');
}

$available = studio_search_parse_query('available paintings', $now);
if ($available['availability'] !== 'available' || $available['category'] !== 'Painting' || $activeDomains($available) !== ['works']) {
    throw new RuntimeException('Structured artwork filters are not resolved correctly.');
}

$website = studio_search_parse_query('works not on website', $now);
if ($website['site_visible'] !== false || $activeDomains($website) !== ['works']) {
    throw new RuntimeException('Website visibility is not resolved as a structured work filter.');
}

$july = studio_search_parse_query('sales last July', $now);
if ($july['date_from'] !== '2026-07-01' || $july['date_to'] !== '2026-08-01' || $activeDomains($july) !== ['sales']) {
    throw new RuntimeException('Natural-language month search is not resolved to the expected sale date range.');
}

$interest = studio_search_parse_query('people interested in Garden After Rain', $now);
if ($interest['interest_query'] !== 'garden after rain' || $activeDomains($interest) !== ['people']) {
    throw new RuntimeException('Artwork-interest relationship search is not resolved correctly.');
}

$sold = studio_search_parse_query('the work I sold to Susan', $now);
if ($sold['sold_to'] !== 'susan' || $activeDomains($sold) !== ['works', 'people', 'sales']) {
    throw new RuntimeException('Sold-to relationship search is not resolved correctly.');
}

$buyer = studio_search_parse_query('who bought my sculpture', $now);
if ($buyer['buyer_category'] !== 'Sculpture' || $activeDomains($buyer) !== ['people', 'sales']) {
    throw new RuntimeException('Buyer-by-artwork-type search is not resolved correctly.');
}

$galleryFuture = studio_search_parse_query('Anna red painting backroom', $now);
if ($galleryFuture['category'] !== 'Painting' || $galleryFuture['tokens'] !== ['anna', 'red', 'backroom']) {
    throw new RuntimeException('The shared parser does not preserve future Gallery query signals.');
}

if (!studio_search_fuzzy_contains('garden after rain', 'gardne')) {
    throw new RuntimeException('Bounded typo tolerance does not handle a simple transposition.');
}

foreach ([
    "a.studio_id = :studio_id",
    "c.studio_id = :studio_id",
    "s.studio_id = :studio_id",
    "d.studio_id = :studio_id",
    "l.studio_id = :studio_id",
    "p.studio_id = :studio_id",
] as $tenantGuard) {
    if (!str_contains($service, $tenantGuard)) {
        throw new RuntimeException('A search domain lost its tenant guard: ' . $tenantGuard);
    }
}

if (!str_contains($endpoint, '$user = current_user();') || !str_contains($endpoint, "get_artwork((int) \$user['studio_id'], \$contextId)")) {
    throw new RuntimeException('Search authentication or context ownership verification is missing.');
}
if (str_contains($client, 'global-topbar-synthetic') || !str_contains($client, 'if (!topbar) return false;')) {
    throw new RuntimeException('Artist Studio must never rebuild the removed synthetic identity header.');
}
if (str_contains($endpoint, "_GET['studio_id']") || str_contains($endpoint, "_POST['studio_id']")) {
    throw new RuntimeException('Search must never accept client-selected tenant scope.');
}
if (str_contains($service, 'private_note') || str_contains($service, 'internal_notes') || str_contains($service, 'password_hash')) {
    throw new RuntimeException('Sensitive/private fields were added to the search text universe.');
}
if (str_contains($service, 'audit_event(') || str_contains($endpoint, 'audit_event(')) {
    throw new RuntimeException('Raw search activity must not be written to Activity Log by default.');
}

foreach (['assets/search.css?v=${version}', 'assets/search.js?v=${version}'] as $asset) {
    if (!str_contains($loader, $asset)) throw new RuntimeException('Versioned Universal Search asset loading is missing: ' . $asset);
}
foreach (['global-search-button', "actions.insertBefore(searchButton, divider)", 'installTopbar()', 'if (!topbarInstalled) loadSearchShell();', 'aria-modal="true"', "event.key === 'Escape'", "event.key === 'ArrowDown'", "event.key === 'Tab'", "event.ctrlKey || event.metaKey"] as $behavior) {
    if (!str_contains($client, $behavior)) throw new RuntimeException('Universal Search client behavior is missing: ' . $behavior);
}
if (str_contains($client, 'Owner') || str_contains($client, 'avatar') || str_contains($client, 'studio_role')) {
    throw new RuntimeException('The approved top bar must not add role/avatar account chrome.');
}
foreach (['--search-burgundy:#650d1b', '--global-action-width:124px', '--global-action-height:38px', '/* Search window refresh, 2026-09-25', 'overflow-y:auto;scrollbar-gutter:auto', 'body.global-search-open{overflow:hidden}', 'min-height:100dvh', '.topbar + .workspace-main--record .record-editor'] as $rule) {
    if (!str_contains($css, $rule)) throw new RuntimeException('Universal Search visual/scroll contract is missing: ' . $rule);
}
if (!str_contains($css, '.app-page .dash-add{') || !str_contains($css, 'width:var(--global-action-width)') || !str_contains($css, 'height:var(--global-action-height)')) {
    throw new RuntimeException('Search and Add a new work no longer share the same action dimensions.');
}

// Live visual acceptance corrections: white Search with burgundy outline and
// black content and no duplicate Add a new work action on the Today dashboard. The dashboard
// selector is intentionally scoped because other modules use dash-add for real
// actions such as New lookbook.
foreach ([
    '.app-page .global-search-button{',
    'color:#1a1a19;',
    'background:#fff;',
    'border:1px solid var(--search-burgundy);',
    '.app-page .workspace-main.dash-page>.dash-head .dash-add{display:none!important}',
] as $acceptanceRule) {
    if (!str_contains($loader, $acceptanceRule)) {
        throw new RuntimeException('The approved live top-bar correction is missing: ' . $acceptanceRule);
    }
}
if (str_contains($loader, '.app-page .dash-head .dash-add{display:none!important}')) {
    throw new RuntimeException('Today-only Add action hiding must not suppress module header actions.');
}

// Autosuggest is query completion only. It may propose a real record title,
// but choosing that proposal must put the text into Search and run the normal
// full grouped modal search. Only a result in that populated modal may navigate
// to a record page.
foreach ([
    'global-search-suggestions',
    "input.setAttribute('aria-autocomplete', 'list')",
    'new MutationObserver(rebuild)',
    '.slice(0, 6)',
    "const applySuggestion = (option) =>",
    "option.type = 'button'",
    'option.dataset.suggestQuery = title.textContent',
    "input.dispatchEvent(new Event('input', { bubbles: true }))",
    'applySuggestion(options[activeIndex])',
    "event.key === 'ArrowDown'",
    "event.key === 'ArrowUp'",
    "event.key === 'Enter'",
    "event.key === 'Escape'",
    "search.addEventListener('load', installSearchAutosuggest)",
] as $autosuggestBehavior) {
    if (!str_contains($loader, $autosuggestBehavior)) {
        throw new RuntimeException('Query-completion autosuggest is missing: ' . $autosuggestBehavior);
    }
}
if (str_contains($loader, 'window.location.assign(') || str_contains($loader, 'link.href = sourceLink.href')) {
    throw new RuntimeException('Autosuggest must never navigate directly to a proposed record.');
}

// Free text and autocomplete are separate contracts. A lexical term such as
// "acrylic" may match a medium/materials field even though no artwork title
// contains that word. In that case there must be no unrelated title suggestion,
// and pressing Enter must fall through to the normal full search.
foreach ([
    "const normalizedQuery = query.toLowerCase().replace(/\\s+/g, ' ');",
    "const key = title.toLowerCase().replace(/\\s+/g, ' ');",
    'if (!key || !key.includes(normalizedQuery) || seen.has(key)) return false;',
    "} else if (event.key === 'Enter') {",
    'Enter without choosing a completion is always a normal free-text',
    'allow the event to bubble',
] as $freeTextBehavior) {
    if (!str_contains($loader, $freeTextBehavior)) {
        throw new RuntimeException('Free-text/autosuggest separation is missing: ' . $freeTextBehavior);
    }
}

// No vectors, LLM calls or visual embeddings are claimed as live. The adapter
// exists, but the database remains the source of truth today.
if (!str_contains($service, "'semantic' => ['available' => false") || !str_contains($service, 'function studio_search_semantic_candidates')) {
    throw new RuntimeException('Semantic capability must remain an explicit, inactive extension point.');
}

echo "Universal Search and global top-bar contract tests passed.\n";
