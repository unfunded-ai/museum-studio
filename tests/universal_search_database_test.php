<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/public/app/bootstrap.php';
require_once $root . '/public/app/search.php';

$GLOBALS['studio_ops_config'] = [
    'installed' => true,
    'database' => [
        'host' => getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306),
        'name' => getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test',
        'user' => getenv('STUDIO_TEST_DB_USER') ?: 'root',
        'password' => getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root',
    ],
];

$pdo = db();
// Mirror public/studio/search.php. This is the production fix for MySQL JSON keyword
// text (utf8mb4_bin) being compared with prepared LIKE literals.
$pdo->exec("SET collation_connection = 'utf8mb4_bin'");

$schema = [
    // Search checks the studio's plan (and any Pro Bono plan), which the app
    // reads from these two tables. With no rows the studio is on the default plan.
    // An earlier step may already have made them in the shared test database.
    "CREATE TABLE IF NOT EXISTS studios (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_kind VARCHAR(20) NOT NULL DEFAULT 'artist'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS studio_settings (
        studio_id BIGINT UNSIGNED NOT NULL, setting_key VARCHAR(120) NOT NULL, setting_value MEDIUMTEXT NULL,
        updated_at DATETIME NOT NULL, PRIMARY KEY (studio_id, setting_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE artworks (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        inventory_id VARCHAR(40) NOT NULL, title VARCHAR(255) NOT NULL, category VARCHAR(50) NOT NULL,
        year_created SMALLINT UNSIGNED NOT NULL, series_text VARCHAR(255) NULL, subject_text VARCHAR(255) NULL,
        medium_materials TEXT NULL, support_materials TEXT NULL, style_tags TEXT NULL, catalog_caption TEXT NULL,
        public_description MEDIUMTEXT NULL, visual_interpretation MEDIUMTEXT NULL, keywords JSON NULL,
        price_minor BIGINT UNSIGNED NOT NULL DEFAULT 0, currency_code CHAR(3) NOT NULL DEFAULT 'USD',
        availability_status VARCHAR(30) NOT NULL DEFAULT 'available', location_text VARCHAR(255) NULL,
        public_site_visible TINYINT(1) NOT NULL DEFAULT 1, catalogue_status VARCHAR(30) NOT NULL DEFAULT 'active',
        deleted_at DATETIME NULL,
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE artwork_images (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, artwork_id BIGINT UNSIGNED NOT NULL,
        sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0, storage_path VARCHAR(500) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE contacts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(255) NOT NULL, email VARCHAR(254) NULL, phone VARCHAR(100) NULL, city VARCHAR(120) NULL,
        region VARCHAR(120) NULL, source_text VARCHAR(255) NULL, contact_type VARCHAR(40) NOT NULL DEFAULT 'interested',
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE sales (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        artwork_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NULL, sale_uuid CHAR(36) NOT NULL,
        status VARCHAR(30) NOT NULL, payment_provider VARCHAR(50) NULL, provider_reference VARCHAR(255) NULL,
        artwork_minor BIGINT UNSIGNED NOT NULL DEFAULT 0, shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
        tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0, currency_code CHAR(3) NOT NULL DEFAULT 'USD',
        sold_on DATE NULL, created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE sale_documents (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        document_number VARCHAR(80) NOT NULL, document_type VARCHAR(40) NOT NULL, sale_id BIGINT UNSIGNED NULL,
        artwork_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NULL, updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE lookbooks (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(255) NOT NULL, introduction TEXT NULL, contact_name VARCHAR(255) NULL,
        contact_email VARCHAR(254) NULL, status VARCHAR(30) NOT NULL DEFAULT 'draft', updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE private_prices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL,
        artwork_id BIGINT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'draft', pricing_mode VARCHAR(30) NOT NULL DEFAULT 'exact',
        price_minor BIGINT UNSIGNED NOT NULL DEFAULT 0, shipping_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
        currency_code CHAR(3) NOT NULL DEFAULT 'USD', expires_on DATE NULL, updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
foreach ($schema as $statement) $pdo->exec($statement);

$user = ['id' => 1, 'studio_id' => 1, 'studio_name' => 'Search Test Studio', 'display_name' => 'Search Tester'];
$now = gmdate('Y-m-d H:i:s');

$work = $pdo->prepare(
    'INSERT INTO artworks (studio_id,inventory_id,title,category,year_created,medium_materials,keywords,price_minor,currency_code,availability_status,public_site_visible,catalogue_status,updated_at)
     VALUES (1,:inventory_id,:title,:category,:year_created,:medium_materials,:keywords,:price_minor,"USD","available",1,"active",:updated_at)'
);
foreach ([
    ['SO-000001', 'Saffron Weather', 'Painting', 2019, 660000, '["Neo-Expressionism","Painting"]'],
    ['SO-000005', 'Garden After Rain', 'Sculpture', 2025, 267000, '["Urban","Sculpture"]'],
] as [$inventoryId, $title, $category, $year, $price, $keywords]) {
    $work->execute([
        'inventory_id' => $inventoryId, 'title' => $title, 'category' => $category,
        'year_created' => $year, 'medium_materials' => 'Acrylic, Ink, Metal',
        'keywords' => $keywords, 'price_minor' => $price, 'updated_at' => $now,
    ]);
}

$pdo->prepare(
    'INSERT INTO contacts (studio_id,name,email,city,region,source_text,contact_type,updated_at)
     VALUES (1,"Margit Halvorsen","margit.halvorsen@example.com","Malmo","Skane","Instagram","collector",:updated_at)'
)->execute(['updated_at' => $now]);
$contactId = (int) $pdo->lastInsertId();
$masterId = (int) $pdo->query("SELECT id FROM artworks WHERE title='Saffron Weather'")->fetchColumn();
$pdo->prepare(
    'INSERT INTO sales (studio_id,artwork_id,contact_id,sale_uuid,status,payment_provider,artwork_minor,shipping_minor,tax_minor,currency_code,sold_on,created_at)
     VALUES (1,:artwork_id,:contact_id,"11111111-1111-4111-8111-111111111111","paid","paypal",660000,0,0,"USD","2026-07-12",:created_at)'
)->execute(['artwork_id' => $masterId, 'contact_id' => $contactId, 'created_at' => $now]);

$hasTitle = static function (array $result, string $domain, string $title): bool {
    foreach ($result['groups'][$domain] ?? [] as $item) {
        if (($item['title'] ?? '') === $title) return true;
    }
    return false;
};

if (!$hasTitle(studio_search($user, 'Garden After Rain'), 'works', 'Garden After Rain')) {
    throw new RuntimeException('Lexical artwork search failed against MySQL.');
}
if (!$hasTitle(studio_search($user, 'Margit'), 'people', 'Margit Halvorsen')) {
    throw new RuntimeException('Lexical people search failed against MySQL.');
}
if (count(studio_search($user, 'sales last July')['groups']['sales'] ?? []) < 1) {
    throw new RuntimeException('Natural-language sales search failed against MySQL.');
}
if (!$hasTitle(studio_search($user, 'Gardn'), 'works', 'Garden After Rain')) {
    throw new RuntimeException('Fuzzy artwork search failed against MySQL.');
}

// A plain word is a true global free-text search, not an autocomplete command.
// Neither artwork title contains "acrylic"; the match exists only in the
// medium/materials field. Both works must still appear in the full result set.
$acrylic = studio_search($user, 'acrylic');
if (count($acrylic['groups']['works'] ?? []) !== 2
    || !$hasTitle($acrylic, 'works', 'Saffron Weather')
    || !$hasTitle($acrylic, 'works', 'Garden After Rain')) {
    throw new RuntimeException('Free-text field search failed to find acrylic in artwork medium/materials.');
}

// Issue #764: the whole Search, not just Go to on its own, lets a two-letter
// query reach Go to, so "A4" finds Paper size. Help still waits for three.
$a4 = studio_search($user, 'A4');
if (!$hasTitle($a4, 'places', 'Paper size') || isset($a4['groups']['help'])) {
    throw new RuntimeException('"A4" did not find Paper size through studio_search().');
}

echo "Universal Search database smoke test passed.\n";
