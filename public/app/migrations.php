<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/private_data.php';
require_once __DIR__ . '/portable_export_contract.php';
require_once __DIR__ . '/import_provider_contract.php';
require_once __DIR__ . '/import_spreadsheet.php';
require_once __DIR__ . '/import_private_storage.php';
require_once __DIR__ . '/import_url_queue.php';
require_once __DIR__ . '/import_operation_journal.php';
require_once __DIR__ . '/import_media_runtime.php';

const STUDIO_MIGRATION_MAX_ROWS = 5000;
const STUDIO_MIGRATION_MAX_SHEET_BYTES = 15728640;

function migration_text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
}

function migration_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function migration_fields(): array
{
    return [
        'inventory_id' => 'Inventory or stock number',
        'title' => 'Title',
        'category' => 'Artwork type',
        'year_created' => 'Year',
        'medium_materials' => 'Medium and materials',
        'dimensions' => 'Dimensions in one column',
        'height' => 'Height',
        'width' => 'Width',
        'depth' => 'Depth',
        'dimension_unit' => 'Dimension unit',
        'price' => 'Price',
        'currency_code' => 'Currency',
        'availability_status' => 'Availability',
        'edition_text' => 'Edition details',
        'series_text' => 'Series',
        'description' => 'Description or commentary',
        'images' => 'Image links',
    ];
}

function migration_aliases(): array
{
    return [
        'inventory_id' => ['inventory id','inventory number','inventory no','stock number','stock no','variantsku','variant sku','sku','reference number','reference no','artist reference number','handleid','handle id','handle'],
        'title' => ['title','name','product name','artwork title'],
        'category' => ['category','artwork type','type','product type'],
        'year_created' => ['year','year created','date','creation date'],
        'medium_materials' => ['medium','medium materials','medium and materials','materials','description of materials'],
        'dimensions' => ['dimensions','size','artwork dimensions'],
        'height' => ['height','height cm','height in'],
        'width' => ['width','width cm','width in'],
        'depth' => ['depth','depth cm','depth in'],
        'dimension_unit' => ['dimension unit','dimensions unit','unit','measurement unit'],
        'price' => ['price','retail price','regular price','selling price','sale price'],
        'currency_code' => ['currency','retail currency','currency code'],
        'availability_status' => ['availability','status','visible','product status'],
        'edition_text' => ['edition','edition details','edition text'],
        'series_text' => ['series','collection'],
        'description' => ['description','commentary or description','commentary','public description','body'],
        'images' => ['images','image','image filename','image filenames','media','hosted image urls','productimageurl','product image url','image url'],
    ];
}

function migration_header_key(string $value): string
{
    $value = preg_replace('/^\xEF\xBB\xBF/', '', trim($value)) ?? trim($value);
    $value = migration_text_lower($value);
    return trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? $value);
}

function migration_detect_source(array $headers): string
{
    $keys = array_map('migration_header_key', $headers);
    if (in_array('stock number', $keys, true) && in_array('commentary or description', $keys, true)) return 'artlogic';
    if (in_array('fieldtype', $keys, true) || in_array('field type', $keys, true)) return 'wix';
    if (in_array('product url', $keys, true) || in_array('variant sku', $keys, true)) return 'squarespace';
    return 'generic';
}

function migration_suggest_mapping(array $headers, ?string $matrixRowId = null): array
{
    $indexed = [];
    foreach ($headers as $header) $indexed[migration_header_key((string)$header)] = (string)$header;
    $mapping = [];
    foreach (migration_aliases() as $field => $aliases) {
        $mapping[$field] = '';
        foreach ($aliases as $alias) {
            if (isset($indexed[$alias])) {
                $mapping[$field] = $indexed[$alias];
                break;
            }
        }
    }
    if ($matrixRowId !== null) {
        // Fill only unmatched choices using the selected profile's existing aliases.
        // Keep the visible mapping editable and never introduce new import fields.
        $providerMapping = museum_import_suggest_mapping($matrixRowId, $headers)['mapping'];
        $fields = ['inventory_number'=>'inventory_id', 'title'=>'title', 'price'=>'price',
            'currency'=>'currency_code', 'year'=>'year_created', 'medium'=>'medium_materials',
            'dimensions'=>'dimensions', 'description'=>'description',
            'availability'=>'availability_status', 'image_references'=>'images'];
        foreach ($fields as $sourceField => $field) {
            if ($mapping[$field] === '' && isset($providerMapping[$sourceField])) {
                $mapping[$field] = $providerMapping[$sourceField];
            }
        }
    }
    return $mapping;
}

function migration_read_spreadsheet(array $file, string $matrixRowId): array
{
    $provider = museum_import_provider($matrixRowId);
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Choose a CSV or Excel workbook to continue.');
    $size = (int)($file['size'] ?? 0);
    if ($size < 1 || $size > STUDIO_MIGRATION_MAX_SHEET_BYTES) throw new InvalidArgumentException('The spreadsheet must be 15 MB or smaller.');
    $name = basename((string)($file['name'] ?? 'studio-import'));
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $tmp = (string)($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) throw new InvalidArgumentException('The spreadsheet upload could not be verified.');
    if ($extension === 'xls') throw new InvalidArgumentException('This is an older .xls workbook. In Excel, choose Save As and select .xlsx or .csv, then upload that file.');
    if (!in_array($extension, $provider['extensions'], true)) throw new InvalidArgumentException('That file type does not match the confirmed import format.');
    $rows = $extension === 'csv' ? migration_read_csv($tmp, $matrixRowId) : migration_read_xlsx($tmp, $matrixRowId);
    if (count($rows) < 2) throw new InvalidArgumentException('The spreadsheet needs a heading row and at least one artwork row.');
    $headers = array_map(static fn($v): string => trim((string)$v), array_shift($rows));
    if ($headers === [] || count(array_filter($headers, static fn($v): bool => $v !== '')) === 0) throw new InvalidArgumentException('The first spreadsheet row must contain column headings.');
    $rows = museum_import_transform_rows($matrixRowId, $headers, $rows);
    $records = [];
    foreach ($rows as $rowIndex => $row) {
        $row = array_pad(array_slice($row, 0, count($headers)), count($headers), '');
        if (count(array_filter($row, static fn($v): bool => trim((string)$v) !== '')) === 0) continue;
        $record = [];
        foreach ($headers as $index => $header) {
            if ($header !== '') $record[$header] = trim((string)($row[$index] ?? ''));
        }
        $records[] = ['row_number' => $rowIndex + 2, 'values' => $record];
        if (count($records) > STUDIO_MIGRATION_MAX_ROWS) throw new InvalidArgumentException('An import can contain up to 5,000 artwork rows. Split this spreadsheet and try again.');
    }
    if ($records === []) throw new InvalidArgumentException('No artwork rows were found below the headings.');
    if ($records === []) throw new InvalidArgumentException('No artwork rows were found in this export.');
    return ['name'=>$name,'type'=>$extension,'headers'=>$headers,'rows'=>$records];
}

function migration_prepare_wix_rows(array $headers, array $records): array
{
    $byKey=[];foreach($headers as $header)$byKey[migration_header_key((string)$header)]=(string)$header;
    $typeHeader=$byKey['fieldtype']??$byKey['field type']??'';$handleHeader=$byKey['handleid']??$byKey['handle id']??$byKey['handle']??'';$imageHeader=$byKey['productimageurl']??$byKey['product image url']??$byKey['media']??'';
    if($typeHeader===''||$handleHeader==='')return $records;
    $products=[];$media=[];
    foreach($records as $record){$values=$record['values'];$type=strtoupper(trim((string)($values[$typeHeader]??'')));$handle=trim((string)($values[$handleHeader]??''));if($type==='PRODUCT')$products[$handle]=$record;elseif($type==='MEDIA'&&$handle!==''&&$imageHeader!==''&&trim((string)($values[$imageHeader]??''))!=='')$media[$handle][]=trim((string)$values[$imageHeader]);}
    foreach($products as $handle=>&$record)if(isset($media[$handle]))$record['values'][$imageHeader]=implode(';',$media[$handle]);unset($record);
    return array_values($products);
}

function migration_read_csv(string $path, string $matrixRowId = 'GENERIC-CSV-XLSX'): array
{
    return museum_import_read_csv($path, $matrixRowId);
}

function migration_read_xlsx(string $path, string $matrixRowId = 'GENERIC-CSV-XLSX'): array
{
    return museum_import_read_xlsx($path, $matrixRowId);
}

function migration_flatten_uploads(array $files): array
{
    $result = [];
    if (!isset($files['name']) || !is_array($files['name'])) return $result;
    foreach ($files['name'] as $i => $name) {
        if ((int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $result[] = ['name'=>$name,'type'=>$files['type'][$i]??'','tmp_name'=>$files['tmp_name'][$i]??'','error'=>$files['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$files['size'][$i]??0];
    }
    return $result;
}

function migration_stage_images(int $studioId, string $token, array $uploads): array
{
    $root = migration_private_root();
    $names = [];
    try {
        foreach ($uploads as $index => $upload) {
            $error = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error !== UPLOAD_ERR_OK) throw new InvalidArgumentException(upload_error_message($error));
            $tmp = (string)($upload['tmp_name'] ?? '');
            if (!is_uploaded_file($tmp)) throw new InvalidArgumentException('One image upload could not be verified.');
            $original = basename((string)($upload['name'] ?? 'artwork-image'));
            $key = migration_text_lower($original);
            if (isset($names[$key])) throw new InvalidArgumentException('Two uploaded images have the same filename: ' . $original);
            $names[$key] = museum_import_stage_local_image($tmp, $original, $root, public_path(), $token, $index + 1);
        }
    } catch (Throwable $e) {
        museum_import_remove_private_batch($root, public_path(), $token);
        throw $e;
    }
    return $names;
}

function migration_private_root(): string
{
    return museum_import_validate_private_root(private_data_imports_root(), public_path());
}

function migration_url_queue_key(): string
{
    $hex = (string) config('imports.url_queue_key_hex', '');
    if (preg_match('/^[a-f0-9]{64}$/D', $hex) !== 1 || $hex === str_repeat('0', 64)) {
        throw new RuntimeException('Remote image staging is unavailable until its separate encryption key is configured.');
    }
    $key = hex2bin($hex);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('Remote image staging encryption configuration is invalid.');
    }
    $appKey = (string) config('app_key', '');
    $sameRawKey = strlen($appKey) === 32 && hash_equals($key, $appKey);
    $sameHexKey = preg_match('/^[a-f0-9]{64}$/Di', $appKey) === 1 && hash_equals($hex, strtolower($appKey));
    if ($sameRawKey || $sameHexKey) {
        throw new RuntimeException('URL-queue key must be separate from the application key.');
    }
    return $key;
}

function migration_begin(array $user): string
{
    $provider = museum_import_provider((string)($_POST['matrix_row_id'] ?? ''));
    $matrixRowId = (string) $provider['matrix_row_id'];
    $sheet = migration_read_spreadsheet($_FILES['migration_sheet'] ?? [], $matrixRowId);
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $source = (string) $provider['provider_id'];
    $mapping = migration_suggest_mapping($sheet['headers'], $matrixRowId);
    if (museum_import_url_queue_contains(['headers' => $sheet['headers']])) {
        throw new InvalidArgumentException('Spreadsheet headings cannot contain remote URLs.');
    }
    $urlCount=0;
    foreach($sheet['rows']as$sheetRow)$urlCount+=museum_import_url_queue_count($sheetRow['values']);
    museum_import_url_queue_assert_batch_count($urlCount);
    $queueKey=$urlCount>0?migration_url_queue_key():null;
    // The upload only encrypts source URLs. A separately authorized, bounded
    // worker fetches the selected image column while preparing the preview.
    $previewPayload = json_encode(['matrix_row_id'=>$matrixRowId,'headers'=>$sheet['headers'],'mapping'=>$mapping,'rows'=>$sheet['rows']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $previewFingerprint = hash('sha256', $previewPayload);
    $images = [];
    $pdo = db();
    $now = gmdate('Y-m-d H:i:s');
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('INSERT INTO migration_batches (studio_id,created_by_user_id,product_scope,batch_token,source_type,matrix_row_id,preview_fingerprint,source_filename,status,headers_json,mapping_json,staged_images_json,total_rows,created_at,updated_at) VALUES (:studio,:user,\'studio\',:token,:source,:matrix_row,:fingerprint,:filename,\'uploaded\',:headers,:mapping,:images,:total,:created,:updated)');
        $q->execute(['studio'=>(int)$user['studio_id'],'user'=>(int)$user['id'],'token'=>$tokenHash,'source'=>$source,'matrix_row'=>$matrixRowId,'fingerprint'=>$previewFingerprint,'filename'=>$sheet['name'],'headers'=>json_encode($sheet['headers'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),'mapping'=>json_encode($mapping, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),'images'=>json_encode($images, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),'total'=>count($sheet['rows']),'created'=>$now,'updated'=>$now]);
        $batchId = (int)$pdo->lastInsertId();
        $bindingBatch=['id'=>$batchId,'studio_id'=>(int)$user['studio_id'],'created_by_user_id'=>(int)$user['id'],'matrix_row_id'=>$matrixRowId,'preview_fingerprint'=>$previewFingerprint];
        $insert = $pdo->prepare('INSERT INTO migration_rows (studio_id,batch_id,source_row_number,raw_json,created_at,updated_at) VALUES (:studio,:batch,:row,:raw,:created,:updated)');
        foreach ($sheet['rows'] as $row) {
            $values = $row['values'];
            if($queueKey!==null)$values=migration_media_enqueue($values,migration_media_binding($bindingBatch,(int)$row['row_number']),$queueKey,$now);
            $insert->execute(['studio'=>(int)$user['studio_id'],'batch'=>$batchId,'row'=>$row['row_number'],'raw'=>json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),'created'=>$now,'updated'=>$now]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        migration_remove_private_batch($token);
        throw $e;
    }
    audit_event('migration.uploaded', (int)$user['id'], (int)$user['studio_id'], ['batch_id'=>$batchId,'source'=>$source,'rows'=>count($sheet['rows']),'images'=>count($images)]);
    return $token;
}

function migration_batch(array $user, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $q = db()->prepare("SELECT * FROM migration_batches WHERE studio_id=:studio AND created_by_user_id=:user AND product_scope='studio' AND batch_token=:token LIMIT 1");
    $q->execute(['studio'=>(int)$user['studio_id'],'user'=>(int)$user['id'],'token'=>hash('sha256', $token)]);
    $batch = $q->fetch();
    if (!$batch) return null;
    $batch['batch_token'] = $token;
    return $batch;
}

function migration_row_value(array $raw, array $mapping, string $field): string
{
    $header = (string)($mapping[$field] ?? '');
    return $header === '' ? '' : trim((string)($raw[$header] ?? ''));
}

function migration_decimal(string $value): ?string
{
    $value = trim(str_replace(',', '.', $value));
    if (!preg_match('/\d+(?:\.\d+)?/', $value, $m)) return null;
    $number = (float)$m[0];
    return $number > 0 && $number < 10000000 ? number_format($number, 2, '.', '') : null;
}

function migration_dimensions(string $value): array
{
    $units = migration_measurement_units($value);
    $unit = count($units) === 1 && in_array($units[0], ['cm', 'in'], true) ? $units[0] : '';
    preg_match_all('/\d+(?:[\.,]\d+)?/', $value, $numbers);
    $values = array_map('migration_decimal', array_slice($numbers[0] ?? [], 0, 3));
    return ['height'=>$values[0]??null,'width'=>$values[1]??null,'depth'=>$values[2]??null,'unit'=>$unit];
}

/** Read whole measurement-unit words, never fragments such as "in" in centimeters. */
function migration_measurement_units(string $value): array
{
    $value = preg_replace('/\bin(?=\s+(?:cm|centimeters?|centimetres?|inches|inch|mm|millimeters?|millimetres?|meters?|metres?|feet)\b)/i', '', $value) ?? $value;
    $units = [];
    if (preg_match('/(?<!\pL)(?:cm|centimeters?|centimetres?)(?![\pL\pN])/iu', $value)) $units[] = 'cm';
    if (preg_match('/(?<!\pL)(?:in|inch|inches)(?![\pL\pN])|["″]/iu', $value)) $units[] = 'in';
    if (preg_match('/(?<!\pL)(?:mm|millimeters?|millimetres?|m|meters?|metres?|ft|feet|foot)(?![\pL\pN])/iu', $value)) $units[] = 'unsupported';
    return $units;
}

function migration_row_dimension_unit(array $raw, array $mapping): array
{
    $explicit = migration_row_value($raw, $mapping, 'dimension_unit');
    $units = migration_measurement_units($explicit);
    if ($explicit !== '' && $units === []) $units[] = 'unsupported';
    foreach (['height', 'width', 'depth', 'dimensions'] as $field) {
        $value = migration_row_value($raw, $mapping, $field);
        if ($value === '') continue;
        $units = array_merge($units, migration_measurement_units($value), migration_measurement_units((string)($mapping[$field] ?? '')));
    }
    $units = array_values(array_unique($units));
    if (in_array('unsupported', $units, true)) return ['unit'=>'in', 'issue'=>'The measurement unit is not supported. Use centimeters (cm) or inches (in), then upload the corrected spreadsheet.'];
    if (count($units) > 1) return ['unit'=>'in', 'issue'=>'The measurement units disagree. Use the same unit for height, width and depth, then upload the corrected spreadsheet.'];
    return ['unit'=>$units[0] ?? 'in', 'issue'=>''];
}

function migration_money(string $value): int
{
    $value = trim($value);
    if ($value === '') return 0;
    $negative = str_contains($value, '-');
    $value = preg_replace('/[^0-9,.]/', '', $value) ?? '';
    if ($negative || $value === '') return 0;
    if (str_contains($value, ',') && str_contains($value, '.')) {
        if (strrpos($value, ',') > strrpos($value, '.')) $value = str_replace(',', '.', str_replace('.', '', $value));
        else $value = str_replace(',', '', $value);
    } elseif (str_contains($value, ',') && !str_contains($value, '.')) {
        $parts = explode(',', $value);
        $value = count($parts) === 2 && strlen(end($parts)) <= 2 ? implode('.', $parts) : implode('', $parts);
    }
    if (!is_numeric($value)) return 0;
    return max(0, (int)round((float)$value * 100));
}

function migration_currency(string $value, string $fallback): string
{
    $upper = strtoupper(trim($value));
    $symbols = ['$'=>'USD','US$'=>'USD','£'=>'GBP','€'=>'EUR','DKK'=>'DKK'];
    if (isset($symbols[$upper])) return $symbols[$upper];
    return preg_match('/^[A-Z]{3}$/', $upper) ? $upper : strtoupper($fallback);
}

function migration_availability(string $value): string
{
    $value = migration_header_key($value);
    if (preg_match('/\bsold\b/', $value)) return 'sold';
    if (str_contains($value, 'reserve') || str_contains($value, 'hold')) return 'reserved';
    if (str_contains($value, 'not for sale') || str_contains($value, 'not available')) return 'not_for_sale';
    if (str_contains($value, 'available') || str_contains($value, 'stock')) return 'available';
    return 'not_set';
}

function migration_image_matches(array $batchImages, string $requested, string $inventory, string $title): array
{
    $matches = [];
    if ($requested !== '') {
        preg_match_all(MUSEUM_IMPORT_URL_REFERENCE_SCAN_PATTERN,$requested,$references);
        foreach($references[0]as$reference)if(isset($batchImages[$reference]))$matches[$reference]=$batchImages[$reference];
        foreach (preg_split('/[;\r\n]+/', $requested) ?: [] as $name) {
            $path = parse_url(trim($name), PHP_URL_PATH);
            $key = migration_text_lower(trim(basename(is_string($path) && $path !== '' ? $path : $name)));
            if ($key !== '' && isset($batchImages[$key])) $matches[$key] = $batchImages[$key];
        }
        return array_values($matches);
    }
    $needles = array_filter([migration_header_key(pathinfo($inventory, PATHINFO_FILENAME)), migration_header_key($title)], static fn($v): bool => migration_text_length($v) >= 3);
    foreach ($batchImages as $key => $image) {
        $stem = migration_header_key(pathinfo((string)$image['original'], PATHINFO_FILENAME));
        foreach ($needles as $needle) if ($stem === $needle || str_contains($stem, $needle)) {$matches[$key]=$image; break;}
    }
    return array_values($matches);
}

function migration_lock_batch(array $user, array $batch, string $expected): array
{
    $query = db()->prepare(
        "SELECT * FROM migration_batches
         WHERE studio_id=? AND id=? AND created_by_user_id=? AND product_scope='studio' FOR UPDATE"
    );
    $query->execute([(int)$user['studio_id'], (int)$batch['id'], (int)$user['id']]);
    $fresh = $query->fetch();
    if (!$fresh || (string)$fresh['status'] !== $expected) {
        throw new InvalidArgumentException('This batch has already changed. Reload it before continuing.');
    }
    return $fresh;
}

function migration_analyze(array $user, array $batch, array $mapping): void
{
    if((string)$batch['status']!=='uploaded')throw new InvalidArgumentException('This batch has already changed. Reload it before continuing.');
    $headers=json_decode((string)$batch['headers_json'],true)?:[];
    foreach(migration_fields()as$field=>$_label){$header=trim((string)($mapping[$field]??''));if($header!==''&&!in_array($header,$headers,true))throw new InvalidArgumentException('Choose columns from this spreadsheet.');$mapping[$field]=$header;}
    if($mapping['title']==='')throw new InvalidArgumentException('Choose which spreadsheet column contains the artwork title.');
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $batch = migration_lock_batch($user, $batch, 'uploaded');
        if ($mapping['images'] !== '' && !migration_media_authorized($batch)) {
            throw new InvalidArgumentException('This import is no longer available to this account.');
        }
        $pdo->prepare('UPDATE migration_batches SET mapping_json=?,updated_at=UTC_TIMESTAMP() WHERE studio_id=? AND id=?')
            ->execute([json_encode($mapping,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$user['studio_id'],$batch['id']]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    $images=migration_media_prepare($user,$batch,$mapping);
    try {
        $pdo->beginTransaction();
        $batch = migration_lock_batch($user, $batch, 'uploaded');
        $batch['staged_images_json']=json_encode($images,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $pdo->prepare('UPDATE migration_batches SET staged_images_json=? WHERE studio_id=? AND id=?')->execute([$batch['staged_images_json'],$user['studio_id'],$batch['id']]);
        migration_analyze_rows($user, $batch, $mapping);
        $pdo->prepare("UPDATE migration_url_queue SET status='cancelled',ciphertext=NULL,nonce=NULL,auth_tag=NULL,lease_token_hash=NULL,lease_expires_at=NULL,terminal_at=UTC_TIMESTAMP() WHERE studio_id=? AND batch_id=? AND status IN ('queued','retry')")->execute([$user['studio_id'],$batch['id']]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function migration_analyze_rows(array $user, array $batch, array $mapping): void
{
    $allowedHeaders = json_decode((string)$batch['headers_json'], true) ?: [];
    foreach (migration_fields() as $field => $_label) {
        $header = trim((string)($mapping[$field] ?? ''));
        if ($header !== '' && !in_array($header, $allowedHeaders, true)) throw new InvalidArgumentException('One column mapping no longer matches this spreadsheet. Reload the page and try again.');
        $mapping[$field] = $header;
    }
    if ($mapping['title'] === '') throw new InvalidArgumentException('Choose which spreadsheet column contains the artwork title.');
    $images = json_decode((string)($batch['staged_images_json'] ?? '{}'), true) ?: [];
    $rows = db()->prepare('SELECT * FROM migration_rows WHERE studio_id=:studio AND batch_id=:batch ORDER BY source_row_number');
    $rows->execute(['studio'=>(int)$user['studio_id'],'batch'=>(int)$batch['id']]);
    $existing=db()->prepare('SELECT id,inventory_id,title,year_created FROM artworks WHERE studio_id=:studio');$existing->execute(['studio'=>(int)$user['studio_id']]);$inventoryIndex=[];$titleIndex=[];
    foreach($existing->fetchAll() as $work){$inventoryIndex[migration_text_lower(trim((string)$work['inventory_id']))]=$work;$titleIndex[migration_text_lower(trim((string)$work['title'])).'|'.(int)$work['year_created']]=$work;}
    $update = db()->prepare('UPDATE migration_rows SET normalized_json=:normalized,validation_json=:validation,chosen_action=:action,duplicate_artwork_id=:duplicate,result_status=:status,updated_at=:updated WHERE id=:id AND studio_id=:studio');
    $ready=$duplicates=$attention=0;
    $seenInventory=[];$seenTitle=[];
    foreach ($rows->fetchAll() as $row) {
        $raw = json_decode((string)$row['raw_json'], true) ?: [];
        $title = migration_row_value($raw,$mapping,'title');
        $inventory = migration_row_value($raw,$mapping,'inventory_id');
        $yearText = migration_row_value($raw,$mapping,'year_created');
        preg_match('/\b(1[5-9]\d{2}|20\d{2}|2100)\b/', $yearText, $yearMatch);
        $year = isset($yearMatch[1]) ? (int)$yearMatch[1] : 0;
        $combined = migration_dimensions(migration_row_value($raw,$mapping,'dimensions'));
        $height = migration_decimal(migration_row_value($raw,$mapping,'height')) ?? $combined['height'];
        $width = migration_decimal(migration_row_value($raw,$mapping,'width')) ?? $combined['width'];
        $depth = migration_decimal(migration_row_value($raw,$mapping,'depth')) ?? $combined['depth'];
        $unitResult = migration_row_dimension_unit($raw, $mapping);
        $unit = $unitResult['unit'];
        $categoryRaw = migration_row_value($raw,$mapping,'category');
        $categories=['painting'=>'Painting','sculpture'=>'Sculpture','photography'=>'Photography','photo'=>'Photography','drawing'=>'Drawing','collage'=>'Collage','mixed media'=>'Mixed Media'];
        $category = $categories[migration_header_key($categoryRaw)] ?? 'Unspecified';
        $requestedImages = migration_row_value($raw,$mapping,'images');
        $matchedImages = migration_image_matches($images,$requestedImages,$inventory,$title);
        $issues=[];$action='create';$duplicateId=null;
        if ($unitResult['issue'] !== '') {$issues[]=$unitResult['issue'];$action='error';}
        if ($title === '') {$issues[]='Title is missing.';$action='error';}
        if ($year === 0) $issues[]='Year needs attention after import.';
        if ($category === 'Unspecified') $issues[]='Artwork type needs attention after import.';
        if ($requestedImages !== '') {
            $requestedCount=count(array_filter(preg_split('/[;\r\n]+/',$requestedImages)?:[],static fn($v):bool=>trim((string)$v)!==''));
            if ($matchedImages === []) $issues[]='The image link could not be matched. Use a public HTTPS link to a JPG, PNG or WebP.';
            elseif(count($matchedImages)<$requestedCount)$issues[]='One or more image links could not be matched.';
        }
        if(count($matchedImages)>6){$issues[]='More than six possible images matched this row, so none were attached automatically.';$matchedImages=[];}
        if ($inventory !== '') {
            $key=migration_text_lower($inventory);
            if (isset($seenInventory[$key])) {$issues[]='The same inventory number appears earlier in this spreadsheet.';$action='skip';}
            else {
                $match=$inventoryIndex[$key]??null;
                if ($match) {$duplicateId=(int)$match['id'];$issues[]='Inventory number already belongs to “'.$match['title'].'”.';$action='skip';}
                $seenInventory[$key]=true;
            }
        }
        $titleKey=migration_text_lower(trim($title)).'|'.$year;
        if ($title !== '' && !isset($seenTitle[$titleKey])) {
            $match=$titleIndex[$titleKey]??null;
            if ($match && $duplicateId===null) {$duplicateId=(int)$match['id'];$issues[]='A work with the same title and year already exists.';$action='skip';}
            $seenTitle[$titleKey]=true;
        } elseif ($title !== '') {$issues[]='The same title and year appear earlier in this spreadsheet.';$action='skip';}
        $normalized=['inventory_id'=>$inventory,'title'=>$title,'category'=>$category,'year_created'=>$year,'height'=>$height,'width'=>$width,'depth'=>$depth,'dimension_unit'=>$unit,'medium_materials'=>migration_row_value($raw,$mapping,'medium_materials'),'price_minor'=>migration_money(migration_row_value($raw,$mapping,'price')),'currency_code'=>migration_currency(migration_row_value($raw,$mapping,'currency_code'),(string)$user['currency_code']),'availability_status'=>migration_availability(migration_row_value($raw,$mapping,'availability_status')),'edition_text'=>migration_row_value($raw,$mapping,'edition_text'),'series_text'=>migration_row_value($raw,$mapping,'series_text'),'description'=>migration_row_value($raw,$mapping,'description'),'images'=>$matchedImages];
        if ($action==='skip') $duplicates++; elseif ($action==='error') $attention++; elseif ($issues!==[]) {$attention++;$ready++;} else $ready++;
        $update->execute(['normalized'=>json_encode($normalized,JSON_UNESCAPED_UNICODE),'validation'=>json_encode($issues,JSON_UNESCAPED_UNICODE),'action'=>$action,'duplicate'=>$duplicateId,'status'=>$action==='skip'?'duplicate':($action==='error'?'error':'ready'),'updated'=>gmdate('Y-m-d H:i:s'),'id'=>(int)$row['id'],'studio'=>(int)$user['studio_id']]);
    }
    db()->prepare("UPDATE migration_batches SET status='reviewed',mapping_json=:mapping,ready_rows=:ready,duplicate_rows=:duplicates,attention_rows=:attention,updated_at=:updated WHERE id=:id AND studio_id=:studio")->execute(['mapping'=>json_encode($mapping,JSON_UNESCAPED_UNICODE),'ready'=>$ready,'duplicates'=>$duplicates,'attention'=>$attention,'updated'=>gmdate('Y-m-d H:i:s'),'id'=>(int)$batch['id'],'studio'=>(int)$user['studio_id']]);
    audit_event('migration.reviewed',(int)$user['id'],(int)$user['studio_id'],['batch_id'=>(int)$batch['id'],'ready'=>$ready,'duplicates'=>$duplicates,'attention'=>$attention]);
}

function migration_commit(array $user, array $batch): void
{
    if ((string)$batch['status'] === 'completed') {
        return;
    }
    if ((string)$batch['status'] !== 'reviewed') {
        throw new InvalidArgumentException('Review the column mapping and preview before importing.');
    }
    $tenantId = (int)$user['studio_id'];
    if (function_exists('studio_artwork_limit_lock')) studio_artwork_limit_lock($tenantId);
    $userId = (int)$user['id'];
    $batchId = (int)$batch['id'];
    $token = (string)$batch['batch_token'];
    $pdo = db();
    $now = gmdate('Y-m-d H:i:s');
    $imported = 0;
    $skipped = 0;
    try {
        $pdo->beginTransaction();
        $batchLock = $pdo->prepare(
            "SELECT * FROM migration_batches
             WHERE studio_id=? AND id=? AND created_by_user_id=? AND product_scope='studio' FOR UPDATE"
        );
        $batchLock->execute([$tenantId, $batchId, $userId]);
        $locked = $batchLock->fetch();
        if (!$locked) {
            throw new RuntimeException('Import batch ownership changed before commit.');
        }
        if ((string)$locked['status'] === 'completed') {
            $pdo->rollBack();
            return;
        }
        if ((string)$locked['status'] !== 'reviewed'
            || !hash_equals((string)$batch['preview_fingerprint'], (string)$locked['preview_fingerprint'])) {
            throw new RuntimeException('Import preview changed before commit.');
        }
        $rows = $pdo->prepare(
            'SELECT * FROM migration_rows WHERE studio_id=? AND batch_id=? ORDER BY id FOR UPDATE'
        );
        $rows->execute([$tenantId, $batchId]);
        $lockedRows = $rows->fetchAll();
        $fingerprintRows = [];
        foreach ($lockedRows as $row) {
            $fingerprintRows[] = [(int)$row['id'], (string)$row['chosen_action'], (string)$row['normalized_json']];
        }
        $requestFingerprint = hash('sha256', json_encode([
            'product' => 'studio',
            'tenant' => $tenantId,
            'batch' => $batchId,
            'preview' => (string)$locked['preview_fingerprint'],
            'mapping' => (string)$locked['mapping_json'],
            'rows' => $fingerprintRows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $idempotencyHash = hash('sha256', 'studio|' . $tenantId . '|' . $batchId . '|' . $requestFingerprint);
        $journal = $pdo->prepare(
            'SELECT * FROM migration_operation_journal WHERE studio_id=? AND batch_id=? FOR UPDATE'
        );
        $journal->execute([$tenantId, $batchId]);
        $journalRow = $journal->fetch();
        if ($journalRow) {
            if (!hash_equals((string)$journalRow['request_fingerprint'], $requestFingerprint)
                || !hash_equals((string)$journalRow['idempotency_key_hash'], $idempotencyHash)) {
                throw new RuntimeException('Import idempotency binding changed before commit.');
            }
            if ((string)$journalRow['state'] === 'committed') {
                throw new RuntimeException('Import journal was committed without its batch outcome.');
            }
        } else {
            $pdo->prepare(
                "INSERT INTO migration_operation_journal
                    (studio_id,batch_id,created_by_user_id,product_scope,matrix_row_id,
                     preview_fingerprint,request_fingerprint,idempotency_key_hash,state,state_version,created_at,updated_at)
                 VALUES (?,?,?,'studio',?,?,?,?,'committing',1,?,?)"
            )->execute([$tenantId, $batchId, $userId, (string)$locked['matrix_row_id'],
                (string)$locked['preview_fingerprint'], $requestFingerprint, $idempotencyHash, $now, $now]);
        }
        $pdo->prepare('SELECT id FROM studios WHERE id=? FOR UPDATE')->execute([$tenantId]);
        $insert=$pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,height,width,depth,dimension_unit,medium_materials,edition_text,price_minor,currency_code,concept_note,record_status,public_site_visible,availability_status,created_at,updated_at) VALUES (:studio,:user,:inventory,:title,:category,:year,:height,:width,:depth,:unit,:medium,:edition,:price,:currency,:description,'draft',0,:availability,:created,:updated)");
        $extra=$pdo->prepare('UPDATE artworks SET series_text=:series WHERE id=:id AND studio_id=:studio');
        $snapshotSelect=$pdo->prepare('SELECT * FROM artworks WHERE id=:id AND studio_id=:studio');
        $rowUpdate=$pdo->prepare('UPDATE migration_rows SET normalized_json=:normalized,result_artwork_id=:artwork,result_status=:status,updated_at=:updated WHERE id=:id AND studio_id=:studio');
        $duplicateInventory=$pdo->prepare('SELECT id FROM artworks WHERE studio_id=:studio AND inventory_id=:inventory LIMIT 1');
        $duplicateTitle=$pdo->prepare('SELECT id FROM artworks WHERE studio_id=:studio AND LOWER(TRIM(title))=LOWER(TRIM(:title)) AND year_created=:year LIMIT 1');
        foreach($lockedRows as $row){$n=json_decode((string)$row['normalized_json'],true)?:[];if((string)$row['chosen_action']!=='create'){$skipped++;$rowUpdate->execute(['normalized'=>(string)$row['normalized_json'],'artwork'=>null,'status'=>'skipped','updated'=>$now,'id'=>(int)$row['id'],'studio'=>$tenantId]);continue;}$inventory=trim((string)($n['inventory_id']??''));$duplicate=false;if($inventory!==''){$duplicateInventory->execute(['studio'=>$tenantId,'inventory'=>$inventory]);$duplicate=(bool)$duplicateInventory->fetchColumn();}$duplicateTitle->execute(['studio'=>$tenantId,'title'=>(string)$n['title'],'year'=>(int)$n['year_created']]);$duplicate=$duplicate||(bool)$duplicateTitle->fetchColumn();if($duplicate){$skipped++;$rowUpdate->execute(['normalized'=>(string)$row['normalized_json'],'artwork'=>null,'status'=>'skipped','updated'=>$now,'id'=>(int)$row['id'],'studio'=>$tenantId]);continue;}if($inventory===''){do{$inventory=next_inventory_id($pdo,$tenantId);$duplicateInventory->execute(['studio'=>$tenantId,'inventory'=>$inventory]);}while($duplicateInventory->fetchColumn());}
            $insert->execute(['studio'=>$tenantId,'user'=>$userId,'inventory'=>$inventory,'title'=>(string)$n['title'],'category'=>(string)$n['category'],'year'=>(int)$n['year_created'],'height'=>$n['height'],'width'=>$n['width'],'depth'=>$n['depth'],'unit'=>(string)$n['dimension_unit'],'medium'=>(string)$n['medium_materials'],'edition'=>nullable_text($n['edition_text']??null),'price'=>(int)$n['price_minor'],'currency'=>(string)$n['currency_code'],'description'=>nullable_text($n['description']??null),'availability'=>(string)$n['availability_status'],'created'=>$now,'updated'=>$now]);
            $artworkId=(int)$pdo->lastInsertId();$extra->execute(['series'=>nullable_text($n['series_text']??null),'id'=>$artworkId,'studio'=>$tenantId]);$snapshotSelect->execute(['id'=>$artworkId,'studio'=>$tenantId]);$snapshotRow=$snapshotSelect->fetch();if(!$snapshotRow)throw new RuntimeException('The imported artwork snapshot could not be captured.');$n['inventory_id']=$inventory;
            $n['_undo_images']=migration_attach_images($pdo,$locked,$row,$artworkId,$n['images']??[],$now);
            $n['_undo_snapshot']=museum_import_artwork_snapshot($snapshotRow);
            $rowUpdate->execute(['normalized'=>json_encode($n,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'artwork'=>$artworkId,'status'=>'imported','updated'=>$now,'id'=>(int)$row['id'],'studio'=>$tenantId]);$imported++;}
        $pdo->prepare("UPDATE migration_batches SET status='completed',staging_state='committed',request_fingerprint=:request,idempotency_key_hash=:idempotency,imported_rows=:imported,skipped_rows=:skipped,committed_at=:committed,updated_at=:updated WHERE id=:id AND studio_id=:studio")->execute(['request'=>$requestFingerprint,'idempotency'=>$idempotencyHash,'imported'=>$imported,'skipped'=>$skipped,'committed'=>$now,'updated'=>$now,'id'=>$batchId,'studio'=>$tenantId]);
        $pdo->prepare("UPDATE migration_operation_journal SET state='committed',state_version=state_version+1,terminal_at=:terminal,updated_at=:updated WHERE studio_id=:studio AND batch_id=:batch")->execute(['terminal'=>$now,'updated'=>$now,'studio'=>$tenantId,'batch'=>$batchId]);$pdo->commit();
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    try{migration_remove_private_batch($token);}catch(Throwable $e){error_log('Import private staging cleanup pending: '.$e->getMessage());}
    audit_event('migration.committed',$userId,$tenantId,['batch_id'=>$batchId,'imported'=>$imported,'skipped'=>$skipped]);
}

function migration_require_staged_image(string $path): string
{
    if (!is_file($path)) throw new RuntimeException('A staged image is missing. Start a fresh batch.');
    return $path;
}

/** Attach only this row's validated private media, in the artwork transaction. */
function migration_attach_images(PDO $pdo,array $batch,array $row,int $artworkId,array $images,string $now): array
{
    if(count($images)>6)throw new RuntimeException('Too many images in the import preview.');
    $insert=$pdo->prepare('INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,?,?,?,?,?,?,?,?,1,?)');
    foreach($images as$position=>$image){
        $q=$pdo->prepare("SELECT * FROM migration_media WHERE id=? AND studio_id=? AND batch_id=? AND created_by_user_id=? AND source_row_number=? AND preview_fingerprint=? AND state='ready' FOR UPDATE");
        $q->execute([(int)($image['media_id']??0),$batch['studio_id'],$batch['id'],$batch['created_by_user_id'],$row['source_row_number'],$batch['preview_fingerprint']]);$media=$q->fetch();
        if(!$media||!hash_equals((string)$media['content_sha256'],(string)($image['sha256']??''))||$media['staged_path']!==($image['path']??null)||!str_starts_with($media['staged_path'],'private/'.$batch['studio_id'].'/'))throw new RuntimeException('The prepared image no longer matches this import.');
        migration_media_file($media['staged_path'],$media['content_sha256']);
        $insert->execute([$artworkId,$position===0?'primary':'additional',$position,$media['staged_path'],(string)$image['original'],$media['mime_type'],$media['size_bytes'],$media['pixel_width'],$media['pixel_height'],$now]);
        $pdo->prepare('INSERT INTO migration_row_media (studio_id,batch_id,row_id,media_id,media_position,created_at) VALUES (?,?,?,?,?,?)')->execute([$batch['studio_id'],$batch['id'],$row['id'],$media['id'],$position,$now]);
        $pdo->prepare("UPDATE migration_media SET state='prepared',updated_at=? WHERE id=? AND studio_id=? AND state='ready'")->execute([$now,$media['id'],$batch['studio_id']]);
    }
    return migration_image_snapshot($pdo,$artworkId);
}

function migration_image_snapshot(PDO $pdo,int $artworkId): array
{
    $q=$pdo->prepare('SELECT * FROM artwork_images WHERE artwork_id=? ORDER BY id FOR UPDATE');$q->execute([$artworkId]);
    return array_map(static fn(array $image):string=>hash('sha256',json_encode($image,JSON_THROW_ON_ERROR)),$q->fetchAll());
}

function migration_assert_undo_safe(PDO $pdo, int $studioId, int $artworkId, int $batchId, array $expected): void
{
    $query = $pdo->prepare('SELECT * FROM artworks WHERE studio_id=? AND id=? FOR UPDATE');
    $query->execute([$studioId, $artworkId]);
    $artwork = $query->fetch();
    $matches = $artwork && museum_import_artwork_snapshot_matches($artwork, $expected['_undo_snapshot'] ?? null);
    if (!$matches) {
        throw new InvalidArgumentException('An imported artwork was changed after import. Keep the batch and manage that work normally.');
    }
    if(migration_image_snapshot($pdo,$artworkId)!==($expected['_undo_images']??[]))throw new InvalidArgumentException('An imported image was changed after import. Keep the batch and manage that work normally.');
    $references = $pdo->query(
        "SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='artworks'"
    );
    foreach ($references->fetchAll() as $reference) {
        $table = (string)$reference['TABLE_NAME'];
        $column = (string)$reference['COLUMN_NAME'];
        if (preg_match('/^[a-zA-Z0-9_]+$/D', $table) !== 1
            || preg_match('/^[a-zA-Z0-9_]+$/D', $column) !== 1) {
            throw new RuntimeException('Unexpected database identifier.');
        }
        if($table==='artwork_images')continue; // Exact image rows were checked above.
        if ($table === 'migration_rows') {
            $check = $pdo->prepare("SELECT 1 FROM `migration_rows` WHERE `$column`=? AND batch_id<>? LIMIT 1");
            $check->execute([$artworkId, $batchId]);
        } else {
            $check = $pdo->prepare("SELECT 1 FROM `$table` WHERE `$column`=? LIMIT 1");
            $check->execute([$artworkId]);
        }
        if ($check->fetchColumn()) {
            throw new InvalidArgumentException('An imported artwork is connected to another record.');
        }
    }
}

function migration_undo(array $user,array $batch): void
{
    if ((string)$batch['status'] === 'undone') {
        return;
    }
    if ((string)$batch['status'] !== 'completed') {
        throw new InvalidArgumentException('Only a completed import can be undone.');
    }
    $pdo = db();
    $tenantId = (int)$user['studio_id'];
    $userId = (int)$user['id'];
    $batchId = (int)$batch['id'];
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare(
            "SELECT * FROM migration_batches
             WHERE studio_id=? AND id=? AND created_by_user_id=? AND product_scope='studio' FOR UPDATE"
        );
        $lock->execute([$tenantId, $batchId, $userId]);
        $fresh = $lock->fetch();
        if (!$fresh) {
            throw new InvalidArgumentException('This batch has already changed. Reload it before continuing.');
        }
        $journal = $pdo->prepare(
            'SELECT state FROM migration_operation_journal WHERE studio_id=? AND batch_id=? FOR UPDATE'
        );
        $journal->execute([$tenantId, $batchId]);
        $journalState = (string)$journal->fetchColumn();
        if ((string)$fresh['status'] === 'undone' && $journalState === 'undone') {
            $pdo->rollBack();
            return;
        }
        if ((string)$fresh['status'] !== 'completed' || $journalState !== 'committed') {
            throw new RuntimeException('Import journal is not in the committed state.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare(
            "UPDATE migration_operation_journal SET state='undoing',state_version=state_version+1,updated_at=?
             WHERE studio_id=? AND batch_id=?"
        )->execute([$now, $tenantId, $batchId]);
        $rows = $pdo->prepare(
            "SELECT result_artwork_id,normalized_json FROM migration_rows
             WHERE studio_id=? AND batch_id=? AND result_status='imported'
               AND result_artwork_id IS NOT NULL FOR UPDATE"
        );
        $rows->execute([$tenantId, $batchId]);
        $importedRows = $rows->fetchAll();
        $ids = array_map(static fn(array $row): int => (int)$row['result_artwork_id'], $importedRows);
        $delete = $pdo->prepare("UPDATE artworks SET record_status='draft',catalogue_status='archived',availability_status='not_for_sale',public_site_visible=0,published_at=NULL,deleted_at=?,deleted_by_user_id=?,delete_purge_after=?,updated_at=? WHERE studio_id=? AND id=? AND deleted_at IS NULL");
        $purgeAfter = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->modify('+30 days')->format('Y-m-d H:i:s');
        foreach ($importedRows as $row) {
            $id = (int)$row['result_artwork_id'];
            $expected = json_decode((string)$row['normalized_json'], true, 64, JSON_THROW_ON_ERROR);
            migration_assert_undo_safe($pdo, $tenantId, $id, $batchId, $expected);
            $delete->execute([$now,$userId,$purgeAfter,$now,$tenantId,$id]);
            if($delete->rowCount()!==1)throw new RuntimeException('The imported work could not be moved to recovery.');
        }
        $pdo->prepare(
            "UPDATE migration_rows SET result_artwork_id=NULL,result_status='undone',updated_at=?
             WHERE studio_id=? AND batch_id=? AND result_status='imported'"
        )->execute([$now, $tenantId, $batchId]);
        $pdo->prepare(
            "UPDATE migration_batches SET status='undone',undone_at=?,updated_at=?
             WHERE id=? AND studio_id=?"
        )->execute([$now, $now, $batchId, $tenantId]);
        $pdo->prepare(
            "UPDATE migration_operation_journal SET state=?,state_version=state_version+1,terminal_at=?,updated_at=?
             WHERE studio_id=? AND batch_id=? AND state='undoing'"
        )->execute(['undone', $now, $now, $tenantId, $batchId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new InvalidArgumentException('This import cannot be undone because one of its imported works changed or is connected to another record. Nothing was removed.');
    }
    audit_event('migration.undone', $userId, $tenantId, ['batch_id'=>$batchId,'moved_to_recovery'=>count($ids),'purge_after'=>$purgeAfter]);
}

function migration_remove_private_batch(string $token): void
{
    museum_import_remove_private_batch(migration_private_root(), public_path(), $token);
}

function handle_migrations_page(array $user): void
{
    if($_SERVER['REQUEST_METHOD']!=='POST')return;
    if(record_upload_exceeded_server_limit()){
        flash('error','That import was larger than this server accepts, so no files were staged and no records were changed. Choose fewer images or a smaller batch and try again.');
        redirect(url('migrations'));
    }
    verify_csrf();
    try{
        $action=(string)($_POST['migration_action']??'');
        if($action==='upload'){$token=migration_begin($user);flash('success','Your files are staged. Nothing has been added yet. Check the column matches below.');redirect(url('migrations',['batch'=>$token]));}
        $batch=migration_batch($user,(string)($_POST['batch_token']??''));if(!$batch)throw new InvalidArgumentException('That import batch was not found in this studio.');
        if($action==='analyze'){migration_analyze($user,$batch,is_array($_POST['mapping']??null)?$_POST['mapping']:[]);flash('success','Preview ready. No artwork records have been changed.');redirect(url('migrations',['batch'=>$batch['batch_token']]));}
        if($action==='commit'){migration_commit($user,$batch);flash('success','Import complete. The imported works are private drafts.');redirect(url('migrations',['batch'=>$batch['batch_token']]));}
        if($action==='undo'){migration_undo($user,$batch);flash('success','The import was undone. Pre-existing records were not changed.');redirect(url('migrations',['batch'=>$batch['batch_token']]));}
        throw new InvalidArgumentException('Choose an import action and try again.');
    }catch(InvalidArgumentException $e){flash('error',$e->getMessage());redirect(url('migrations',isset($batch)?['batch'=>$batch['batch_token']]:[]));}
    catch(Throwable $e){error_log('Import error: '.$e->getMessage());flash('error','The import could not continue. Nothing new was committed.');redirect(url('migrations',isset($batch)?['batch'=>$batch['batch_token']]:[]));}
}

function migration_safe_csv_cell(string $value): string
{
    return museum_import_safe_csv_cell($value);
}

function render_migration_download(array $user): never
{
    $download=(string)($_GET['download']??'');
    header('Content-Type: text/csv; charset=UTF-8');
    $output=fopen('php://output','wb');
    if(!$output)exit;
    echo "\xEF\xBB\xBF";
    if($download==='template'){
        header('Content-Disposition: attachment; filename="Museum.Studio-artwork-import-template.csv"');
        fputcsv($output,['Inventory ID','Title','Artwork type','Year','Medium and materials','Height','Width','Depth','Dimension unit','Price','Currency','Availability','Edition details','Series','Description','Image URLs']);
        fclose($output);exit;
    }
    $batch=migration_batch($user,(string)($_GET['batch']??''));
    if(!$batch){http_response_code(404);fclose($output);exit;}
    header('Content-Disposition: attachment; filename="Museum.Studio-import-'.$batch['batch_token'].'-report.csv"');
    fputcsv($output,['Spreadsheet row','Inventory ID','Title','Result','Issues']);
    $rows=db()->prepare('SELECT * FROM migration_rows WHERE studio_id=:studio AND batch_id=:batch ORDER BY source_row_number');$rows->execute(['studio'=>(int)$user['studio_id'],'batch'=>(int)$batch['id']]);
    foreach($rows->fetchAll() as $row){$n=json_decode((string)($row['normalized_json']??'{}'),true)?:[];$issues=json_decode((string)($row['validation_json']??'[]'),true)?:[];fputcsv($output,[(int)$row['source_row_number'],migration_safe_csv_cell((string)($n['inventory_id']??'')),migration_safe_csv_cell((string)($n['title']??'')),(string)$row['result_status'],migration_safe_csv_cell(implode(' ',array_map('strval',$issues)))]);}
    fclose($output);exit;
}

function render_migrations_page(array $user): void
{
    $token=(string)($_GET['batch']??'');$batch=$token!==''?migration_batch($user,$token):null;
    $history=db()->prepare('SELECT * FROM migration_batches WHERE studio_id=:studio AND created_by_user_id=:user ORDER BY created_at DESC LIMIT 20');$history->execute(['studio'=>(int)$user['studio_id'],'user'=>(int)$user['id']]);
    render_app_start($user,'Import artwork into Museum.Studio','migrations');
    ?><div class="page-heading migration-heading"><div><p class="eyebrow">IMPORT INTO MUSEUM.STUDIO</p><h1>Bring your existing artwork into Museum.Studio.</h1><p>Import your artwork records from CSV or Excel, bring photographs from public image links, and check everything before Museum.Studio adds the works as private drafts.</p></div><?php if($batch):?><a class="button button--secondary" href="<?=h(url('migrations'))?>">Start another import</a><?php endif?></div><?php
    if(!$batch){render_migration_start($history->fetchAll());render_app_end();return;}
    $mapping=json_decode((string)$batch['mapping_json'],true)?:[];$headers=json_decode((string)$batch['headers_json'],true)?:[];
    $rows=db()->prepare('SELECT * FROM migration_rows WHERE studio_id=:studio AND batch_id=:batch ORDER BY source_row_number');$rows->execute(['studio'=>(int)$user['studio_id'],'batch'=>(int)$batch['id']]);$rowData=$rows->fetchAll();
    ?><section class="migration-progress" aria-label="Migration progress"><?php foreach([['1','Upload'],['2','Match columns'],['3','Review'],['4','Complete']] as $i=>$step):?><div class="<?=($batch['status']==='uploaded'?$i<2:($batch['status']==='reviewed'?$i<3:4>$i))?'is-done':''?><?=($batch['status']==='uploaded'&&$i===1)||($batch['status']==='reviewed'&&$i===2)||in_array($batch['status'],['completed','undone'],true)&&$i===3?' is-current':''?>"><span><?=$step[0]?></span><strong><?=$step[1]?></strong></div><?php endforeach?></section>
    <section class="migration-summary-card"><div><p class="eyebrow">BATCH <?=h(strtoupper(substr((string)$batch['batch_token'],0,8)))?></p><h2><?=h((string)$batch['source_filename'])?></h2><p>Spreadsheet checked · <?=count(json_decode((string)($batch['staged_images_json']??'{}'),true)?:[])?> image files staged</p></div><span class="status-pill"><?=h(ucfirst((string)$batch['status']))?></span></section><?php
    if((string)$batch['status']==='uploaded')render_migration_mapping($batch,$headers,$mapping,$rowData);
    else render_migration_review($batch,$rowData);
    render_app_end();
}

function render_migration_start(array $history): void
{
    ?><section class="migration-upload-panel"><div><p class="eyebrow">SPREADSHEET IMPORT</p><h2>Upload the records you already have.</h2><p>Choose your current system and export format. Native profiles match known columns automatically; guided formats let you confirm the columns on the next screen.</p><ul><li>Museum.Studio suggests column matches for you to check.</li><li>Reference numbers are preserved.</li><li>Public HTTPS image links can bring your photographs with each work.</li><li>Imported works and photographs stay private until you publish.</li></ul><a class="button button--secondary" href="<?=h(url('migrations',['download'=>'template']))?>">Download the Museum.Studio template</a></div><form method="post" enctype="multipart/form-data" action="<?=h(url('migrations'))?>"><?=csrf_field()?><input type="hidden" name="migration_action" value="upload"><label><strong>Current system and export format</strong><span>All listed formats can be imported.</span><select required name="matrix_row_id"><option value="">Choose a source</option><?php foreach(museum_import_provider_catalog() as $row):$enabled=($row['selectable']??false)===true;$support=($row['evidence_state']??'')==='verified'?'Native profile':'Guided mapping';?><option value="<?=h((string)$row['matrix_row_id'])?>"<?=$enabled?'':' disabled'?>><?=h((string)$row['format_label'])?> · <?=h($support)?></option><?php endforeach?></select></label><details class="migration-source-guides"><summary>Official export instructions</summary><ul><?php foreach(museum_import_provider_catalog() as $row):?><li><a href="<?=h((string)$row['help_url'])?>" target="_blank" rel="noopener noreferrer nofollow"><?=h((string)$row['format_label'])?></a></li><?php endforeach?></ul></details><label><strong>Artwork spreadsheet</strong><span>CSV or XLSX · maximum 15 MB · up to 5,000 artwork rows</span><input required type="file" name="migration_sheet" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"></label><button class="button" type="submit">Stage file and check columns</button><small>Uploading does not create artwork records.</small></form></section>
    <section class="migration-history"><div class="migration-section-head"><div><p class="eyebrow">IMPORT LOG</p><h2>Earlier imports</h2></div></div><?php if(!$history):?><p class="migration-empty">No import has been started in this studio.</p><?php else:?><div class="migration-history-list"><?php foreach($history as $item):?><div><span><strong><?=h($item['source_filename'])?></strong><small><?=h(studio_format_date('M j, Y, g:i a',(string)$item['created_at']))?> · Spreadsheet import</small></span><span><b><?=h(ucfirst((string)$item['status']))?></b><small><?=(int)$item['imported_rows']?> imported · <?=(int)$item['skipped_rows']?> skipped</small></span></div><?php endforeach?></div><?php endif?></section><?php
}

function render_migration_mapping(array $batch,array $headers,array $mapping,array $rows): void
{
    ?><form class="migration-map" method="post" action="<?=h(url('migrations',['batch'=>$batch['batch_token']]))?>"><?=csrf_field()?><input type="hidden" name="migration_action" value="analyze"><input type="hidden" name="batch_token" value="<?=h($batch['batch_token'])?>"><section><div class="migration-section-head"><div><p class="eyebrow">CHECK THE MATCHES</p><h2>Which columns mean what?</h2><p>Museum.Studio proposed these matches. Change any that are wrong. Unused columns stay untouched in the batch log. Description or commentary is saved as a private artist note.</p></div></div><div class="migration-map-grid"><?php foreach(migration_fields() as $field=>$label):?><label><span><?=h($label)?><?=$field==='title'?' <b>Required</b>':''?></span><select name="mapping[<?=h($field)?>]"><option value="">Not in this spreadsheet</option><?php foreach($headers as $header):if($header==='')continue;?><option value="<?=h($header)?>"<?=($mapping[$field]??'')===$header?' selected':''?>><?=h($header)?></option><?php endforeach?></select></label><?php endforeach?></div></section><aside><p class="eyebrow">SOURCE PREVIEW</p><div class="migration-raw-preview"><?php foreach(array_slice($rows,0,3) as $row):$raw=json_decode((string)$row['raw_json'],true)?:[];?><article><strong>Row <?=(int)$row['source_row_number']?></strong><?php foreach(array_slice($raw,0,5,true) as $name=>$value):?><p><span><?=h($name)?></span><?=h($value!==''?$value:'—')?></p><?php endforeach?></article><?php endforeach?></div><button class="button" type="submit">Build the safe preview</button><small>No artwork records will be created at this step.</small></aside></form><?php
}

function render_migration_review(array $batch,array $rows): void
{
    ?><section class="migration-counts"><div><strong><?=(int)$batch['total_rows']?></strong><span>Rows read</span></div><div><strong><?=(int)$batch['ready_rows']?></strong><span>Ready to import</span></div><div><strong><?=(int)$batch['duplicate_rows']?></strong><span>Duplicates skipped</span></div><div><strong><?=(int)$batch['attention_rows']?></strong><span>Need attention</span></div></section><section class="migration-review"><div class="migration-section-head"><div><p class="eyebrow"><?=in_array($batch['status'],['completed','undone'],true)?'BATCH REPORT':'PREVIEW BEFORE COMMIT'?></p><h2><?=in_array($batch['status'],['completed','undone'],true)?'What happened':'Exactly what Museum.Studio will do'?></h2><p>Every imported work stays a private draft. Rows with a matching inventory number or title and year are skipped, never overwritten.</p></div><a class="button button--secondary" href="<?=h(url('migrations',['batch'=>$batch['batch_token'],'download'=>'report']))?>">Download row report</a></div><div class="migration-table" role="table"><div class="migration-table-row migration-table-head" role="row"><span>Row</span><span>Artwork</span><span>What will happen</span><span>Images</span></div><?php foreach($rows as $row):$n=json_decode((string)($row['normalized_json']??'{}'),true)?:[];$issues=json_decode((string)($row['validation_json']??'[]'),true)?:[];$status=(string)$row['result_status'];?><article class="migration-table-row is-<?=h($status)?>" role="row"><span><b>#<?=(int)$row['source_row_number']?></b></span><span><strong><?=h($n['title']??'Untitled row')?></strong><small><?=h(($n['inventory_id']??'')!==''?$n['inventory_id']:'New Museum.Studio reference')?><?=!empty($n['year_created'])?' · '.(int)$n['year_created']:''?></small></span><span><b><?=h(match($status){'duplicate'=>'Skip duplicate','error'=>'Cannot import','imported'=>'Imported','skipped'=>'Skipped','undone'=>'Removed by undo',default=>'Create private draft'})?></b><?php foreach($issues as $issue):?><small><?=h($issue)?></small><?php endforeach?></span><span><?=count($n['images']??[])?> matched<?php foreach(array_slice($n['images']??[],0,3) as $image):?><small title="<?=h($image['original']??'')?>"><?=h($image['original']??'')?></small><?php endforeach?></span></article><?php endforeach?></div><?php if((string)$batch['status']==='reviewed'):?><form method="post" action="<?=h(url('migrations',['batch'=>$batch['batch_token']]))?>"><?=csrf_field()?><input type="hidden" name="migration_action" value="commit"><input type="hidden" name="batch_token" value="<?=h($batch['batch_token'])?>"><button class="button" type="submit"<?=(int)$batch['ready_rows']<1?' disabled':''?>>Import <?=((int)$batch['ready_rows'])?> private draft<?=((int)$batch['ready_rows']===1?'':'s')?></button><small>This import is recorded as one reversible batch.</small></form><?php elseif((string)$batch['status']==='completed'):?><div class="migration-complete-actions"><a class="button" href="<?=h(url('artworks'))?>">View imported works</a><form method="post" action="<?=h(url('migrations',['batch'=>$batch['batch_token']]))?>"><?=csrf_field()?><input type="hidden" name="migration_action" value="undo"><input type="hidden" name="import_name" value="<?=h((string)$batch['source_filename'])?>"><input type="hidden" name="batch_token" value="<?=h($batch['batch_token'])?>"><button class="button button--secondary" type="submit">Undo this batch</button></form></div><?php endif?></section><?php
}
