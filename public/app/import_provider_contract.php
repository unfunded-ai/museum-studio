<?php
declare(strict_types=1);

/**
 * First-party import format catalog. Provider data never supplies executable behavior.
 *
 * @return array<string,array<string,mixed>>
 */
function museum_import_provider_catalog(): array
{
    $pending = static function (
        string $matrixRowId,
        string $providerId,
        string $formatLabel,
        string $extension
    ): array {
        return [
            'matrix_row_id' => $matrixRowId,
            'provider_id' => $providerId,
            'format_label' => str_replace(' (evidence pending)', '', $formatLabel),
            'extensions' => [$extension],
            'evidence_state' => 'pending',
            'support_mode' => 'guided_mapping',
            'selectable' => true,
        ];
    };
    $verified = static function (
        string $matrixRowId,
        string $providerId,
        string $formatLabel,
        string $extension,
        string $evidenceKind
    ): array {
        return [
            'matrix_row_id' => $matrixRowId,
            'provider_id' => $providerId,
            'format_label' => $formatLabel,
            'extensions' => [$extension],
            'evidence_state' => 'verified',
            'evidence_kind' => $evidenceKind,
            'support_mode' => 'native',
            'selectable' => true,
        ];
    };

    $rows = [
        $verified('AA-CSV-2026-09-ARTWORK', 'artwork_archive', 'Artwork Archive artwork CSV mapping profile (2026-09)', 'csv', 'official_field_model_derived'),
        $verified('AL-XLSX-2026-09-WORK', 'artlogic', 'Artlogic configurable artwork Excel mapping (2026-09)', 'xlsx', 'official_fixture'),
        $verified('AL-CSV-2026-09-WORK', 'artlogic', 'Artlogic configurable artwork CSV mapping (2026-09)', 'csv', 'official_schema_derived'),
        $pending('AB-LEGACY-CSV-PENDING', 'artbase_legacy', 'ArtBase migration CSV (evidence pending)', 'csv'),
        $pending('AB-LEGACY-XLSX-PENDING', 'artbase_legacy', 'ArtBase migration XLSX (evidence pending)', 'xlsx'),
        $pending('GM-LEGACY-CSV-PENDING', 'gallerymanager_legacy', 'galleryManager migration CSV (evidence pending)', 'csv'),
        $pending('GM-LEGACY-XLSX-PENDING', 'gallerymanager_legacy', 'galleryManager migration XLSX (evidence pending)', 'xlsx'),
        $pending('EE-LEGACY-CSV-PENDING', 'exhibite_legacy', 'Exhibit-E migration CSV (evidence pending)', 'csv'),
        $pending('EE-LEGACY-XLSX-PENDING', 'exhibite_legacy', 'Exhibit-E migration XLSX (evidence pending)', 'xlsx'),
        $verified('AC-CSV-2026-09-INVENTORY', 'artcloud', 'ArtCloud inventory CSV mapping profile (2026-09)', 'csv', 'official_schema_derived'),
        $verified('AG-CSV-2026-09-INVENTORY', 'art_galleria', 'Art Galleria inventory CSV mapping profile (2026-09)', 'csv', 'official_mapping_profile'),
        $pending('AS-WORKS-CSV', 'artsystems', 'Artsystems Works CSV (evidence pending)', 'csv'),
        $pending('A5-WORKS-CSV', 'a5', 'A5 Works CSV (evidence pending)', 'csv'),
        $verified('AR-CSV-2026-09-OBJECT', 'artbinder', 'ArtBinder selectable-field object CSV mapping profile (2026-09)', 'csv', 'official_mapping_profile'),
        $pending('MM-INVENTORY-CSV-PENDING', 'masterpiece_manager', 'Masterpiece Manager inventory CSV (evidence pending)', 'csv'),
        $pending('MM-INVENTORY-XLSX-PENDING', 'masterpiece_manager', 'Masterpiece Manager inventory XLSX (evidence pending)', 'xlsx'),
        $verified('ARN-CSV-2026-09-INVENTORY', 'arternal', 'ARTERNAL migration inventory CSV (2026-09)', 'csv', 'official_schema_derived'),
        $pending('CI-TABLE-CSV-2026-09', 'catalogit', 'CatalogIt table CSV (2026-09)', 'csv'),
        $pending('CI-TABLE-XLSX-2026-09', 'catalogit', 'CatalogIt table XLSX (2026-09)', 'xlsx'),
        $pending('GYST-CSV-FILEMAKER', 'gyst', 'GYST FileMaker artwork CSV (evidence pending)', 'csv'),
        $pending('GYST-XLSX-FILEMAKER', 'gyst', 'GYST FileMaker artwork XLSX (evidence pending)', 'xlsx'),
        $pending('AM-ARTIST-CSV-PENDING', 'artmoi', 'ArtMoi artist inventory CSV (evidence pending)', 'csv'),
        $pending('AM-ARTIST-XLSX-PENDING', 'artmoi', 'ArtMoi artist inventory XLSX (evidence pending)', 'xlsx'),
        $pending('AM-COLLECTOR-CSV-PENDING', 'artmoi', 'ArtMoi collector inventory CSV (evidence pending)', 'csv'),
        $pending('AM-COLLECTOR-XLSX-PENDING', 'artmoi', 'ArtMoi collector inventory XLSX (evidence pending)', 'xlsx'),
        $pending('AM-GALLERY-CSV-PENDING', 'artmoi', 'ArtMoi gallery inventory CSV (evidence pending)', 'csv'),
        $pending('AM-GALLERY-XLSX-PENDING', 'artmoi', 'ArtMoi gallery inventory XLSX (evidence pending)', 'xlsx'),
        $pending('SA-CSV-2026-09-ARTWORK', 'scan_art', 'scan.art artwork CSV (2026-09)', 'csv'),
        $verified('WIX-CSV-2026-09-PRODUCT', 'wix', 'Wix Stores product CSV (2026-09)', 'csv', 'official_schema_derived'),
        $verified('SQ-CSV-2026-09-PRODUCT', 'squarespace', 'Squarespace Commerce product CSV (official fixture)', 'csv', 'official_fixture'),
        $verified('SH-CSV-2026-09-PRODUCT', 'shopify', 'Shopify product CSV (official fixture)', 'csv', 'official_fixture'),
        $verified('WC-CSV-2026-09-PRODUCT', 'woocommerce', 'WooCommerce built-in product CSV (official fixture)', 'csv', 'official_fixture'),
        [
            'matrix_row_id' => 'GENERIC-CSV-XLSX',
            'provider_id' => 'generic',
            'format_label' => 'Generic heading-row CSV or XLSX',
            'extensions' => ['csv', 'xlsx'],
            'evidence_state' => 'verified',
            'selectable' => true,
        ],
    ];

    $helpUrls = [
        'artwork_archive' => 'https://help.artworkarchive.com/en/articles/801842-exporting-your-data-from-artwork-archive',
        'artlogic' => 'https://support.artlogic.net/hc/en-gb/articles/360020534099-How-to-export-artwork-details-images-and-image-filenames-to-excel',
        'artbase_legacy' => 'https://www.artlogic.net/',
        'gallerymanager_legacy' => 'https://www.artlogic.net/',
        'exhibite_legacy' => 'https://www.artlogic.net/',
        'artcloud' => 'https://help.artcloud.com/knowledge/how-to-export-csvs-of-contact-inventory-and-invoice-records',
        'art_galleria' => 'https://help.artgalleria.com/en/articles/7051750-migrating-your-inventory-to-art-galleria',
        'artsystems' => 'https://support.artsystems.com/support/tutorial/',
        'a5' => 'https://support.artsystems.com/support/tutorial/',
        'artbinder' => 'https://support.artbinder.com/hc/en-us/articles/360019862091-How-can-I-export-my-inventory-into-a-csv-or-xls-file',
        'masterpiece_manager' => 'https://www.masterpiecemanager.com/',
        'arternal' => 'https://support.arternal.com/en/articles/9787546-data-migration-inventory',
        'catalogit' => 'https://support.catalogit.app/en_US/basic-features/printing-your-entries',
        'gyst' => 'https://www.gyst-ink.com/',
        'artmoi' => 'https://artmoi.com/',
        'scan_art' => 'https://scan.art/',
        'wix' => 'https://support.wix.com/en/article/wix-stores-exporting-and-importing-your-products',
        'squarespace' => 'https://support.squarespace.com/hc/en-us/articles/360000694948-Exporting-products-to-a-csv',
        'shopify' => 'https://help.shopify.com/en/manual/products/import-export/export-products',
        'woocommerce' => 'https://woocommerce.com/document/product-csv-importer-exporter/',
        'generic' => 'https://museum.studio/',
    ];

    $catalog = [];
    foreach ($rows as $row) {
        $providerId = $row['provider_id'];
        $row['help_url'] = $helpUrls[$providerId];
        $row['retrieved_on'] = '2026-09-01';
        $row['parser_profile'] = match ($providerId) {
            'wix', 'squarespace', 'shopify', 'woocommerce' => 'grouped',
            default => 'ordinary',
        };
        $row['required_headers'] = match ($providerId) {
            'wix' => ['handle', 'fieldtype', 'name'],
            'squarespace' => ['product type [non editable]', 'product url', 'title'],
            'shopify' => ['handle', 'title', 'variant sku', 'image src'],
            'woocommerce' => ['type', 'sku', 'name', 'images'],
            'arternal' => ['artist', 'title', 'imgurl'],
            default => [],
        };
        $commonAliases = [
                'inventory_number' => ['stock number', 'inventory number', 'reference number', 'sku'],
                'title' => ['title', 'artwork title', 'name'],
                'price' => ['price', 'list price', 'retail price'],
                'currency' => ['currency', 'currency code'],
                'year' => ['year', 'creation year'],
                'medium' => ['medium', 'materials'],
                'dimensions' => ['dimensions', 'size'],
                'description' => ['description', 'public description'],
                'availability' => ['availability', 'status'],
                'image_references' => ['images', 'image', 'image filename', 'image filenames'],
        ];
        $row['aliases'] = match ($providerId) {
            'generic' => $commonAliases,
            'artlogic' => array_replace($commonAliases, [
                'inventory_number' => ['stock number', 'artist reference number', 'sku'],
                'medium' => ['medium', 'materials'],
                'description' => ['commentary or description', 'description for website', 'additional information'],
                'currency' => ['retail currency', 'currency'],
                'price' => ['retail price', 'selling price'],
                'image_references' => ['images'],
            ]),
            'artwork_archive' => array_replace($commonAliases, [
                'title' => ['piece name', 'title'],
                'year' => ['creation date', 'year'],
                'image_references' => ['image url', 'image urls'],
            ]),
            'artcloud' => array_replace($commonAliases, [
                'year' => ['create date', 'year'],
                'description' => ['notes', 'description'],
                'availability' => ['active', 'status'],
            ]),
            'art_galleria' => array_replace($commonAliases, [
                'inventory_number' => ['artwork inventory id', 'inventory number'],
                'title' => ['artwork title', 'title'],
                'image_references' => ['image files', 'image url'],
            ]),
            'artbinder' => $commonAliases,
            'arternal' => array_replace($commonAliases, [
                'inventory_number' => ['id'],
                'availability' => ['availability status'],
                'image_references' => ['imgurl'],
            ]),
            'wix' => array_replace($commonAliases, [
                'inventory_number' => ['sku', 'handle'],
                'title' => ['name'],
                'description' => ['plain description'],
                'availability' => ['inventory', 'visible'],
                'image_references' => ['media'],
            ]),
            'squarespace' => array_replace($commonAliases, [
                'inventory_number' => ['sku', 'product id [non editable]'],
                'description' => ['description'],
                'price' => ['price', 'sale price'],
                'availability' => ['stock', 'visible'],
                'image_references' => ['hosted image urls'],
            ]),
            'shopify' => array_replace($commonAliases, [
                'inventory_number' => ['variant sku', 'handle'],
                'description' => ['body (html)', 'body html'],
                'price' => ['variant price'],
                'availability' => ['variant inventory qty', 'status', 'published'],
                'image_references' => ['image src', 'variant image'],
            ]),
            'woocommerce' => array_replace($commonAliases, [
                'inventory_number' => ['sku'],
                'title' => ['name'],
                'description' => ['description', 'short description'],
                'price' => ['regular price', 'sale price'],
                'availability' => ['in stock?', 'published'],
                'image_references' => ['images'],
            ]),
            default => $commonAliases,
        };
        $row['row_strategy'] = match ($providerId) {
            'wix' => 'wix_product_media',
            'squarespace' => 'squarespace_product_variant',
            'shopify' => 'shopify_handle_rows',
            'woocommerce' => 'woocommerce_parent_variations',
            'arternal' => 'arternal_image_urls',
            default => 'one_row',
        };
        $catalog[$row['matrix_row_id']] = $row;
    }

    return $catalog;
}

/** @return array<string,mixed> */
function museum_import_provider(string $matrixRowId): array
{
    $row = museum_import_provider_catalog()[$matrixRowId] ?? null;
    if (!is_array($row)
        || ($row['selectable'] ?? false) !== true
        || !(($row['evidence_state'] ?? '') === 'verified'
            || (($row['evidence_state'] ?? '') === 'pending'
                && ($row['support_mode'] ?? '') === 'guided_mapping'))) {
        throw new RuntimeException('Import format is not supported.');
    }
    if (($row['support_mode'] ?? '') === 'guided_mapping'
        && (($row['row_strategy'] ?? '') !== 'one_row'
            || ($row['parser_profile'] ?? '') !== 'ordinary'
            || ($row['required_headers'] ?? []) !== [])) {
        throw new RuntimeException('Guided import format attempted to activate a native parser strategy.');
    }

    return $row;
}

function museum_import_header_key(string $header): string
{
    $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
    $header = trim($header);
    $header = preg_replace('/[\s_-]+/u', ' ', $header) ?? $header;
    return strtolower($header);
}

/**
 * @param list<string> $headers
 * @return array{status:string,candidates:list<string>,reason:string,selectable:bool}
 */
function museum_import_detect_provider(array $headers): array
{
    $keys = array_map(static fn (string $header): string => museum_import_header_key($header), $headers);
    if (count(array_unique($keys)) !== count($keys)) {
        return ['status' => 'ambiguous', 'candidates' => [], 'reason' => 'duplicate_headers', 'selectable' => false];
    }

    $present = array_fill_keys($keys, true);
    $candidates = [];
    $catalog = museum_import_provider_catalog();
    foreach ($catalog as $matrixRowId => $row) {
        $required = $row['required_headers'];
        if ($matrixRowId === 'GENERIC-CSV-XLSX' || $required === []) {
            continue;
        }
        foreach ($required as $requiredHeader) {
            if (!isset($present[$requiredHeader])) {
                continue 2;
            }
        }
        $candidates[] = $matrixRowId;
    }

    sort($candidates);
    if ($candidates === []) {
        return ['status' => 'unknown', 'candidates' => [], 'reason' => 'no_signature', 'selectable' => false];
    }
    if (count($candidates) > 1) {
        return ['status' => 'ambiguous', 'candidates' => $candidates, 'reason' => 'multiple_signatures', 'selectable' => false];
    }

    $matched = $catalog[$candidates[0]];
    return [
        'status' => 'matched',
        'candidates' => $candidates,
        'reason' => 'signature',
        'selectable' => ($matched['selectable'] ?? false) === true,
    ];
}

/**
 * @param list<string> $headers
 * @return array{mapping:array<string,string>,collisions:list<string>,unmapped_headers:list<string>}
 */
function museum_import_suggest_mapping(string $matrixRowId, array $headers): array
{
    $provider = museum_import_provider($matrixRowId);
    $byKey = [];
    $collisions = [];
    foreach ($headers as $header) {
        $key = museum_import_header_key($header);
        if (isset($byKey[$key])) {
            $collisions[$key] = true;
            continue;
        }
        $byKey[$key] = $header;
    }
    if ($collisions !== []) {
        $collisionKeys = array_keys($collisions);
        sort($collisionKeys);
        return ['mapping' => [], 'collisions' => $collisionKeys, 'unmapped_headers' => $headers];
    }

    $mapping = [];
    $usedHeaders = [];
    foreach ($provider['aliases'] as $field => $aliases) {
        foreach ($aliases as $alias) {
            if (!isset($byKey[$alias])) {
                continue;
            }
            $mapping[$field] = $byKey[$alias];
            $usedHeaders[$byKey[$alias]] = true;
            break;
        }
    }

    $unmapped = [];
    foreach ($headers as $header) {
        if (!isset($usedHeaders[$header])) {
            $unmapped[] = $header;
        }
    }

    return ['mapping' => $mapping, 'collisions' => [], 'unmapped_headers' => $unmapped];
}

/**
 * @param list<string> $headers
 * @param list<list<string>> $records
 * @return list<list<string>>
 */
function museum_import_transform_rows(string $matrixRowId, array $headers, array $records): array
{
    $provider = museum_import_provider($matrixRowId);
    return match ($provider['row_strategy']) {
        'one_row' => array_values($records),
        'wix_product_media' => museum_import_transform_wix($headers, $records),
        'squarespace_product_variant' => museum_import_transform_squarespace($headers, $records),
        'shopify_handle_rows' => museum_import_transform_shopify($headers, $records),
        'woocommerce_parent_variations' => museum_import_transform_woocommerce($headers, $records),
        'arternal_image_urls' => museum_import_transform_arternal($headers, $records),
        default => throw new RuntimeException('Import row strategy is not supported.'),
    };
}

/** @param list<string> $headers @return array<string,int> */
function museum_import_header_indexes(array $headers): array
{
    $indexes = [];
    foreach ($headers as $index => $header) {
        $key = museum_import_header_key($header);
        if ($key !== '' && !isset($indexes[$key])) {
            $indexes[$key] = $index;
        }
    }
    return $indexes;
}

/** @param list<list<string>> $records @return list<list<string>> */
function museum_import_transform_wix(array $headers, array $records): array
{
    $indexes = museum_import_header_indexes($headers);
    $handleIndex = $indexes['handle'] ?? $indexes['handleid'] ?? $indexes['handle id'] ?? null;
    $typeIndex = $indexes['fieldtype'] ?? $indexes['field type'] ?? null;
    $mediaIndex = $indexes['media'] ?? $indexes['product image url'] ?? null;
    if (!is_int($handleIndex) || !is_int($typeIndex)) {
        throw new InvalidArgumentException('Wix CSV is missing its handle or fieldType column.');
    }
    $products = [];
    $media = [];
    foreach ($records as $record) {
        $handle = trim((string) ($record[$handleIndex] ?? ''));
        $type = strtoupper(trim((string) ($record[$typeIndex] ?? '')));
        if ($handle === '') {
            continue;
        }
        if ($type === 'PRODUCT') {
            $products[$handle] = array_pad($record, count($headers), '');
        } elseif ($type === 'MEDIA' && is_int($mediaIndex)) {
            $value = trim((string) ($record[$mediaIndex] ?? ''));
            if ($value !== '') {
                $media[$handle][] = $value;
            }
        }
    }
    foreach ($products as $handle => &$product) {
        if (is_int($mediaIndex) && isset($media[$handle])) {
            $existing = trim((string) ($product[$mediaIndex] ?? ''));
            $values = $existing === '' ? $media[$handle] : array_merge([$existing], $media[$handle]);
            $product[$mediaIndex] = implode(';', $values);
        }
    }
    unset($product);
    return array_values($products);
}

/** @param list<list<string>> $records @return list<list<string>> */
function museum_import_transform_squarespace(array $headers, array $records): array
{
    $indexes = museum_import_header_indexes($headers);
    $titleIndex = $indexes['title'] ?? null;
    if (!is_int($titleIndex)) {
        throw new InvalidArgumentException('Squarespace CSV is missing its Title column.');
    }
    $products = [];
    foreach ($records as $record) {
        $row = array_pad($record, count($headers), '');
        if (trim((string) ($row[$titleIndex] ?? '')) !== '') {
            $products[] = $row;
        }
    }
    return $products;
}

/** @param list<list<string>> $records @return list<list<string>> */
function museum_import_transform_arternal(array $headers, array $records): array
{
    $indexes = museum_import_header_indexes($headers);
    $primaryIndex = $indexes['imgurl'] ?? null;
    $alternateIndex = $indexes['alternateviewurl'] ?? null;
    if (!is_int($primaryIndex)) {
        throw new InvalidArgumentException('ARTERNAL CSV is missing its imgurl column.');
    }
    $output = [];
    foreach ($records as $record) {
        $row = array_pad($record, count($headers), '');
        $images = [];
        foreach ([$primaryIndex, $alternateIndex] as $index) {
            if (!is_int($index)) {
                continue;
            }
            foreach (explode(';', (string) ($row[$index] ?? '')) as $value) {
                $value = trim($value);
                if ($value !== '') {
                    $images[] = $value;
                }
            }
        }
        $row[$primaryIndex] = implode(';', array_values(array_unique($images)));
        $output[] = $row;
    }
    return $output;
}

/** @param list<list<string>> $records @return list<list<string>> */
function museum_import_transform_shopify(array $headers, array $records): array
{
    $indexes = museum_import_header_indexes($headers);
    $handleIndex = $indexes['handle'] ?? $indexes['url handle'] ?? null;
    $titleIndex = $indexes['title'] ?? null;
    $imageIndex = $indexes['image src'] ?? $indexes['image url'] ?? null;
    if (!is_int($handleIndex) || !is_int($titleIndex)) {
        throw new InvalidArgumentException('Shopify CSV is missing its handle or title column.');
    }
    $products = [];
    $images = [];
    foreach ($records as $record) {
        $handle = trim((string) ($record[$handleIndex] ?? ''));
        if ($handle === '') {
            continue;
        }
        $row = array_pad($record, count($headers), '');
        if (!isset($products[$handle]) || trim((string) ($row[$titleIndex] ?? '')) !== '') {
            $products[$handle] = $row;
        }
        if (is_int($imageIndex)) {
            $image = trim((string) ($row[$imageIndex] ?? ''));
            if ($image !== '') {
                $images[$handle][] = $image;
            }
        }
    }
    foreach ($products as $handle => &$product) {
        if (is_int($imageIndex) && isset($images[$handle])) {
            $product[$imageIndex] = implode(';', array_values(array_unique($images[$handle])));
        }
    }
    unset($product);
    return array_values($products);
}

/** @param list<list<string>> $records @return list<list<string>> */
function museum_import_transform_woocommerce(array $headers, array $records): array
{
    $indexes = museum_import_header_indexes($headers);
    $typeIndex = $indexes['type'] ?? null;
    $nameIndex = $indexes['name'] ?? null;
    if (!is_int($typeIndex) || !is_int($nameIndex)) {
        throw new InvalidArgumentException('WooCommerce CSV is missing its Type or Name column.');
    }
    $products = [];
    foreach ($records as $record) {
        $type = strtolower(trim((string) ($record[$typeIndex] ?? '')));
        if ($type === 'variation') {
            continue;
        }
        $row = array_pad($record, count($headers), '');
        if (trim((string) ($row[$nameIndex] ?? '')) !== '') {
            $products[] = $row;
        }
    }
    return $products;
}
