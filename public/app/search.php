<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/search_places.php';

const STUDIO_SEARCH_DOMAIN_LIMIT = 24;
const STUDIO_SEARCH_FUZZY_FALLBACK_LIMIT = 80;

/**
 * Universal Search domain registry.
 *
 * Gallery-only domains belong here later. They should be added to this one
 * registry with their own tenant/permission-aware retrieval function rather
 * than creating a second search engine.
 */
function studio_search_domains(array $user): array
{
    if ((int) ($user['studio_id'] ?? 0) < 1) {
        return [];
    }

    $domains = [
        'works' => ['label' => 'Works', 'searcher' => 'studio_search_works'],
        'people' => ['label' => 'People', 'searcher' => 'studio_search_people'],
        'sales' => ['label' => 'Sales', 'searcher' => 'studio_search_sales'],
        'documents' => ['label' => 'Documents', 'searcher' => 'studio_search_documents'],
        'lookbooks' => ['label' => 'Lookbooks', 'searcher' => 'studio_search_lookbooks'],
        'private-prices' => ['label' => 'Private prices', 'searcher' => 'studio_search_private_prices'],
        'places' => ['label' => 'Go to', 'searcher' => 'studio_search_places'],
        'help' => ['label' => 'Help', 'searcher' => 'studio_search_help'],
    ];
    return $domains;
}

function studio_search_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function studio_search_normalize(string $value): string
{
    $value = trim((string) preg_replace('/\s+/u', ' ', $value));
    return studio_search_lower($value);
}

function studio_search_parse_query(string $query, ?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $raw = trim((string) preg_replace('/\s+/u', ' ', $query));
    $lower = studio_search_lower($raw);
    $residual = $lower;

    $parsed = [
        'raw' => $raw,
        'normalized' => $lower,
        'tokens' => [],
        'identifier' => null,
        'email' => null,
        'category' => null,
        'availability' => null,
        'site_visible' => null,
        'min_price_minor' => null,
        'max_price_minor' => null,
        'date_from' => null,
        'date_to' => null,
        'sold_to' => null,
        'interest_query' => null,
        'buyer_category' => null,
        'interpretation' => [],
        'intent_domains' => [],
    ];

    if (preg_match('/\b([a-z]{2,8}-\d{3,})\b/i', $raw, $match)) {
        $parsed['identifier'] = strtoupper($match[1]);
        $parsed['interpretation']['reference'] = $parsed['identifier'];
    }

    if (preg_match('/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i', $raw, $match)) {
        $parsed['email'] = studio_search_lower($match[0]);
        $parsed['interpretation']['email'] = $match[0];
    }

    if (preg_match('/\b(?:under|below|less\s+than)\s*\$?([0-9][0-9,]*(?:\.\d{1,2})?)\b/i', $residual, $match)) {
        $parsed['max_price_minor'] = studio_search_money_to_minor($match[1]);
        $parsed['interpretation']['price'] = 'under ' . studio_search_display_amount($parsed['max_price_minor']);
        $residual = preg_replace('/\b(?:under|below|less\s+than)\s*\$?[0-9][0-9,]*(?:\.\d{1,2})?\b/i', ' ', $residual) ?? $residual;
    }
    if (preg_match('/\b(?:over|above|more\s+than)\s*\$?([0-9][0-9,]*(?:\.\d{1,2})?)\b/i', $residual, $match)) {
        $parsed['min_price_minor'] = studio_search_money_to_minor($match[1]);
        $parsed['interpretation']['price'] = 'over ' . studio_search_display_amount($parsed['min_price_minor']);
        $residual = preg_replace('/\b(?:over|above|more\s+than)\s*\$?[0-9][0-9,]*(?:\.\d{1,2})?\b/i', ' ', $residual) ?? $residual;
    }

    $categoryMap = [
        'painting' => 'Painting', 'paintings' => 'Painting',
        'sculpture' => 'Sculpture', 'sculptures' => 'Sculpture',
        'photography' => 'Photography', 'photograph' => 'Photography', 'photographs' => 'Photography',
        'drawing' => 'Drawing', 'drawings' => 'Drawing',
        'collage' => 'Collage', 'collages' => 'Collage',
    ];
    foreach ($categoryMap as $needle => $category) {
        if (preg_match('/\b' . preg_quote($needle, '/') . '\b/i', $residual)) {
            $parsed['category'] = $category;
            $parsed['interpretation']['type'] = $category;
            $residual = preg_replace('/\b' . preg_quote($needle, '/') . '\b/i', ' ', $residual) ?? $residual;
            break;
        }
    }

    if (preg_match('/\bnot\s+(?:on\s+(?:my\s+)?website|online)\b/i', $residual)) {
        $parsed['site_visible'] = false;
        $parsed['interpretation']['website'] = 'not on website';
        $residual = preg_replace('/\bnot\s+(?:on\s+(?:my\s+)?website|online)\b/i', ' ', $residual) ?? $residual;
    } elseif (preg_match('/\b(?:on\s+(?:my\s+)?website|online)\b/i', $residual)) {
        $parsed['site_visible'] = true;
        $parsed['interpretation']['website'] = 'on website';
        $residual = preg_replace('/\b(?:on\s+(?:my\s+)?website|online)\b/i', ' ', $residual) ?? $residual;
    }

    foreach (['available', 'reserved', 'sold'] as $status) {
        $pattern = $status === 'sold' ? '/\bsold\b(?!\s+to\b)/i' : '/\b' . $status . '\b/i';
        if (preg_match($pattern, $residual)) {
            $parsed['availability'] = $status;
            $parsed['interpretation']['status'] = $status;
            $residual = preg_replace($pattern, ' ', $residual) ?? $residual;
            break;
        }
    }

    if (preg_match('/\bpeople\s+interested\s+in\s+(.+)$/i', $residual, $match)) {
        $parsed['interest_query'] = trim($match[1]);
        $parsed['interpretation']['relationship'] = 'people interested in ' . trim($match[1]);
        $residual = preg_replace('/\bpeople\s+interested\s+in\s+.+$/i', ' ', $residual) ?? $residual;
    }

    if (preg_match('/\bsold\s+to\s+(.+)$/i', $residual, $match)) {
        $parsed['sold_to'] = trim($match[1]);
        $parsed['interpretation']['buyer'] = trim($match[1]);
        $residual = preg_replace('/\bsold\s+to\s+.+$/i', ' ', $residual) ?? $residual;
    }

    if (preg_match('/\bwho\s+bought\s+(?:my\s+)?(painting|paintings|sculpture|sculptures|photography|photograph|photographs|drawing|drawings|collage|collages)\b/i', $lower, $match)) {
        $key = studio_search_lower($match[1]);
        $parsed['buyer_category'] = $categoryMap[$key] ?? ucfirst(rtrim($key, 's'));
        $parsed['category'] = $parsed['buyer_category'];
        $parsed['interpretation']['buyer'] = 'buyer of ' . studio_search_lower($parsed['buyer_category']);
        $residual = preg_replace('/\bwho\s+bought\s+(?:my\s+)?(?:painting|paintings|sculpture|sculptures|photography|photograph|photographs|drawing|drawings|collage|collages)\b/i', ' ', $residual) ?? $residual;
    }

    $months = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
        'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
        'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];
    if (preg_match('/\b(last\s+)?(' . implode('|', array_keys($months)) . ')(?:\s+(20\d{2}))?\b/i', $residual, $match)) {
        $monthName = studio_search_lower($match[2]);
        $month = $months[$monthName];
        $explicitYear = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : null;
        if ($explicitYear !== null) {
            $year = $explicitYear;
        } elseif (!empty($match[1])) {
            $year = $month >= (int) $now->format('n') ? (int) $now->format('Y') - 1 : (int) $now->format('Y');
        } else {
            $year = $month > (int) $now->format('n') ? (int) $now->format('Y') - 1 : (int) $now->format('Y');
        }
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC'));
        $parsed['date_from'] = $start->format('Y-m-d');
        $parsed['date_to'] = $start->modify('first day of next month')->format('Y-m-d');
        $parsed['interpretation']['date'] = $start->format('F Y');
        $residual = preg_replace('/\b(?:last\s+)?' . preg_quote($monthName, '/') . '(?:\s+20\d{2})?\b/i', ' ', $residual) ?? $residual;
    }

    // Domain words are intent signals, not database facts. They keep a
    // structured query such as "sales last July" from dumping unrelated tables.
    $intentMap = [
        'works' => '/\b(?:work|works|artwork|artworks|inventory|painting|paintings|sculpture|sculptures|photography|photograph|photographs|drawing|drawings|collage|collages|available|reserved|website|online)\b/i',
        'people' => '/\b(?:people|person|collector|collectors|buyer|buyers|who|interested)\b/i',
        'sales' => '/\b(?:sale|sales|sold|bought|buyer|buyers|paid|payment)\b/i',
        'documents' => '/\b(?:document|documents|paperwork|invoice|receipt|certificate|packing\s+slip|shipping\s+summary|labels?|price\s+tags?|price\s+list|qr)\b/i',
        'lookbooks' => '/\blookbooks?\b/i',
        'private-prices' => '/\b(?:private\s+price|private\s+prices|offer|offers|quote|quoted)\b/i',
    ];
    foreach ($intentMap as $domain => $pattern) {
        if (preg_match($pattern, $lower)) {
            $parsed['intent_domains'][] = $domain;
        }
    }
    $parsed['intent_domains'] = array_values(array_unique($parsed['intent_domains']));

    $stopWords = array_flip([
        'a','an','and','any','art','artwork','artworks','at','find','for','from','i','in','me','my','of','on','please','record','records','sale','sales','show','the','thing','things','to','work','works','with','who','website','online','last','people','person','interested','bought','sold',
    ]);
    $parts = preg_split('/[^\p{L}\p{N}@._\-]+/u', studio_search_normalize($residual), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($parts as $part) {
        if (isset($stopWords[$part]) || strlen($part) < 2) {
            continue;
        }
        $parsed['tokens'][] = $part;
    }
    $parsed['tokens'] = array_values(array_unique($parsed['tokens']));

    return $parsed;
}

function studio_search_money_to_minor(string $amount): int
{
    $clean = str_replace(',', '', trim($amount));
    return max(0, (int) round(((float) $clean) * 100));
}

function studio_search_display_amount(int $minor): string
{
    return '$' . number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
}

function studio_search_like(string $value): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value) . '%';
}

function studio_search_prefix_like(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value) . '%';
}

function studio_search(array $user, string $query, string $scope = 'everything', array $context = []): array
{
    $domains = studio_search_domains($user);
    $parsed = studio_search_parse_query($query);
    $allowed = array_keys($domains);
    if ($scope !== 'everything' && !in_array($scope, $allowed, true)) {
        $scope = 'everything';
    }

    $allGroups = [];
    if ($query !== '') {
        foreach ($domains as $key => $domain) {
            if (!studio_search_should_search_domain($key, $parsed)) {
                continue;
            }
            $searcher = $domain['searcher'];
            $items = $searcher($user, $parsed, $context);
            if ($items !== []) {
                $allGroups[$key] = $items;
            }
        }
    }

    $groups = $scope === 'everything'
        ? $allGroups
        : (isset($allGroups[$scope]) ? [$scope => $allGroups[$scope]] : []);

    $all = [];
    foreach ($groups as $items) {
        foreach ($items as $item) {
            $all[] = $item;
        }
    }
    usort($all, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp((string) $a['title'], (string) $b['title']));

    $best = $all[0] ?? null;
    $second = $all[1] ?? null;
    $strong = $best !== null && (float) $best['score'] >= 60;
    $distinctBest = $best !== null && (float) $best['score'] >= 220;
    $ambiguous = $distinctBest && $second !== null
        && (float) $best['score'] < 900
        && abs((float) $best['score'] - (float) $second['score']) <= 8;

    $counts = [];
    foreach ($domains as $key => $domain) {
        $count = isset($allGroups[$key]) ? count($allGroups[$key]) : 0;
        $counts[$key] = $count >= STUDIO_SEARCH_DOMAIN_LIMIT ? STUDIO_SEARCH_DOMAIN_LIMIT . '+' : (string) $count;
    }

    return [
        'query' => $query,
        'scope' => $scope,
        'domains' => array_map(static fn (string $key, array $domain): array => ['key' => $key, 'label' => $domain['label']], array_keys($domains), array_values($domains)),
        'counts' => $counts,
        'total_matches' => array_sum(array_map(static fn (string $value): int => (int) rtrim($value, '+'), $counts)),
        'best_match' => $distinctBest ? $best : null,
        'strong_match' => $strong,
        'ambiguous' => $ambiguous,
        'groups' => $groups,
        'interpretation' => $parsed['interpretation'],
        'semantic' => ['available' => false, 'adapter' => 'not-configured'],
    ];
}

function studio_search_should_search_domain(string $domain, array $parsed): bool
{
    // Go to needs only two letters, so "A4" finds Paper size; Help stays at three.
    if ($domain === 'places') {
        return mb_strlen((string) ($parsed['raw'] ?? '')) >= 2;
    }
    if ($domain === 'help') {
        return mb_strlen((string) ($parsed['raw'] ?? '')) >= 3;
    }
    $tokens = $parsed['tokens'] !== [];
    $identifier = (bool) $parsed['identifier'];
    $email = (bool) $parsed['email'];
    $intent = $parsed['intent_domains'];

    // Ordinary lexical searches are genuinely global. Exact references are too,
    // because the same durable reference can appear on connected sales/docs.
    if ($tokens || $identifier) {
        return true;
    }
    if ($email) {
        return in_array($domain, ['people', 'sales', 'documents', 'lookbooks', 'private-prices'], true);
    }
    if ($parsed['interest_query']) {
        return $domain === 'people';
    }
    if ($parsed['buyer_category']) {
        return in_array($domain, ['people', 'sales'], true);
    }
    if ($parsed['sold_to']) {
        return in_array($domain, ['works', 'people', 'sales'], true);
    }
    if ($parsed['date_from'] || $parsed['date_to']) {
        return $domain === 'sales';
    }
    if ($parsed['site_visible'] !== null || $parsed['availability'] || $parsed['min_price_minor'] !== null || $parsed['max_price_minor'] !== null) {
        return $domain === 'works';
    }
    if ($parsed['category']) {
        return in_array($domain, ['works', 'sales'], true);
    }
    if ($intent !== []) {
        return in_array($domain, $intent, true);
    }
    return false;
}

function studio_search_works(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['a.studio_id = :studio_id', 'a.deleted_at IS NULL', "a.catalogue_status <> 'archived'"];
    $params = ['studio_id' => $studioId];

    if ($parsed['category']) {
        $where[] = 'a.category = :category';
        $params['category'] = $parsed['category'];
    }
    if ($parsed['availability']) {
        $where[] = 'a.availability_status = :availability';
        $params['availability'] = $parsed['availability'];
    }
    if ($parsed['site_visible'] !== null) {
        $where[] = 'a.public_site_visible = :site_visible';
        $params['site_visible'] = $parsed['site_visible'] ? 1 : 0;
    }
    if ($parsed['max_price_minor'] !== null) {
        $where[] = 'a.price_minor < :max_price';
        $params['max_price'] = $parsed['max_price_minor'];
    }
    if ($parsed['min_price_minor'] !== null) {
        $where[] = 'a.price_minor > :min_price';
        $params['min_price'] = $parsed['min_price_minor'];
    }
    if ($parsed['sold_to']) {
        $where[] = "EXISTS (SELECT 1 FROM sales sx JOIN contacts cx ON cx.id = sx.contact_id AND cx.studio_id = sx.studio_id WHERE sx.studio_id = :sold_studio AND sx.artwork_id = a.id AND LOWER(cx.name) LIKE :sold_to ESCAPE '\\\\')";
        $params['sold_studio'] = $studioId;
        $params['sold_to'] = studio_search_like(studio_search_lower($parsed['sold_to']));
    }

    $textExpression = "CONCAT_WS(' ', a.title, a.inventory_id, a.series_text, a.subject_text, a.medium_materials, a.support_materials, a.style_tags, a.catalog_caption, a.public_description, a.visual_interpretation, a.location_text, CAST(a.keywords AS CHAR))";
    studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'work');

    $sql = "SELECT a.id,a.inventory_id,a.title,a.category,a.year_created,a.medium_materials,a.price_minor,a.currency_code,a.availability_status,a.location_text,a.public_site_visible,a.updated_at,
                   i.storage_path AS primary_image
            FROM artworks a
            LEFT JOIN artwork_images i ON i.artwork_id = a.id AND i.sort_order = 0
            WHERE " . implode(' AND ', $where) . "
            ORDER BY a.updated_at DESC, a.id DESC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);

    if ($rows === [] && studio_search_can_fuzzy_fallback($parsed)) {
        $fallback = db()->prepare("SELECT a.id,a.inventory_id,a.title,a.category,a.year_created,a.medium_materials,a.price_minor,a.currency_code,a.availability_status,a.location_text,a.public_site_visible,a.updated_at,
                                          i.storage_path AS primary_image
                                   FROM artworks a
                                   LEFT JOIN artwork_images i ON i.artwork_id = a.id AND i.sort_order=0
                                   WHERE a.studio_id = :studio_id AND a.deleted_at IS NULL AND a.catalogue_status <> 'archived'
                                   ORDER BY a.updated_at DESC LIMIT " . STUDIO_SEARCH_FUZZY_FALLBACK_LIMIT);
        $fallback->execute(['studio_id' => $studioId]);
        $rows = array_values(array_filter($fallback->fetchAll(), static fn (array $row): bool => studio_search_fuzzy_row_matches($row, $parsed['tokens'])));
        $rows = array_slice($rows, 0, STUDIO_SEARCH_DOMAIN_LIMIT);
    }

    $items = [];
    foreach ($rows as $row) {
        $score = studio_search_score($row, $parsed, ['title', 'inventory_id', 'medium_materials', 'location_text', 'category', 'availability_status']);
        if ($parsed['identifier'] && studio_search_lower((string) $row['inventory_id']) === studio_search_lower((string) $parsed['identifier'])) {
            $score += 250;
        }
        if ($parsed['normalized'] !== '' && studio_search_normalize((string) $row['title']) === $parsed['normalized']) {
            $score += 180;
        }
        if (($context['type'] ?? '') === 'artwork' && (int) ($context['id'] ?? 0) === (int) $row['id'] && $score > 0) {
            $score += 25;
        }
        $items[] = [
            'id' => 'work:' . (int) $row['id'],
            'domain' => 'works',
            'type' => 'Work',
            'title' => (string) $row['title'],
            'subtitle' => trim((string) $row['inventory_id'] . ', ' . (string) $row['category']),
            'meta' => array_values(array_filter([
                $row['location_text'] ?: null,
                ucfirst(str_replace('_', ' ', (string) $row['availability_status'])),
                studio_search_format_money((int) $row['price_minor'], (string) $row['currency_code']),
            ])),
            'url' => url('artwork', ['id' => (int) $row['id']]),
            'image' => $row['primary_image'] ? public_versioned_image_url((string)$row['primary_image'],$row['updated_at']??'') : null,
            'score' => $score,
        ];
    }
    return studio_search_sort($items);
}

function studio_search_people(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['c.studio_id = :studio_id'];
    $params = ['studio_id' => $studioId];

    if ($parsed['interest_query']) {
        $where[] = "EXISTS (SELECT 1 FROM artwork_interests ai JOIN artworks ax ON ax.id = ai.artwork_id AND ax.deleted_at IS NULL WHERE ai.studio_id = :interest_studio AND ai.contact_id = c.id AND (LOWER(ax.title) LIKE :interest_query ESCAPE '\\\\' OR LOWER(ax.inventory_id) LIKE :interest_query ESCAPE '\\\\'))";
        $params['interest_studio'] = $studioId;
        $params['interest_query'] = studio_search_like(studio_search_lower($parsed['interest_query']));
    } elseif ($parsed['sold_to']) {
        $where[] = "LOWER(c.name) LIKE :sold_to_person ESCAPE '\\\\'";
        $params['sold_to_person'] = studio_search_like(studio_search_lower($parsed['sold_to']));
    } elseif ($parsed['buyer_category']) {
        $where[] = "EXISTS (SELECT 1 FROM sales sx JOIN artworks ax ON ax.id = sx.artwork_id WHERE sx.studio_id = :buyer_studio AND sx.contact_id = c.id AND sx.status = 'paid' AND ax.category = :buyer_category)";
        $params['buyer_studio'] = $studioId;
        $params['buyer_category'] = $parsed['buyer_category'];
    } else {
        $textExpression = "CONCAT_WS(' ', c.name, c.email, c.phone, c.city, c.region, c.source_text, c.contact_type)";
        studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'person');
    }

    if ($parsed['email']) {
        $where[] = 'LOWER(c.email) = :person_email';
        $params['person_email'] = $parsed['email'];
    }

    $sql = "SELECT c.id,c.name,c.email,c.city,c.region,c.contact_type,c.source_text,c.updated_at
            FROM contacts c
            WHERE " . implode(' AND ', $where) . "
            ORDER BY c.updated_at DESC,c.name ASC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);

    if ($rows === [] && !$parsed['interest_query'] && !$parsed['buyer_category'] && studio_search_can_fuzzy_fallback($parsed)) {
        $fallback = db()->prepare("SELECT c.id,c.name,c.email,c.city,c.region,c.contact_type,c.source_text,c.updated_at FROM contacts c WHERE c.studio_id = :studio_id ORDER BY c.updated_at DESC LIMIT " . STUDIO_SEARCH_FUZZY_FALLBACK_LIMIT);
        $fallback->execute(['studio_id' => $studioId]);
        $rows = array_values(array_filter($fallback->fetchAll(), static fn (array $row): bool => studio_search_fuzzy_row_matches($row, $parsed['tokens'])));
        $rows = array_slice($rows, 0, STUDIO_SEARCH_DOMAIN_LIMIT);
    }

    $items = [];
    foreach ($rows as $row) {
        $score = studio_search_score($row, $parsed, ['name', 'email', 'city', 'region', 'contact_type', 'source_text']) + (($parsed['interest_query'] || $parsed['buyer_category'] || $parsed['sold_to']) ? 130 : 0);
        if ($parsed['normalized'] !== '' && studio_search_normalize((string) $row['name']) === $parsed['normalized']) {
            $score += 180;
        }
        if ($parsed['email'] && studio_search_lower((string) $row['email']) === $parsed['email']) {
            $score += 250;
        }
        $items[] = [
            'id' => 'person:' . (int) $row['id'],
            'domain' => 'people',
            'type' => 'Person',
            'title' => (string) $row['name'],
            'subtitle' => ucfirst((string) $row['contact_type']),
            'meta' => array_values(array_filter([$row['email'] ?: null, trim((string) $row['city'] . ($row['region'] ? ', ' . $row['region'] : '')) ?: null])),
            'url' => url('contacts', ['id' => (int) $row['id']]),
            'image' => null,
            'score' => $score,
        ];
    }
    return studio_search_sort($items);
}

function studio_search_sales(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['s.studio_id = :studio_id'];
    $params = ['studio_id' => $studioId];

    if ($parsed['date_from'] && $parsed['date_to']) {
        $where[] = 'COALESCE(s.sold_on, DATE(s.created_at)) >= :date_from AND COALESCE(s.sold_on, DATE(s.created_at)) < :date_to';
        $params['date_from'] = $parsed['date_from'];
        $params['date_to'] = $parsed['date_to'];
    }
    if ($parsed['category']) {
        $where[] = 'a.category = :sale_category';
        $params['sale_category'] = $parsed['category'];
    }
    if ($parsed['sold_to']) {
        $where[] = "LOWER(c.name) LIKE :sale_buyer ESCAPE '\\\\'";
        $params['sale_buyer'] = studio_search_like(studio_search_lower($parsed['sold_to']));
    }
    $textExpression = "CONCAT_WS(' ', a.title, a.inventory_id, c.name, c.email, s.sale_uuid, s.provider_reference, s.status, s.payment_provider)";
    studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'sale');

    $sql = "SELECT s.id,s.sale_uuid,s.status,s.artwork_minor,s.shipping_minor,s.tax_minor,s.currency_code,s.sold_on,s.created_at,s.provider_reference,
                   a.id AS artwork_id,a.title,a.inventory_id,a.category,c.name AS contact_name,c.email AS contact_email
            FROM sales s
            JOIN artworks a ON a.id = s.artwork_id AND a.studio_id = s.studio_id
            LEFT JOIN contacts c ON c.id = s.contact_id AND c.studio_id = s.studio_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY COALESCE(s.sold_on,DATE(s.created_at)) DESC,s.id DESC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);
    $items = [];
    foreach ($rows as $row) {
        $total = (int) $row['artwork_minor'] + (int) $row['shipping_minor'] + (int) $row['tax_minor'];
        $score = studio_search_score($row, $parsed, ['sale_uuid', 'provider_reference', 'title', 'inventory_id', 'contact_name', 'contact_email', 'status', 'category']) + (($parsed['date_from'] || $parsed['buyer_category']) ? 100 : 0);
        $reference = studio_search_lower((string) $parsed['identifier']);
        if ($reference !== '' && in_array($reference, [studio_search_lower((string) $row['sale_uuid']), studio_search_lower((string) $row['provider_reference'])], true)) {
            $score += 250;
        }
        $items[] = [
            'id' => 'sale:' . (int) $row['id'],
            'domain' => 'sales',
            'type' => 'Sale',
            'title' => 'Sale of ' . (string) $row['title'],
            'subtitle' => $row['contact_name'] ? (string) $row['contact_name'] : (string) $row['inventory_id'],
            'meta' => array_values(array_filter([
                $row['sold_on'] ?: substr((string) $row['created_at'], 0, 10),
                ucfirst((string) $row['status']),
                studio_search_format_money($total, (string) $row['currency_code']),
            ])),
            'url' => url('sales', ['id' => (int) $row['id']]),
            'image' => null,
            'score' => $score,
        ];
    }
    return studio_search_sort($items);
}

function studio_search_documents(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['d.studio_id = :studio_id'];
    $params = ['studio_id' => $studioId];
    $textExpression = "CONCAT_WS(' ', d.document_number, d.document_type, a.title, a.inventory_id, c.name, c.email, s.sale_uuid)";
    studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'document');
    $sql = "SELECT d.id,d.document_number,d.document_type,d.sale_id,d.artwork_id,d.updated_at,a.title,a.inventory_id,c.name AS contact_name,c.email AS contact_email,s.sale_uuid
            FROM sale_documents d
            JOIN artworks a ON a.id = d.artwork_id AND a.studio_id = d.studio_id
            LEFT JOIN sales s ON s.id = d.sale_id AND s.studio_id = d.studio_id
            LEFT JOIN contacts c ON c.id = d.contact_id AND c.studio_id = d.studio_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY d.updated_at DESC,d.id DESC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);
    $items = [];
    foreach ($rows as $row) {
        $type = str_replace('_', '-', (string) $row['document_type']);
        $score = studio_search_score($row, $parsed, ['document_number', 'document_type', 'title', 'inventory_id', 'contact_name', 'contact_email', 'sale_uuid']);
        if ($parsed['identifier'] && studio_search_lower((string) $row['document_number']) === studio_search_lower((string) $parsed['identifier'])) {
            $score += 250;
        }
        $items[] = [
            'id' => 'document:' . (int) $row['id'],
            'domain' => 'documents',
            'type' => 'Document',
            'title' => ucwords(str_replace('-', ' ', $type)) . ': ' . (string) $row['document_number'],
            'subtitle' => (string) $row['title'],
            'meta' => array_values(array_filter([$row['contact_name'] ?: null, (string) $row['inventory_id']])),
            'url' => url('document', array_filter(['type' => $type, 'sale_id' => $row['sale_id'] ? (int) $row['sale_id'] : null, 'artwork_id' => (int) $row['artwork_id']], static fn ($value): bool => $value !== null)),
            'image' => null,
            'score' => $score,
        ];
    }
    $wallLabel = studio_search_wall_label($user, $parsed, $context);
    if ($wallLabel !== null) $items[] = $wallLabel;
    return studio_search_sort($items);
}

/**
 * Wall label is printed on demand and never stored, so Documents offers it by
 * name (issue #759). From an artwork, that work is ticked on the sheet.
 */
function studio_search_wall_label(array $user, array $parsed, array $context): ?array
{
    if (!preg_match('/\b(?:labels?|wall\s+labels?|price\s+tags?|price\s+list|qr|fairs?|booth)\b/i', (string) ($parsed['raw'] ?? ''))) return null;
    require_once __DIR__ . '/fair_kit.php';
    $artworkId = ($context['type'] ?? '') === 'artwork' ? (int) ($context['id'] ?? 0) : 0;
    return [
        'id' => 'document:wall-label',
        'domain' => 'documents',
        'type' => 'Document',
        'title' => t('fair_kit.document', 'Wall label'),
        'subtitle' => t('fair_kit.search.document', 'Print labels and a price list'),
        'meta' => [t('fair_kit.search.document_meta', 'For a fair, open studio or show')],
        'url' => fair_kit_sheet_url($artworkId),
        'image' => null,
        'score' => 150,
    ];
}

function studio_search_lookbooks(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['l.studio_id = :studio_id'];
    $params = ['studio_id' => $studioId];
    $textExpression = "CONCAT_WS(' ', l.name, l.introduction, l.contact_name, l.contact_email, l.status)";
    studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'lookbook');
    $sql = "SELECT l.id,l.name,l.introduction,l.contact_name,l.contact_email,l.status,l.updated_at
            FROM lookbooks l
            WHERE " . implode(' AND ', $where) . "
            ORDER BY l.updated_at DESC,l.id DESC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);
    $items = [];
    foreach ($rows as $row) {
        $score = studio_search_score($row, $parsed, ['name', 'contact_name', 'contact_email', 'status', 'introduction']);
        if ($parsed['normalized'] !== '' && studio_search_normalize((string) $row['name']) === $parsed['normalized']) {
            $score += 180;
        }
        $items[] = [
            'id' => 'lookbook:' . (int) $row['id'],
            'domain' => 'lookbooks',
            'type' => 'Lookbook',
            'title' => (string) $row['name'],
            'subtitle' => $row['contact_name'] ? 'For ' . (string) $row['contact_name'] : ucfirst((string) $row['status']),
            'meta' => array_values(array_filter([ucfirst((string) $row['status']), $row['contact_email'] ?: null])),
            'url' => url('lookbooks', ['id' => (int) $row['id']]),
            'image' => null,
            'score' => $score,
        ];
    }
    return studio_search_sort($items);
}

function studio_search_private_prices(array $user, array $parsed, array $context): array
{
    $studioId = (int) $user['studio_id'];
    $where = ['p.studio_id = :studio_id'];
    $params = ['studio_id' => $studioId];
    $textExpression = "CONCAT_WS(' ', a.title, a.inventory_id, c.name, c.email, p.status, p.pricing_mode)";
    studio_search_add_text_conditions($where, $params, $parsed, $textExpression, 'price');
    $sql = "SELECT p.id,p.status,p.price_minor,p.shipping_minor,p.currency_code,p.expires_on,p.updated_at,a.title,a.inventory_id,c.name AS contact_name,c.email AS contact_email
            FROM private_prices p
            JOIN artworks a ON a.id = p.artwork_id AND a.studio_id = p.studio_id
            JOIN contacts c ON c.id = p.contact_id AND c.studio_id = p.studio_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY p.updated_at DESC,p.id DESC
            LIMIT " . STUDIO_SEARCH_DOMAIN_LIMIT;
    $rows = studio_search_rows($sql, $params);
    $items = [];
    foreach ($rows as $row) {
        $statusLabel = (string) $row['status'];
        if ($statusLabel === 'active' && !empty($row['expires_on']) && (string) $row['expires_on'] < gmdate('Y-m-d')) {
            $statusLabel = 'expired';
        }
        $items[] = [
            'id' => 'private-price:' . (int) $row['id'],
            'domain' => 'private-prices',
            'type' => 'Private price',
            'title' => (string) $row['title'],
            'subtitle' => 'For ' . (string) $row['contact_name'],
            'meta' => array_values(array_filter([
                ucfirst($statusLabel),
                studio_search_format_money((int) $row['price_minor'], (string) $row['currency_code']),
                $row['expires_on'] ? 'Expires ' . $row['expires_on'] : null,
            ])),
            'url' => url('private-prices', ['id' => (int) $row['id']]),
            'image' => null,
            'score' => studio_search_score($row, $parsed, ['title', 'inventory_id', 'contact_name', 'contact_email', 'status']),
        ];
    }
    return studio_search_sort($items);
}

/**
 * Help guides from the public Help site. The guide list is
 * read (public, read-only, fixed address) at most every six hours and kept in a
 * small local file, so typing a search never waits on the Help site. Guides
 * never outrank the artist's own records (a best match needs 220).
 */
const STUDIO_HELP_GUIDES_TTL = 21600;

function studio_search_help(array $user, array $parsed, array $context): array
{
    $query = studio_search_lower(trim((string) ($parsed['raw'] ?? '')));
    if (mb_strlen($query) < 3) {
        return [];
    }
    $guides = studio_help_guides();
    if ($guides === []) {
        return [];
    }
    $words = array_values(array_filter((array) ($parsed['tokens'] ?? []), static fn ($t): bool => mb_strlen((string) $t) >= 3));
    if ($words === []) {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn ($t): bool => mb_strlen($t) >= 3));
    }
    if ($words === []) {
        return [];
    }
    $skip = ['how','what','why','when','where','can','does','the','and','you','your','for','with','into','about'];
    $words = array_values(array_diff($words, $skip));
    if ($words === []) {
        return [];
    }
    $stem = static fn (string $w): string => mb_strlen($w) > 5 ? (string) preg_replace('/(ings|ing|ers|er|es|s)$/u', '', $w) : $w;
    $has = static fn (string $text, string $w): bool => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '/u', $text) === 1;
    $items = [];
    foreach ($guides as $guide) {
        $title = studio_search_lower($guide['title']);
        $summary = studio_search_lower($guide['summary']);
        $body = studio_search_lower($guide['body']);
        $found = 0;
        $weight = 0;
        foreach ($words as $word) {
            $w = $stem((string) $word);
            if ($has($title, $w)) { $found++; $weight += 3; }
            elseif ($has($summary, $w)) { $found++; $weight += 2; }
            elseif ($has($body, $w)) { $found++; $weight += 1; }
        }
        if ($found < count($words)) {
            continue;
        }
        $phrase = str_contains($title, $query) ? 20 : 0;
        $items[] = [
            'id' => 'help:' . md5($guide['url']),
            'domain' => 'help',
            'type' => 'Help guide',
            'title' => $guide['title'],
            'subtitle' => mb_strlen($guide['summary']) > 140 ? rtrim(mb_substr($guide['summary'], 0, 137)) . '...' : ($guide['summary'] !== '' ? $guide['summary'] : 'Help guide'),
            'meta' => ['Opens the Help site'],
            'url' => $guide['url'],
            'external' => true,
            'image' => null,
            'score' => 40 + $phrase + 10 * $weight / count($words) - mb_strlen($guide['title']) / 100,
        ];
    }
    usort($items, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['title'], $b['title']));
    return array_slice($items, 0, 8);
}

/** Help guides: title, summary, plain body text and address. */
function studio_help_guides(): array
{
    static $memo = null;
    if ($memo !== null) {
        return $memo;
    }
    $file = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'studio-help-guides-' . substr(md5(__DIR__), 0, 12) . '.json';
    $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $fresh = is_array($cached) && (int) ($cached['at'] ?? 0) > time() - STUDIO_HELP_GUIDES_TTL;
    if ($fresh || PHP_SAPI === 'cli' || getenv('STUDIO_HELP_SEARCH_OFF') || !function_exists('curl_init')) {
        return $memo = is_array($cached['guides'] ?? null) ? $cached['guides'] : [];
    }
    $guides = [];
    for ($page = 1; $page <= 5; $page++) {
        $rows = studio_help_guides_fetch($page);
        if ($rows === null) {
            // Help site unreachable: keep using the last good list, retry later.
            if (is_array($cached['guides'] ?? null)) {
                @file_put_contents($file, json_encode(['at' => time() - STUDIO_HELP_GUIDES_TTL + 900, 'guides' => $cached['guides']]), LOCK_EX);
                return $memo = $cached['guides'];
            }
            return $memo = [];
        }
        $plain = static fn (mixed $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach ($rows as $row) {
            if (!is_array($row) || !in_array('fb_product-studio-operations', (array) ($row['class_list'] ?? []), true)) {
                continue;
            }
            $url = (string) ($row['link'] ?? '');
            $title = $plain($row['title']['rendered'] ?? '');
            if ($title === '' || !studio_help_guide_url_ok($url)) {
                continue;
            }
            $guides[] = [
                'title' => mb_substr($title, 0, 200),
                'summary' => mb_substr($plain($row['excerpt']['rendered'] ?? ''), 0, 400),
                'body' => mb_substr($plain($row['content']['rendered'] ?? ''), 0, 6000),
                'url' => $url,
            ];
        }
        if (count($rows) < 100) {
            break;
        }
    }
    @file_put_contents($file, json_encode(['at' => time(), 'guides' => $guides]), LOCK_EX);
    return $memo = $guides;
}

/**
 * A guide address Search may link to: a guide on the current Help site only.
 */
function studio_help_guide_url_ok(string $url): bool
{
    return preg_match('#^https://support\.museum\.studio/documentation/[a-z0-9\-/]+$#', $url) === 1;
}

/** One page of published guides, or null when the Help site cannot be read. */
function studio_help_guides_fetch(int $page): ?array
{
    $endpoint = studio_support_origin() . '/wp-json/wp/v2/fb_support_article?' . http_build_query([
        'per_page' => 100,
        'page' => $page,
        '_fields' => 'title,link,excerpt,content,class_list',
    ]);
    $curl = curl_init($endpoint);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'StudioOperations-HelpSearch/1',
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status === 400 && $page > 1) {
        return [];
    }
    if (!is_string($body) || $status !== 200 || strlen($body) > 8000000) {
        return null;
    }
    $rows = json_decode($body, true);
    return is_array($rows) && array_is_list($rows) ? $rows : null;
}

function studio_search_add_text_conditions(array &$where, array &$params, array $parsed, string $expression, string $prefix): void
{
    $tokenConditions = [];
    foreach ($parsed['tokens'] as $index => $token) {
        $name = $prefix . '_token_' . $index;
        $tokenConditions[] = "LOWER({$expression}) LIKE :{$name} ESCAPE '\\\\'";
        $params[$name] = studio_search_like($token);
    }

    if ($parsed['identifier']) {
        $identifierName = $prefix . '_identifier';
        $identifier = "LOWER({$expression}) LIKE :{$identifierName}_like ESCAPE '\\\\'";
        $params[$identifierName . '_like'] = studio_search_like(studio_search_lower($parsed['identifier']));
        if ($tokenConditions !== []) {
            $where[] = '(' . $identifier . ' OR (' . implode(' AND ', $tokenConditions) . '))';
        } else {
            $where[] = $identifier;
        }
        return;
    }

    if ($parsed['email']) {
        $emailName = $prefix . '_email';
        $where[] = "LOWER({$expression}) LIKE :{$emailName} ESCAPE '\\\\'";
        $params[$emailName] = studio_search_like($parsed['email']);
    }

    if ($tokenConditions !== []) {
        $where[] = '(' . implode(' AND ', $tokenConditions) . ')';
    }
}

function studio_search_rows(string $sql, array $params): array
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function studio_search_score(array $row, array $parsed, array $fields): float
{
    $raw = $parsed['normalized'];
    $score = 0.0;
    $structured = $parsed['category'] || $parsed['availability'] || $parsed['site_visible'] !== null
        || $parsed['min_price_minor'] !== null || $parsed['max_price_minor'] !== null
        || $parsed['date_from'] || $parsed['sold_to'] || $parsed['interest_query'] || $parsed['buyer_category'];
    if ($structured) {
        $score += 70;
    }

    foreach ($fields as $field) {
        $value = studio_search_normalize((string) ($row[$field] ?? ''));
        if ($value === '') {
            continue;
        }
        if ($parsed['identifier'] && studio_search_lower((string) $parsed['identifier']) === $value) {
            $score = max($score, 1000);
        }
        if ($parsed['email'] && (string) $parsed['email'] === $value) {
            $score = max($score, 980);
        }
        if ($raw !== '' && $raw === $value) {
            $score = max($score, 930);
        }
        foreach ($parsed['tokens'] as $token) {
            if ($value === $token) {
                $score += 180;
            } elseif (str_starts_with($value, $token)) {
                $score += 95;
            } elseif (str_contains($value, $token)) {
                $score += 48;
            } elseif (studio_search_fuzzy_contains($value, $token)) {
                $score += 28;
            }
        }
    }

    return $score;
}

function studio_search_can_fuzzy_fallback(array $parsed): bool
{
    return count($parsed['tokens']) === 1 && strlen((string) $parsed['tokens'][0]) >= 4
        && !$parsed['identifier'] && !$parsed['email'];
}

function studio_search_fuzzy_row_matches(array $row, array $tokens): bool
{
    $haystack = studio_search_normalize(implode(' ', array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', $row)));
    foreach ($tokens as $token) {
        if (!studio_search_fuzzy_contains($haystack, $token)) {
            return false;
        }
    }
    return true;
}

function studio_search_fuzzy_contains(string $haystack, string $token): bool
{
    if (str_contains($haystack, $token)) {
        return true;
    }
    $maxDistance = strlen($token) >= 5 ? 2 : 1;
    foreach (preg_split('/[^\p{L}\p{N}\-]+/u', $haystack, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        if (abs(strlen($word) - strlen($token)) <= $maxDistance && levenshtein($word, $token) <= $maxDistance) {
            return true;
        }
    }
    return false;
}

function studio_search_format_money(int $minor, string $currency): string
{
    return format_money($minor, strtoupper($currency));
}

function studio_search_sort(array $items): array
{
    usort($items, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp((string) $a['title'], (string) $b['title']));
    return array_slice($items, 0, STUDIO_SEARCH_DOMAIN_LIMIT);
}

/**
 * Semantic retrieval extension point.
 *
 * Intentionally returns no candidates today. A future embedding adapter must
 * receive the already-authorized tenant/domain candidate universe, return only
 * real record IDs, and never become a source of record truth.
 */
function studio_search_semantic_candidates(array $user, array $parsed, string $domain): array
{
    return [];
}
