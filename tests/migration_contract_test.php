<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/migrations.php';

function migration_contract(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('Migration contract failed: ' . $message);
}

$root = dirname(__DIR__);
$index = (string)file_get_contents($root . '/public/studio/index.php');
$bootstrap = (string)file_get_contents($root . '/public/app/bootstrap.php');
$schema = (string)file_get_contents($root . '/public/app/schema.php');
$platform = (string)file_get_contents($root . '/public/app/platform.php');
$css = (string)file_get_contents($root . '/public/assets/app.css');
$migration = (string)file_get_contents($root . '/public/app/migrations.php');
$settings = (string)file_get_contents($root . '/public/app/settings_approved.php');
$configExample = (string)file_get_contents($root . '/public/app/config.example.php');
$urlQueueModule = (string)file_get_contents($root . '/public/app/import_url_queue.php');
$journalModule = (string)file_get_contents($root . '/public/app/import_operation_journal.php');

foreach (['migration_batches','migration_rows','0014_automatic_studio_migrations','batch_token','raw_json','normalized_json','duplicate_artwork_id','result_artwork_id','undone_at'] as $token) {
    migration_contract(str_contains($schema, $token), 'database contract is missing ' . $token);
}
foreach (['Import artwork into Museum.Studio','IMPORT INTO MUSEUM.STUDIO','handle_migrations_page','render_migrations_page'] as $token) {
    migration_contract(str_contains($index . $bootstrap . $migration, $token), 'product route is missing ' . $token);
}
migration_contract(!str_contains($index, "['Move your studio'"), 'the import tool must not appear in primary navigation');
migration_contract(str_contains($settings, 'Bring your existing artwork into Museum.Studio') && str_contains($settings, "url('migrations')"), 'Settings must contain the inbound import entry point');
migration_contract(!str_contains($migration, 'Move to Museum.Studio') && !str_contains($migration, 'Use an Artlogic export') && !str_contains($migration, 'format detected'), 'customer-facing import copy exposes the old migration-away or source-brand message');
migration_contract(str_contains($platform, "'migrations' => \$write ? 'artworks.manage' : 'artworks.view'"), 'migration access must use artwork capabilities');
migration_contract(str_contains($css, '.migration-upload-panel') && str_contains($css, '.migration-table-row'), 'migration interface styles are missing');
migration_contract(str_contains($migration, "require_once __DIR__ . '/import_private_storage.php'"), 'Studio import route must load the private staging boundary');
migration_contract(!str_contains($migration, "public_path('storage/migrations"), 'new Studio import flow must not stage source media beneath the public web root');
migration_contract(str_contains($configExample, "'private_root'"), 'private import root must be explicit in deployment configuration');
migration_contract(!str_contains($migration, 'image/heic') && !str_contains($migration, '.heic'), 'Studio import UI must not advertise explicitly rejected HEIC/HEIF media');
migration_contract(str_contains($migration, 'random_bytes(32)') && str_contains($migration, "hash('sha256', \$token)"), 'Studio batch capability must use a hashed 256-bit token');
migration_contract(str_contains($migration, 'created_by_user_id=:user'), 'Studio batch lookup must bind the initiating user');
migration_contract(str_contains($migration, 'WHERE studio_id=:studio AND created_by_user_id=:user ORDER BY created_at'), 'Studio import history must bind the initiating user');
migration_contract(!str_contains($migration, "url('migrations',['batch'=>\$item['batch_token']])"), 'stored token hashes must never be rendered as browser capabilities');
migration_contract(str_contains($schema, 'batch_token CHAR(64)'), 'Studio schema must store only the SHA-256 batch-token hash');
migration_contract(!str_contains($migration, "public_path('uploads/"), 'secure import commit must not publish private-draft media under the web root');
migration_contract(str_contains($migration, 'INSERT INTO artwork_images') && str_contains($migration, 'migration_media_file') && str_contains($migration, "'private/'.\$batch['studio_id'].'/'"), 'record import must attach only verified tenant-owned private media');
migration_contract(!str_contains($migration, 'Secure import commit remains disabled'), 'reviewed imports must no longer be held at the preview-only checkpoint');
migration_contract(str_contains($migration, 'Import <?=((int)$batch[\'ready_rows\'])?> private draft'), 'reviewed imports must expose the private-draft commit action');
migration_contract(str_contains($migration, 'name="migration_action" value="commit"') && str_contains($migration, "state='committed'"), 'Studio commit control must be backed by a terminal operation journal transition');
migration_contract(str_contains($migration, 'museum_import_remove_private_batch'), 'Studio import cleanup must use the confined private cleanup boundary');
migration_contract(str_contains($migration, "require_once __DIR__ . '/import_url_queue.php'"), 'Studio import route must load the sole-copy URL queue boundary');
migration_contract(str_contains($configExample, "'url_queue_key_hex'"), 'Studio configuration must declare a separate URL-queue AEAD key');
foreach (['0020_secure_import_url_queue', 'migration_url_queue', 'opaque_reference', 'lease_token_hash', 'ciphertext', 'auth_tag', 'aad_hash', 'url_sha256', 'preview_fingerprint', 'matrix_row_id', 'created_by_user_id'] as $token) {
    migration_contract(str_contains($schema, $token), 'secure URL queue schema is missing ' . $token);
}
migration_contract(str_contains($schema, 'fk_migration_url_membership') && str_contains($schema, 'studio_memberships(studio_id, user_id)'), 'URL queue ownership must be enforced by a composite tenant/user membership foreign key');
migration_contract(str_contains($schema, 'uq_migration_batch_queue_binding') && str_contains($schema, 'fk_migration_url_batch_binding') && str_contains($schema, 'FOREIGN KEY (studio_id, batch_id, created_by_user_id, product_scope, matrix_row_id, preview_fingerprint)'), 'Studio queue must bind user, product, exact matrix row, and fingerprint to its owning batch');
migration_contract(str_contains($schema, "chk_migration_batch_product CHECK (product_scope = 'studio')") && str_contains($schema, "chk_migration_url_product CHECK (product_scope = 'studio')"), 'Studio database must reject Gallery-scoped batches and queue records');
migration_contract(!str_contains($schema, 'url_plaintext'), 'secure URL queue schema must never persist plaintext URLs');
foreach (['0021_secure_import_operation_journal', 'migration_media', 'migration_row_media', 'migration_operation_journal', 'migration_cleanup_intents', 'idempotency_key_hash', 'request_fingerprint', 'raw_values_expires_at', 'outcome_expires_at'] as $token) {
    migration_contract(str_contains($schema, $token), 'secure operation journal schema is missing ' . $token);
}
migration_contract(str_contains($schema, "chk_migration_journal_product CHECK (product_scope = 'studio')") && str_contains($schema, 'fk_migration_journal_batch_binding'), 'Studio operation journal must be exact-product and exact-batch bound');
migration_contract(str_contains($journalModule, "'statement_lock_wait_seconds' => 5") && str_contains($journalModule, "'transaction_seconds' => 60") && str_contains($journalModule, "'media_preparation_seconds' => 1800"), 'Studio operation journal must pin approved lock and preparation deadlines');
migration_contract(str_contains($urlQueueModule, 'aes-256-gcm') && str_contains($urlQueueModule, "random_bytes(32)"), 'URL queue must use AEAD and 256-bit opaque capabilities');
migration_contract(str_contains($migration, 'migration_media_enqueue') && !str_contains($migration, 'museum_import_fetch_https') && str_contains($migration, 'migration_media_prepare'), 'Studio must encrypt source URLs and prepare selected images through its bounded private worker');
migration_contract(str_contains($migration, 'migration_url_queue_key') && str_contains($migration, "imports.url_queue_key_hex"), 'Studio remote URL persistence must fail closed without its separate AEAD key');
migration_contract(str_contains($migration, "config('app_key'") && str_contains($migration, 'URL-queue key must be separate'), 'Studio URL-queue AEAD key must be cryptographically separate from the application key');
migration_contract(str_contains($migration, "require_once __DIR__ . '/import_provider_contract.php'"), 'Studio import route must load the exact provider contract');
migration_contract(str_contains($migration, "name=\"matrix_row_id\"") && str_contains($migration, 'museum_import_provider_catalog()'), 'Studio upload UI must require an explicit matrix-row source choice');
migration_contract(str_contains($migration, "museum_import_provider((string)(\$_POST['matrix_row_id'] ?? ''))"), 'Studio upload must validate the confirmed matrix-row ID before parsing');
migration_contract(!str_contains($migration, '$source = migration_detect_source($headers)') && !str_contains($migration, "if (\$source === 'wix')"), 'Studio must never auto-activate a pending provider strategy from Generic headers');
migration_contract(str_contains($migration, "?'Native profile':'Guided mapping'") && str_contains($migration, 'All listed formats can be imported.'), 'Studio source chooser must distinguish native profiles from guided mapping');
migration_contract(!str_contains($migration, "['batch_token'=>\$token"), 'Studio audit events must never record the raw batch capability');
migration_contract(str_contains($migration, 'Official export instructions') && str_contains($migration, "h((string)\$row['help_url'])") && str_contains($migration, 'rel="noopener noreferrer nofollow"'), 'Studio source chooser must link each source to maintained official export instructions without trusting provider HTML');

$mapping = migration_suggest_mapping(['Stock number','Title','Year','Medium','Dimensions','Retail price','Retail currency','Images','Commentary or description']);
migration_contract($mapping['inventory_id'] === 'Stock number', 'Artlogic stock number was not recognized');
migration_contract($mapping['images'] === 'Images', 'Artlogic image filename column was not recognized');
migration_contract(migration_detect_source(['Stock number','Title','Commentary or description']) === 'artlogic', 'Artlogic export was not detected');
migration_contract(migration_detect_source(['fieldType','handleId','name']) === 'wix', 'Wix export was not detected');
$wixRows = migration_prepare_wix_rows(['fieldType','handleId','name','productImageUrl'], [
    ['row_number'=>2,'values'=>['fieldType'=>'PRODUCT','handleId'=>'blue-work','name'=>'Blue work','productImageUrl'=>'']],
    ['row_number'=>3,'values'=>['fieldType'=>'VARIANT','handleId'=>'blue-work','name'=>'','productImageUrl'=>'']],
    ['row_number'=>4,'values'=>['fieldType'=>'MEDIA','handleId'=>'blue-work','name'=>'','productImageUrl'=>'https://example.test/blue.jpg']],
]);
migration_contract(count($wixRows) === 1 && str_contains($wixRows[0]['values']['productImageUrl'], 'blue.jpg'), 'Wix PRODUCT/MEDIA rows were not joined or variants were imported as artworks');
migration_contract(str_contains($migration, 'Museum.Studio-artwork-import-template.csv') && str_contains($migration, 'filename="Museum.Studio-import-') && !str_contains($migration, 'filename="museum-') && str_contains($migration, 'Download row report'), 'template or row report download is missing or still uses the old Museum name');

$csv = tempnam(sys_get_temp_dir(), 'studio-migration-csv-');
if ($csv === false) throw new RuntimeException('Could not create CSV fixture.');
file_put_contents($csv, "Stock number;Title;Commentary or description\r\nA-1;\"Blue, Red\";\"Line one\r\nLine two\"\r\n");
$csvRows = migration_read_csv($csv);
@unlink($csv);
migration_contract($csvRows[0][0] === 'Stock number' && $csvRows[1][1] === 'Blue, Red', 'semicolon CSV or quoted comma parsing failed');
migration_contract(str_contains($csvRows[1][2], 'Line two'), 'quoted line break parsing failed');

$wideCsv = tempnam(sys_get_temp_dir(), 'studio-wide-import-');
if ($wideCsv === false) throw new RuntimeException('Could not create wide CSV fixture.');
file_put_contents($wideCsv, implode(',', array_fill(0, 257, 'Column')) . "\n");
$wideCsvRejected = false;
try {
    migration_read_csv($wideCsv);
} catch (InvalidArgumentException $exception) {
    $wideCsvRejected = str_contains($exception->getMessage(), '256 columns');
} finally {
    @unlink($wideCsv);
}
migration_contract($wideCsvRejected, 'Studio migration route bypassed the bounded 256-column CSV reader');

$dims = migration_dimensions('100 × 80 × 4 cm');
migration_contract($dims['height'] === '100.00' && $dims['width'] === '80.00' && $dims['depth'] === '4.00' && $dims['unit'] === 'cm', 'combined dimensions were not normalized');
migration_contract(migration_money('DKK 12.500,00') === 1250000, 'European price format was not normalized');
migration_contract(migration_availability('On hold') === 'reserved' && migration_availability('Not for sale') === 'not_for_sale', 'availability aliases were not normalized');
migration_contract(migration_safe_csv_cell("\t=SUM(A1)") === "'\t=SUM(A1)", 'control-prefixed CSV formulas were not neutralized');
migration_contract(migration_safe_csv_cell("\u{2003}\u{FF0B}1") === "'\u{2003}\u{FF0B}1", 'Unicode-space/full-width CSV formulas were not neutralized');
$migrationSource=(string)file_get_contents(dirname(__DIR__).'/public/app/migrations.php');
migration_contract(str_contains($migrationSource,"product_scope='studio' AND batch_token=:token"),'Studio batch lookup is not exact-product bound');

if (class_exists('ZipArchive')) {
    $xlsx = tempnam(sys_get_temp_dir(), 'studio-migration-xlsx-');
    if ($xlsx === false) throw new RuntimeException('Could not create XLSX fixture.');
    $zip = new ZipArchive();
    $zip->open($xlsx, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Title</t></si><si><t>Year</t></si><si><t>Test work</t></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row><row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>2026</v></c></row></sheetData></worksheet>');
    $zip->close();
    $xlsxRows = migration_read_xlsx($xlsx);
    @unlink($xlsx);
    migration_contract($xlsxRows === [['Title','Year'],['Test work','2026']], 'Office Open XML first-sheet parsing failed');

    migration_contract(portable_xlsx_cell_index('C7') === 2, 'bounded XLSX parser did not resolve a normal column');
    $farColumnRejected = false;
    try {
        portable_xlsx_cell_index('XFD1');
    } catch (InvalidArgumentException) {
        $farColumnRejected = true;
    }
    migration_contract($farColumnRejected, 'bounded XLSX parser accepted an attacker-controlled far column');
    migration_contract(portable_xlsx_materialize_row([0 => 'one', 2 => 'three']) === ['one', '', 'three'], 'bounded XLSX parser changed a valid sparse row');

    $hostileXlsx = static function (string $sheetXml, ?string $sharedXml = null): string {
        $path = tempnam(sys_get_temp_dir(), 'studio-hostile-xlsx-');
        if ($path === false) throw new RuntimeException('Could not create hostile XLSX fixture.');
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $archive->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        if ($sharedXml !== null) $archive->addFromString('xl/sharedStrings.xml', $sharedXml);
        $archive->close();
        return $path;
    };
    $mustRejectWorkbook = static function (string $path, string $label): void {
        $rejected = false;
        try {
            migration_read_xlsx($path);
        } catch (InvalidArgumentException) {
            $rejected = true;
        } finally {
            @unlink($path);
        }
        migration_contract($rejected, $label);
    };
    $mustRejectWorkbook($hostileXlsx('<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="XFD1" t="inlineStr"><is><t>far</t></is></c></row></sheetData></worksheet>'), 'XLSX reader accepted a far-column workbook');
    $mustRejectWorkbook($hostileXlsx('<?xml version="1.0"?><!DOCTYPE worksheet [<!ENTITY x "boom">]><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>&x;</t></is></c></row></sheetData></worksheet>'), 'XLSX reader accepted a DTD/entity workbook');
    $mustRejectWorkbook($hostileXlsx('<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>1</v></c>'), 'XLSX reader accepted malformed worksheet XML');
    $tooManyRows = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    for ($rowNumber = 1; $rowNumber <= 5002; $rowNumber++) $tooManyRows .= '<row r="' . $rowNumber . '"><c r="A' . $rowNumber . '"><v>1</v></c></row>';
    $tooManyRows .= '</sheetData></worksheet>';
    $mustRejectWorkbook($hostileXlsx($tooManyRows), 'XLSX reader accepted more than 5,001 physical rows');
    $oversizedShared = '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>' . str_repeat('a', 262145) . '</t></si></sst>';
    $mustRejectWorkbook($hostileXlsx('<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>', $oversizedShared), 'XLSX reader accepted an oversized shared string');
}

$missingStagedImage = tempnam(sys_get_temp_dir(), 'studio-missing-staged-image-');
if ($missingStagedImage === false) throw new RuntimeException('Could not create missing-image fixture.');
@unlink($missingStagedImage);
$missingImageRejected = false;
try {
    migration_require_staged_image($missingStagedImage);
} catch (RuntimeException) {
    $missingImageRejected = true;
}
migration_contract($missingImageRejected, 'Studio import did not fail closed when a staged image disappeared');

echo "Automatic studio migration contract test passed.\n";

// Availability must not turn unsold inventory into a completed sale.
foreach (['Unsold'=>'not_set',' UNSOLD '=>'not_set','Unsold available'=>'available','Sold'=>'sold','SOLD OUT'=>'sold','Reserved'=>'reserved','On hold'=>'reserved','Not for sale'=>'not_for_sale','Not available'=>'not_for_sale','Available'=>'available','In stock'=>'available','Archived'=>'not_set','true'=>'not_set','5'=>'not_set'] as $status=>$expected) {
    migration_contract(migration_availability((string)$status)===$expected, 'availability preserves intent: '.(string)$status);
}

$shopifyHeaders=['Handle','Title','Variant SKU','Variant Price','Body (HTML)','Image Src'];
$shopifyMap=migration_suggest_mapping($shopifyHeaders,'SH-CSV-2026-09-PRODUCT');
migration_contract($shopifyMap['price']==='Variant Price' && $shopifyMap['description']==='Body (HTML)' && $shopifyMap['images']==='Image Src', 'selected Shopify aliases reach actual runtime mapping');
migration_contract($shopifyMap['inventory_id']==='Variant SKU', 'existing generic matches retain priority');
migration_contract(migration_suggest_mapping(['Piece Name'],'AA-CSV-2026-09-ARTWORK')['title']==='Piece Name', 'selected Artwork Archive title reaches runtime mapping');
migration_contract(migration_suggest_mapping($shopifyHeaders)['price']==='', 'generic mapping does not assume a provider');
migration_contract(array_keys($shopifyMap)===array_keys(migration_fields()), 'provider aliases do not expand supported fields');
