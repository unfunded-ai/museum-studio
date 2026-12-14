<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/ui_text.php';
require_once __DIR__ . '/sample_media_provenance.php';

const ARTWORK_IMAGE_LIMIT = 6;
const ARTWORK_IMAGE_MAX_BYTES = 10 * 1024 * 1024;
const ARTWORK_IMAGES_TOTAL_MAX_BYTES = 28 * 1024 * 1024;
require_once __DIR__.'/artwork_order.php';
require_once __DIR__.'/artwork_sale_state.php';
require_once __DIR__.'/studio_formats.php';

function list_artworks(int $studioId): array
{
    $query = db()->prepare(
        "SELECT a.id, a.inventory_id, a.title, a.category, a.year_created, a.height, a.width, a.depth, a.dimension_unit,
                a.is_sample, a.medium_materials, a.price_minor, a.shipping_cost_minor, a.currency_code, a.record_status, a.availability_status, a.public_site_visible, a.sort_order, a.created_at,
                i.storage_path AS primary_image
         FROM artworks a
         LEFT JOIN artwork_images i ON i.artwork_id = a.id AND i.sort_order = 0
         WHERE a.studio_id = :studio_id AND a.deleted_at IS NULL
         ORDER BY CASE WHEN a.sort_order=0 THEN 0 ELSE 1 END, a.sort_order, a.created_at DESC, a.id DESC"
    );
    $query->execute(['studio_id' => $studioId]);
    return $query->fetchAll();
}

function handle_artworks_page(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    verify_csrf();
    require_capability($user,'artworks.manage');
    try {
        $ids=artwork_order_ids($_POST['artwork_order']??null);
        $version=$_POST['artwork_order_version']??'';
        if (!is_string($version)) throw new InvalidArgumentException('Reload Your works before saving the order.');
        save_artwork_order(db(),(int)$user['studio_id'],$ids,$version);
    } catch (InvalidArgumentException $error) {
        flash('error',$error->getMessage());redirect(url('artworks'));
    } catch (Throwable $error) {
        flash('error','The order could not be confirmed. Reload Your works to check it before trying again.');redirect(url('artworks'));
    }
    flash('success','The website running order was saved.');redirect(url('artworks'));
}

/**
 * True only when the contact exists and belongs to this studio. Every save
 * that takes a contact number from a form must pass this check first (#555).
 */
function studio_owns_contact(int $studioId, int $contactId): bool
{
    if ($studioId < 1 || $contactId < 1) return false;
    $q = db()->prepare('SELECT 1 FROM contacts WHERE id=:id AND studio_id=:studio_id LIMIT 1');
    $q->execute(['id' => $contactId, 'studio_id' => $studioId]);
    return (bool) $q->fetchColumn();
}

function get_artwork(int $studioId, int $artworkId): ?array
{
    $query = db()->prepare('SELECT * FROM artworks WHERE id = :id AND studio_id = :studio_id AND deleted_at IS NULL LIMIT 1');
    $query->execute(['id' => $artworkId, 'studio_id' => $studioId]);
    $artwork = $query->fetch();
    if (!$artwork) {
        return null;
    }

    $images = db()->prepare(
        'SELECT id, image_role, sort_order, storage_path, original_name, mime_type,
                size_bytes, pixel_width, pixel_height, is_public
         FROM artwork_images
         WHERE artwork_id = :artwork_id
         ORDER BY sort_order ASC, id ASC'
    );
    $images->execute(['artwork_id' => $artworkId]);
    $artwork['images'] = $images->fetchAll();
    return $artwork;
}

/** Move a work into the owner-approved 30-day recovery folder. */
function delete_artwork_record(array $user, array $artwork): void
{
    $pdo = db();
    $artworkId = (int) $artwork['id'];
    $studioId = (int) $user['studio_id'];
    $pdo->beginTransaction();
    try {
        $locked = $pdo->prepare('SELECT * FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NULL LIMIT 1 FOR UPDATE');
        $locked->execute([$artworkId, $studioId]);
        $current = $locked->fetch();
        if (!is_array($current)) throw new InvalidArgumentException('That work is no longer available.');

        $sales = $pdo->prepare('SELECT COUNT(*) FROM sales WHERE artwork_id=? AND studio_id=?');
        $sales->execute([$artworkId, $studioId]);
        if ((int) $sales->fetchColumn() > 0) throw new InvalidArgumentException('This work has a sale recorded against it, so it cannot be removed. Archive it instead.');
        $historical = $pdo->prepare('SELECT COUNT(*) FROM commission_requests WHERE artwork_id=? AND studio_id=?');
        $historical->execute([$artworkId, $studioId]);
        if ((int) $historical->fetchColumn() > 0) throw new InvalidArgumentException('This work is connected to a retained historical record, so it cannot be removed. Archive it instead.');
        $rentals = $pdo->prepare('SELECT COUNT(*) FROM gallery_rental_items WHERE artwork_id=? AND studio_id=?');
        $rentals->execute([$artworkId, $studioId]);
        if ((int) $rentals->fetchColumn() > 0) throw new InvalidArgumentException('This work is connected to a gallery rental, so it cannot be removed. Archive it instead.');
        $studioRentals = $pdo->prepare('SELECT COUNT(*) FROM studio_rental_items WHERE artwork_id=? AND studio_id=?');
        $studioRentals->execute([$artworkId, $studioId]);
        if ((int) $studioRentals->fetchColumn() > 0) throw new InvalidArgumentException(t('rentals.error.delete', 'This work has been on a rental, so it cannot be removed. Archive it instead.'));
        $documents = $pdo->prepare('SELECT COUNT(*) FROM sale_documents WHERE artwork_id=? AND studio_id=? AND sale_id IS NOT NULL');
        $documents->execute([$artworkId, $studioId]);
        if ((int) $documents->fetchColumn() > 0) throw new InvalidArgumentException('Paperwork has been issued to a collector for this work, so it cannot be removed.');
        $checkouts = $pdo->prepare("SELECT COUNT(*) FROM payment_checkouts WHERE artwork_id=? AND studio_id=? AND checkout_state IN ('created','pending') AND payment_state='pending' AND expires_at>UTC_TIMESTAMP()");
        $checkouts->execute([$artworkId, $studioId]);
        if ((int) $checkouts->fetchColumn() > 0) throw new InvalidArgumentException('A collector is currently checking out this work. Wait for that checkout to finish or expire before removing it.');

        $deletedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $purgeAfter = artwork_recovery_deadline($deletedAt);
        $pdo->prepare("UPDATE private_prices SET status='withdrawn',updated_at=? WHERE artwork_id=? AND studio_id=? AND status IN ('draft','active')")
            ->execute([$deletedAt->format('Y-m-d H:i:s'), $artworkId, $studioId]);
        $pdo->prepare("UPDATE artwork_ai_drafts SET output_json=NULL,status='discarded',response_id=NULL WHERE artwork_id=? AND studio_id=?")->execute([$artworkId, $studioId]);
        $update = $pdo->prepare("UPDATE artworks SET record_status='draft',catalogue_status='archived',availability_status='not_for_sale',public_site_visible=0,published_at=NULL,deleted_at=?,deleted_by_user_id=?,delete_purge_after=?,updated_at=? WHERE id=? AND studio_id=? AND deleted_at IS NULL");
        $update->execute([$deletedAt->format('Y-m-d H:i:s'), (int) $user['id'], $purgeAfter->format('Y-m-d H:i:s'), $deletedAt->format('Y-m-d H:i:s'), $artworkId, $studioId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Artwork recovery move lost its lock.');
        audit_event_required($pdo, 'artwork.deleted', (int) $user['id'], $studioId, [
            'artwork_id' => $artworkId,
            'before' => ['record_status' => $current['record_status'], 'catalogue_status' => $current['catalogue_status'], 'availability_status' => $current['availability_status'], 'public_site_visible' => (int) $current['public_site_visible']],
            'purge_after' => $purgeAfter->format('Y-m-d H:i:s'),
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function create_artwork_record(array $user, array $input, array $files): int
{
    $validatedFiles = validate_artwork_images($files, false);
    $pdo = db();
    $storedPaths = [];
    $pdo->beginTransaction();

    try {
        $inventoryId = next_inventory_id($pdo, (int) $user['studio_id']);
        $now = gmdate('Y-m-d H:i:s');
        $statement = $pdo->prepare(
            'INSERT INTO artworks (
                studio_id, created_by_user_id, inventory_id, title, category, year_created,
                height, width, depth, dimension_unit, medium_materials, support_materials,
                edition_text, weight, weight_unit, price_minor, currency_code, concept_note,
                ai_guidance, record_status, created_at, updated_at
             ) VALUES (
                :studio_id, :created_by_user_id, :inventory_id, :title, :category, :year_created,
                :height, :width, :depth, :dimension_unit, :medium_materials, :support_materials,
                :edition_text, :weight, :weight_unit, :price_minor, :currency_code, :concept_note,
                :ai_guidance, :record_status, :created_at, :updated_at
             )'
        );
        $statement->execute([
            'studio_id' => (int) $user['studio_id'],
            'created_by_user_id' => (int) $user['id'],
            'inventory_id' => $inventoryId,
            'title' => trim((string) $input['title']),
            'category' => (string) $input['category'],
            'year_created' => (int) $input['year_created'],
            'height' => nullable_decimal($input['height'] ?? null),
            'width' => nullable_decimal($input['width'] ?? null),
            'depth' => nullable_decimal($input['depth'] ?? null),
            'dimension_unit' => in_array($input['dimension_unit'] ?? '', ['in', 'cm'], true) ? $input['dimension_unit'] : 'in',
            'medium_materials' => trim((string) $input['medium_materials']),
            'support_materials' => nullable_text($input['support_materials'] ?? null),
            'edition_text' => nullable_text($input['edition_text'] ?? null),
            'weight' => nullable_decimal($input['weight'] ?? null),
            'weight_unit' => nullable_text($input['weight_unit'] ?? null),
            'price_minor' => trim((string) ($input['price'] ?? '')) === '' ? 0 : artwork_price_to_minor((string) $input['price']),
            'currency_code' => (string) $user['currency_code'],
            'concept_note' => nullable_text($input['concept_note'] ?? null),
            'ai_guidance' => nullable_text($input['ai_guidance'] ?? null),
            'record_status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $artworkId = (int) $pdo->lastInsertId();

        $extra = $pdo->prepare('UPDATE artworks SET series_text=:series,subject_text=:subject,style_tags=:styles,base_diameter=:base_diameter,secondary_size_text=:secondary_size WHERE id=:id AND studio_id=:studio_id');
        $extra->execute([
            'series'=>nullable_text($input['series_text']??null),'subject'=>nullable_text($input['subject_text']??null),'styles'=>nullable_text($input['style_tags']??null),
            'base_diameter'=>nullable_decimal($input['base_diameter']??null),'secondary_size'=>nullable_text($input['secondary_size_text']??null),'id'=>$artworkId,'studio_id'=>(int)$user['studio_id'],
        ]);

        foreach ($validatedFiles as $order => $file) {
            $stored = store_artwork_image((int) $user['studio_id'], $artworkId, $file);
            $storedPaths[] = $stored['path'];
            $image = $pdo->prepare(
                'INSERT INTO artwork_images (
                    artwork_id, image_role, sort_order, storage_path, original_name,
                    mime_type, size_bytes, pixel_width, pixel_height, is_public, created_at
                 ) VALUES (
                    :artwork_id, :image_role, :sort_order, :storage_path, :original_name,
                    :mime_type, :size_bytes, :pixel_width, :pixel_height, :is_public, :created_at
                 )'
            );
            $image->execute([
                'artwork_id' => $artworkId,
                'image_role' => $order === 0 ? 'primary' : 'additional',
                'sort_order' => $order,
                'storage_path' => $stored['path'],
                'original_name' => $file['name'],
                'mime_type' => $stored['mime'],
                'size_bytes' => $stored['size'],
                'pixel_width' => $stored['width'],
                'pixel_height' => $stored['height'],
                'is_public' => 1,
                'created_at' => $now,
            ]);
        }

        $pdo->commit();
        audit_event('artwork.created', (int) $user['id'], (int) $user['studio_id'], ['artwork_id' => $artworkId, 'inventory_id' => $inventoryId]);
        return $artworkId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($storedPaths as $path) media_discard_uncommitted($pdo, (int) $user['studio_id'], $path, 'artwork-create-rollback');
        throw $exception;
    }
}

function update_artwork_facts(array $user, int $artworkId, array $input, bool $preserveUnsubmitted = false): void
{
    $existing = get_artwork((int) $user['studio_id'], $artworkId);
    if ($existing === null) {
        throw new InvalidArgumentException('That artwork record was not found.');
    }

    $statement = db()->prepare(
        'UPDATE artworks SET
            title = :title, category = :category, year_created = :year_created,
            height = :height, width = :width, depth = :depth, dimension_unit = :dimension_unit,
            medium_materials = :medium_materials, support_materials = :support_materials,
            edition_text = :edition_text, weight = :weight, weight_unit = :weight_unit,
            price_minor = :price_minor, concept_note = :concept_note, ai_guidance = :ai_guidance,
            updated_at = :updated_at
         WHERE id = :id AND studio_id = :studio_id'
    );
    $statement->execute([
        'title' => trim((string) $input['title']),
        'category' => (string) $input['category'],
        'year_created' => (int) $input['year_created'],
        'height' => nullable_decimal($input['height'] ?? null),
        'width' => nullable_decimal($input['width'] ?? null),
        'depth' => nullable_decimal($input['depth'] ?? null),
        'dimension_unit' => in_array($input['dimension_unit'] ?? '', ['in', 'cm'], true) ? $input['dimension_unit'] : 'in',
        'medium_materials' => trim((string) $input['medium_materials']),
        'support_materials' => nullable_text($input['support_materials'] ?? null),
        'edition_text' => $preserveUnsubmitted && !array_key_exists('edition_text', $input) ? $existing['edition_text'] : nullable_text($input['edition_text'] ?? null),
        'weight' => $preserveUnsubmitted && !array_key_exists('weight', $input) ? $existing['weight'] : nullable_decimal($input['weight'] ?? null),
        'weight_unit' => $preserveUnsubmitted && !array_key_exists('weight_unit', $input)
            ? $existing['weight_unit']
            : (in_array($input['weight_unit'] ?? '', ['lb', 'kg'], true) ? $input['weight_unit'] : null),
        'price_minor' => $preserveUnsubmitted && !array_key_exists('price', $input)
            ? (int) $existing['price_minor']
            : (trim((string) ($input['price'] ?? '')) === '' ? 0 : artwork_price_to_minor((string) $input['price'])),
        'concept_note' => $preserveUnsubmitted && !array_key_exists('concept_note', $input) ? $existing['concept_note'] : nullable_text($input['concept_note'] ?? null),
        // The separate guidance box is gone. Its text is merged into the note
        // when the form is opened, so saving clears the old column. The column
        // itself stays, because records nobody has opened still hold text
        // there and the AI still reads it.
        'ai_guidance' => $preserveUnsubmitted && !array_key_exists('ai_guidance', $input) ? $existing['ai_guidance'] : nullable_text($input['ai_guidance'] ?? null),
        'updated_at' => gmdate('Y-m-d H:i:s'),
        'id' => $artworkId,
        'studio_id' => (int) $user['studio_id'],
    ]);

    audit_event('artwork.facts_updated', (int) $user['id'], (int) $user['studio_id'], ['artwork_id' => $artworkId]);
}

/**
 * Highest SO number any work of this studio holds (archived and deleted
 * included). With $lock the read is a locking current read, for use while
 * handing out a number.
 */
function highest_used_inventory_number(PDO $pdo, int $studioId, bool $lock = false): int
{
    $statement = $pdo->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(inventory_id, 4) AS UNSIGNED)), 0)
         FROM artworks WHERE studio_id = :studio_id AND inventory_id REGEXP '^SO-[0-9]{1,15}$'" . ($lock ? ' FOR UPDATE' : '')
    );
    $statement->execute(['studio_id' => $studioId]);
    return (int) $statement->fetchColumn();
}

function next_inventory_id(PDO $pdo, int $studioId): string
{
    $insert = $pdo->prepare(
        'INSERT INTO inventory_sequences (studio_id, `last_value`, updated_at)
         VALUES (:studio_id, 0, :updated_at)
         ON DUPLICATE KEY UPDATE studio_id = studio_id'
    );
    $insert->execute(['studio_id' => $studioId, 'updated_at' => gmdate('Y-m-d H:i:s')]);

    $select = $pdo->prepare('SELECT `last_value` FROM inventory_sequences WHERE studio_id = :studio_id FOR UPDATE');
    $select->execute(['studio_id' => $studioId]);
    $counter = (int) $select->fetchColumn();

    // Never hand out a number this studio already uses. Works copied in or
    // imported with their own SO numbers (archived and deleted included, the
    // unique key covers them) can be ahead of the counter. The counter row is
    // locked above, so two saves at once still take turns, and the read below
    // is a locking (current) read so a row committed just before it is seen
    // even by a caller that already read inside this transaction.
    $next = max($counter, highest_used_inventory_number($pdo, $studioId, true)) + 1;

    $update = $pdo->prepare('UPDATE inventory_sequences SET `last_value` = :last_value, updated_at = :updated_at WHERE studio_id = :studio_id');
    $update->execute(['last_value' => $next, 'updated_at' => gmdate('Y-m-d H:i:s'), 'studio_id' => $studioId]);

    return 'SO-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
}

function validate_artwork_input(array $input): array
{
    $errors = [];
    // Mixed Media was retired as a category on 2026-08-18. It described
    // materials rather than a kind of work, and a mixed media painting is a
    // painting. It is still accepted here so works already saved under it can
    // be edited and saved without being rejected. It is no longer offered as
    // a choice on any screen.
    $categories = ['Painting', 'Sculpture', 'Photography', 'Drawing', 'Collage', 'Mixed Media'];
    $year = (int) ($input['year_created'] ?? 0);

    $title = trim((string) ($input['title'] ?? ''));
    if ($title === '') {
        $errors[] = 'Enter the artwork title.';
    } elseif (mb_strlen($title) > 255) {
        $errors[] = 'Keep the artwork title to 255 characters or fewer.';
    }
    if (trim((string) ($input['category'] ?? '')) !== '' && !in_array($input['category'], $categories, true)) {
        $errors[] = 'Choose the kind of work.';
    }
    if (trim((string) ($input['year_created'] ?? '')) !== '' && ($year < 1000 || $year > ((int) gmdate('Y') + 1))) {
        $errors[] = 'Enter a valid artwork year.';
    }
    // A new record is a private draft, so every field below is checked only if
    // the artist actually gave it. Nothing here blocks saving a work that is
    // still just a title, and record_publish_missing() holds the real gate for
    // the moment it matters, which is publishing.
    foreach (['height' => 'height', 'width' => 'width'] as $field => $word) {
        if (trim((string) ($input[$field] ?? '')) === '') continue;
        $value = nullable_decimal($input[$field]);
        if ($value === null || (float) $value <= 0) $errors[] = 'Enter a valid ' . $word . ' or leave it blank.';
    }
    if (trim((string) ($input['depth'] ?? '')) !== '' && nullable_decimal($input['depth']) === null) {
        $errors[] = 'Enter a valid depth or leave it blank.';
    }
    $medium = trim((string) ($input['medium_materials'] ?? ''));
    if (mb_strlen($medium) > 1000) {
        $errors[] = 'Keep medium and materials to 1,000 characters or fewer.';
    }
    if (trim((string) ($input['price'] ?? '')) !== '') {
        try {
            if (artwork_price_to_minor((string) $input['price']) < 1) $errors[] = 'Enter an asking price greater than zero, or leave it blank for now.';
        } catch (InvalidArgumentException $priceError) {
            $errors[] = $priceError->getMessage();
        }
    }
    $weight = trim((string) ($input['weight'] ?? ''));
    if ($weight !== '' && nullable_decimal($weight) === null) {
        $errors[] = 'Enter a valid weight or leave it blank.';
    }
    if ($weight !== '' && !in_array($input['weight_unit'] ?? '', ['lb', 'kg'], true)) {
        $errors[] = 'Choose pounds or kilograms for the weight.';
    }
    $concept = trim((string) ($input['concept_note'] ?? ''));
    if (mb_strlen($concept) > 1200) {
        $errors[] = 'Keep the concept note to 1,200 characters or fewer.';
    }

    return $errors;
}

function artwork_image_refusal(string $name, string $reason): InvalidArgumentException
{
    $name = trim(basename(str_replace('\\', '/', $name)));
    if ($name === '') $name = t('artwork.image.unnamed', 'One picture');
    if (function_exists('mb_strlen') && mb_strlen($name) > 80) $name = mb_substr($name, 0, 77) . '...';
    return new InvalidArgumentException(t('artwork.image.refused', '{file} was not added. {reason} Remove it and add your pictures again.', ['file' => $name, 'reason' => $reason]));
}

/** Check one chosen picture. A refusal names the file so the artist knows which one to remove. */
function artwork_checked_upload(array $file): array
{
    try {
        $checked = normalize_upload($file);
    } catch (InvalidArgumentException $exception) {
        throw artwork_image_refusal((string) ($file['name'] ?? ''), $exception->getMessage());
    }
    $bytes = file_get_contents($checked['tmp_name']);
    if ($bytes !== false && sample_media_bytes_are_sample($bytes)) {
        throw new InvalidArgumentException(t('artwork.image.sample', "{file} is one of the app's sample pictures. Remove it and add your pictures again.", ['file' => $checked['name']]));
    }
    return $checked;
}

function validate_artwork_images(array $files, bool $requireOne = true): array
{
    $normalized = [];
    if (isset($files['primary_image']) && (int) ($files['primary_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $normalized[] = artwork_checked_upload($files['primary_image']);
    }

    $additional = $files['additional_images'] ?? null;
    if (is_array($additional) && isset($additional['name']) && is_array($additional['name'])) {
        foreach ($additional['name'] as $index => $name) {
            if ((int) ($additional['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $normalized[] = artwork_checked_upload([
                'name' => $name,
                'type' => $additional['type'][$index] ?? '',
                'tmp_name' => $additional['tmp_name'][$index] ?? '',
                'error' => $additional['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size' => $additional['size'][$index] ?? 0,
            ]);
        }
    }

    if ($requireOne && $normalized === []) {
        throw new InvalidArgumentException('Add a main image of the artwork.');
    }
    if (count($normalized) > ARTWORK_IMAGE_LIMIT) {
        throw new InvalidArgumentException('Six images is the maximum for one artwork.');
    }
    if (array_sum(array_column($normalized, 'size')) > ARTWORK_IMAGES_TOTAL_MAX_BYTES) {
        throw new InvalidArgumentException('The selected images must total 28 MB or less.');
    }

    return $normalized;
}

function normalize_upload(array $file): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException(upload_error_message($error));
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > ARTWORK_IMAGE_MAX_BYTES) {
        throw new InvalidArgumentException('Every image must be 10 MB or smaller.');
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('One image upload could not be verified.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'image/heic-sequence' => 'heic',
        'image/heif-sequence' => 'heif',
    ];
    if (!isset($allowed[$mime])) {
        throw new InvalidArgumentException('Use JPG, PNG, WebP, HEIC or HEIF image files.');
    }

    $width = null;
    $height = null;
    $dimensions = @getimagesize($tmp);
    if (is_array($dimensions)) {
        $width = (int) ($dimensions[0] ?? 0) ?: null;
        $height = (int) ($dimensions[1] ?? 0) ?: null;
        if ($width === null || $height === null || $width * $height > STUDIO_MEDIA_MAX_PIXELS || max($width, $height) > STUDIO_MEDIA_MAX_DIMENSION) {
            throw new InvalidArgumentException('Images must be no more than 40 megapixels or 12,000 pixels on one side.');
        }
    } elseif (!str_starts_with($mime, 'image/hei')) {
        throw new InvalidArgumentException('The selected file is not a readable image.');
    } elseif (!class_exists('Imagick') || !in_array('HEIC', Imagick::queryFormats('HEIC'), true)) {
        throw new InvalidArgumentException('HEIC is not supported by this server yet. Convert this image to JPG and try again.');
    }

    return [
        'name' => basename((string) ($file['name'] ?? 'artwork-image')),
        'tmp_name' => $tmp,
        'size' => $size,
        'mime' => $mime,
        'extension' => $allowed[$mime],
        'width' => $width,
        'height' => $height,
    ];
}

function store_artwork_image(int $studioId, int $artworkId, array $file): array
{
    return media_store_uploaded_image($studioId, 'artworks/' . $artworkId, $file);
}

function store_profile_photo(int $studioId, array $file): array
{
    $extension = strtolower((string) ($file['extension'] ?? ''));
    if (!in_array($extension, ['jpg', 'png', 'webp'], true)) {
        throw new InvalidArgumentException('Use a JPG, PNG or WebP profile photo.');
    }

    return media_store_uploaded_image($studioId, 'profile', $file);
}

function remove_profile_photo(int $studioId, string $relativePath): void
{
    $relativePath = ltrim(trim($relativePath), '/');
    if ($relativePath === '') {
        return;
    }

    $validPrivate = preg_match('~^private/' . $studioId . '/profile/[a-f0-9]{40}\.(?:jpg|png|webp)$~D', $relativePath) === 1;
    $validLegacy = preg_match('~^uploads/' . $studioId . '/profile/[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$~D', $relativePath) === 1;
    if (!$validPrivate && !$validLegacy) {
        throw new InvalidArgumentException('That profile photo does not belong to this studio.');
    }

    $reference = db()->prepare('SELECT COUNT(*) FROM artwork_images WHERE storage_path=:path');
    $reference->execute(['path' => $relativePath]);
    if ((int) $reference->fetchColumn() > 0) return;
    $path = media_absolute_path($relativePath);
    if (is_file($path) && !@unlink($path)) queue_media_cleanup(db(), $studioId, $relativePath, 'profile-photo-removal');
}

function nullable_decimal(mixed $value): ?string
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/', $value)) {
        return null;
    }
    return number_format((float) $value, 2, '.', '');
}

function nullable_text(mixed $value): ?string
{
    $value = trim((string) $value);
    return $value === '' ? null : $value;
}

function artwork_price_to_minor(string $value):int
{
    $whole=ltrim(explode('.',preg_replace('/[$,\s]/','',trim($value))??'')[0],'0');
    if(strlen($whole)>8)throw new InvalidArgumentException('Enter an artwork price below 100,000,000, or leave it blank for now.');
    return money_to_minor($value);
}

function money_to_minor(string $value): int
{
    $value = trim($value);
    if (str_contains($value, '-')) {
        throw new InvalidArgumentException('Money amounts cannot be negative.');
    }
    $clean = preg_replace('/[$,\s]/', '', $value) ?? '';
    if ($clean === '' || substr_count($clean, '.') > 1 || !preg_match('/^\d+(?:\.\d{0,2})?$/', $clean)) {
        throw new InvalidArgumentException('Invalid money value.');
    }
    [$whole, $fraction] = array_pad(explode('.', $clean, 2), 2, '');
    if (strlen(ltrim($whole, '0')) > 8) {
        throw new InvalidArgumentException('Enter an amount below 100,000,000.');
    }
    $fraction = str_pad($fraction, 2, '0');
    return ((int) $whole * 100) + (int) substr($fraction, 0, 2);
}

/**
 * An amount written the way the studio writes numbers (Settings, Selling):
 * $4,500.00, DKK 4.500,00 or SEK 4 500,00. A caller that already knows the
 * style, such as an issued invoice, passes it.
 */
function format_money(int $minor, string $currency, ?string $numberStyle = null): string
{
    $symbol = $currency === 'USD' ? '$' : $currency . ' ';
    $value = $symbol . number_format($minor / 100, 2);
    $numberStyle ??= studio_number_style();
    return studio_apply_number_style($value, (string) $numberStyle);
}

function upload_error_message(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'One image was larger than the server allows.',
        UPLOAD_ERR_PARTIAL => 'One image upload was interrupted. Try it again.',
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not store one image.',
        default => 'One image could not be uploaded.',
    };
}

/**
 * One time punctuation normalisation for artwork copy that was written before
 * the studio rule of commas and periods only. Titles are never touched.
 * Runs once, is idempotent, and only rewrites rows that actually contain the
 * characters being removed.
 */
function normalise_artwork_punctuation(array $user): void
{
    $studioId = (int) $user['studio_id'];
    if (studio_setting($studioId, 'punctuation_normalised', false) === true) {
        return;
    }

    $fields = ['catalog_caption', 'public_description', 'concept_note', 'public_specifications', 'medium_materials', 'support_materials', 'edition_text'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $select = $pdo->prepare('SELECT id, ' . implode(', ', $fields) . ' FROM artworks WHERE studio_id = :studio_id');
        $select->execute(['studio_id' => $studioId]);
        $rows = $select->fetchAll();
        $update = $pdo->prepare('UPDATE artworks SET ' . implode(', ', array_map(static fn (string $f): string => "$f = :$f", $fields)) . ', updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $changed = false;
            $params = ['id' => (int) $row['id'], 'studio_id' => $studioId, 'updated_at' => $now];
            foreach ($fields as $field) {
                $value = $row[$field];
                if (is_string($value) && (str_contains($value, '·') || str_contains($value, '—'))) {
                    $value = str_replace([' · ', ' — ', '·', '—'], [', ', ', ', ',', ','], $value);
                    $changed = true;
                }
                $params[$field] = $value;
            }
            if ($changed) {
                $update->execute($params);
            }
        }
        save_studio_setting($pdo, $studioId, 'punctuation_normalised', true);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Punctuation normalisation error: ' . $e->getMessage());
    }
}
