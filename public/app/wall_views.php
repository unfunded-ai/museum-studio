<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';

function public_wall_view_link(array $artwork, array $extra = []): string
{
    $studioSlug = public_context_studio_slug();
    $studio = $studioSlug !== '' ? ['studio' => $studioSlug] : [];
    return url('public-wall-view', $studio + ['artwork' => (int) ($artwork['id'] ?? 0)] + $extra);
}

function wall_view_token_link(string $token): string
{
    // The token is the sole collector credential; never add studio or artwork
    // identifiers that would make private saved views enumerable.
    return url('public-wall-view', ['token' => $token]);
}

function wall_view_eligible_artworks(int $studioId): array
{
    $statement = db()->prepare(
        "SELECT a.id,a.studio_id,a.is_sample,a.title,a.slug,a.height,a.width,a.dimension_unit,im.storage_path primary_image
         FROM artworks a
         JOIN artwork_images im ON im.artwork_id=a.id AND im.sort_order=0 AND im.is_public=1
         WHERE a.studio_id=:studio_id
           AND a.is_sample=0
           AND a.deleted_at IS NULL
           AND a.record_status='published'
           AND a.public_site_visible=1
           AND a.catalogue_status='active'
           AND a.height IS NOT NULL AND a.height>0
           AND a.width IS NOT NULL AND a.width>0"
        . (function_exists('public_plan_hidden_filter') ? public_plan_hidden_filter($studioId, 'a.') : '') .
        " ORDER BY a.updated_at DESC,a.id DESC"
    );
    $statement->execute(['studio_id' => $studioId]);
    return array_values(array_filter($statement->fetchAll(),static fn(array $art):bool=>!sample_artwork_is_sample($art)));
}

function wall_view_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $statement = db()->prepare(
        "SELECT wv.*,a.title primary_artwork_title,a.slug primary_artwork_slug,
                s.id studio_id,s.name studio_name,s.slug studio_slug,s.owner_user_id,s.account_kind,u.display_name
         FROM artwork_wall_views wv
         JOIN artworks a ON a.id=wv.primary_artwork_id AND a.studio_id=wv.studio_id AND a.deleted_at IS NULL AND a.is_sample=0
         JOIN studios s ON s.id=wv.studio_id AND s.status='active'
         JOIN users u ON u.id=s.owner_user_id
         WHERE wv.public_token=:token LIMIT 1"
    );
    $statement->execute(['token' => $token]);
    $view = $statement->fetch();
    if(is_array($view)&&sample_artwork_has_sample_media(db(),(int)$view['studio_id'],(int)$view['primary_artwork_id']))return null;
    if (is_array($view)) $view['display_name'] = account_scoped_display_name($view);
    return is_array($view) ? $view : null;
}

function store_wall_view_room_image(int $studioId, string $token, array $file): array
{
    $upload = normalize_upload($file);
    $stored = media_store_uploaded_image($studioId, 'wall-views/' . $token, $upload);
    return ['path' => $stored['path'], 'mime' => $stored['mime'], 'name' => $upload['name']];
}

function create_wall_view(array $studio, array $artwork): never
{
    verify_csrf();
    $file = (array) ($_FILES['room_image'] ?? []);
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Choose a photograph of your wall.');
    }
    $token = studio_token();
    $stored = null;
    try {
        $stored = store_wall_view_room_image((int) $studio['id'], $token, $file);
        $now = gmdate('Y-m-d H:i:s');
        db()->prepare('INSERT INTO artwork_wall_views (studio_id,primary_artwork_id,public_token,room_image_path,room_image_mime,room_image_name,measurement_unit,created_at,updated_at) VALUES (:studio_id,:artwork_id,:token,:path,:mime,:name,:unit,:created_at,:updated_at)')->execute([
            'studio_id' => (int) $studio['id'], 'artwork_id' => (int) $artwork['id'], 'token' => $token,
            'path' => $stored['path'], 'mime' => $stored['mime'], 'name' => $stored['name'], 'unit' => 'in',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        audit_event('wall_view.created', null, (int) $studio['id'], ['wall_view_id' => (int) db()->lastInsertId(), 'artwork_id' => (int) $artwork['id']]);
    } catch (Throwable $exception) {
        if (is_array($stored)) media_discard_uncommitted(db(), (int) $studio['id'], (string) $stored['path'], 'wall-view-create-rolled-back');
        throw $exception;
    }
    redirect(wall_view_token_link($token));
}

function wall_view_number(mixed $value, string $label): float
{
    if (!is_int($value) && !is_float($value) && !is_string($value)) throw new InvalidArgumentException($label . ' is invalid.');
    $number = filter_var($value, FILTER_VALIDATE_FLOAT);
    if ($number === false || !is_finite((float) $number)) throw new InvalidArgumentException($label . ' is invalid.');
    return (float) $number;
}

function wall_view_normalized_point(mixed $value, string $label): array
{
    if (!is_array($value)) throw new InvalidArgumentException($label . ' is missing.');
    $x = wall_view_number($value['x'] ?? null, $label . ' horizontal position');
    $y = wall_view_number($value['y'] ?? null, $label . ' vertical position');
    if ($x < 0 || $x > 1 || $y < 0 || $y > 1) throw new InvalidArgumentException($label . ' falls outside the photograph.');
    return ['x' => round($x, 6), 'y' => round($y, 6)];
}

function save_wall_view(array $view): never
{
    verify_csrf();
    $measurement = wall_view_number($_POST['wall_measurement'] ?? null, 'Wall measurement');
    if ($measurement <= 0 || $measurement > 100000) throw new InvalidArgumentException('Enter a wall measurement greater than zero.');
    $unit = in_array($_POST['measurement_unit'] ?? '', ['in', 'cm'], true) ? (string) $_POST['measurement_unit'] : '';
    if ($unit === '') throw new InvalidArgumentException('Choose inches or centimetres.');
    $calibrationInput = json_decode((string) ($_POST['calibration_json'] ?? ''), true);
    if (!is_array($calibrationInput)) throw new InvalidArgumentException('Mark both ends of the wall measurement on the photograph.');
    $calibration = [
        'start' => wall_view_normalized_point($calibrationInput['start'] ?? null, 'First measurement point'),
        'end' => wall_view_normalized_point($calibrationInput['end'] ?? null, 'Second measurement point'),
    ];
    $distance = hypot($calibration['end']['x'] - $calibration['start']['x'], $calibration['end']['y'] - $calibration['start']['y']);
    if ($distance < 0.01) throw new InvalidArgumentException('Place the two measurement points farther apart.');
    $placementInput = json_decode((string) ($_POST['placements_json'] ?? ''), true);
    if (!is_array($placementInput) || $placementInput === []) throw new InvalidArgumentException('Place at least one artwork on the wall.');
    if (count($placementInput) > 4) throw new InvalidArgumentException('Compare no more than four works at once.');
    $eligible = wall_view_eligible_artworks((int) $view['studio_id']);
    $eligibleIds = array_fill_keys(array_map(static fn(array $art): int => (int) $art['id'], $eligible), true);
    $placements = [];
    foreach ($placementInput as $placement) {
        if (!is_array($placement)) throw new InvalidArgumentException('One artwork placement is invalid.');
        $artworkId = (int) ($placement['artwork_id'] ?? 0);
        if (!isset($eligibleIds[$artworkId])) throw new InvalidArgumentException('One selected work is no longer available on this website.');
        $position = wall_view_normalized_point($placement, 'Artwork position');
        $placements[$artworkId] = ['artwork_id' => $artworkId, 'x' => $position['x'], 'y' => $position['y']];
    }
    $placements = array_values($placements);
    $now = gmdate('Y-m-d H:i:s');
    db()->prepare('UPDATE artwork_wall_views SET wall_measurement=:measurement,measurement_unit=:unit,calibration_json=:calibration,placements_json=:placements,saved_at=:saved_at,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
        'measurement' => number_format($measurement, 2, '.', ''), 'unit' => $unit,
        'calibration' => json_encode($calibration, JSON_THROW_ON_ERROR),
        'placements' => json_encode($placements, JSON_THROW_ON_ERROR),
        'saved_at' => $now, 'updated_at' => $now, 'id' => (int) $view['id'], 'studio_id' => (int) $view['studio_id'],
    ]);
    audit_event('wall_view.saved', null, (int) $view['studio_id'], ['wall_view_id' => (int) $view['id'], 'artwork_count' => count($placements)]);
    flash('success', 'Your wall view is saved. You can now include it with your inquiry.');
    redirect(wall_view_token_link((string) $view['public_token']));
}

function render_wall_view_upload(array $studio, array $artwork): void
{
    render_public_head('See ' . (string) $artwork['title'] . ' on your wall', $studio, ['private' => true]);
    ?>
    <main class="wall-view-start">
      <header><a href="<?=h(public_artwork_link($artwork))?>">&larr; Back to <?=h($artwork['title'])?></a><span><?=h(strtoupper((string)$studio['name']))?></span></header>
      <section class="wall-view-intro">
        <div><p class="wall-view-kicker">SEE IT ON YOUR WALL</p><h1>Try <?=h($artwork['title'])?> in your room.</h1><p>Upload a straight-on photograph of the wall. On the next screen, mark one distance you know and the work will appear at its real scale.</p></div>
        <?php if(!empty($artwork['images'][0]['storage_path'])): ?><img src="<?=h(public_versioned_image_url((string)$artwork['images'][0]['storage_path'],$artwork['updated_at']??''))?>" alt="<?=h((string)$artwork['title'])?>"><?php endif ?>
      </section>
      <?php render_flashes(); ?>
      <form class="wall-view-upload" method="post" enctype="multipart/form-data" action="<?=h(public_wall_view_link($artwork))?>">
        <?=csrf_field()?>
        <input type="hidden" name="wall_view_action" value="upload">
        <label><span>Photograph of your wall</span><small>JPG, PNG, WebP, HEIC or HEIF. Maximum 10 MB.</small><input type="file" name="room_image" required accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif"></label>
        <button type="submit">Upload room photograph</button>
      </form>
      <p class="wall-view-privacy">Your photograph is stored behind a private, unlisted link. It is shared with the artist only if you include it with an inquiry.</p>
    </main></body></html><?php
}

function render_wall_view_editor(array $view): void
{
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $studio = ['id' => $view['studio_id'], 'name' => $view['studio_name'], 'display_name' => $view['display_name'], 'slug' => $view['studio_slug']];
    $GLOBALS['public_studio_slug'] = (string) $view['studio_slug'];
    $artworks = wall_view_eligible_artworks((int) $view['studio_id']);
    $primary = null;
    foreach ($artworks as $artwork) if ((int) $artwork['id'] === (int) $view['primary_artwork_id']) $primary = $artwork;
    if (!$primary) { http_response_code(404); echo 'This artwork is no longer available for a wall view.'; return; }
    $calibration = json_decode((string) ($view['calibration_json'] ?? ''), true);
    $placements = json_decode((string) ($view['placements_json'] ?? ''), true);
    if (!is_array($placements)) $placements = [];
    render_public_head('See it on your wall', $studio, ['private' => true, 'document_title' => 'Private wall view']);
    ?>
    <main class="wall-view-app" data-wall-view data-artworks="<?=h(json_encode($artworks, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_TAG))?>" data-calibration="<?=h(json_encode($calibration, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_TAG))?>" data-placements="<?=h(json_encode($placements, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_TAG))?>" data-primary-artwork="<?=(int)$view['primary_artwork_id']?>">
      <header class="wall-view-head"><div><a href="<?=h(public_artwork_link($primary))?>">&larr; Back to artwork</a><h1>See it on your wall</h1></div><span>PRIVATE VIEW</span></header>
      <?php render_flashes(); ?>
      <div class="wall-view-layout">
        <section class="wall-view-stage-panel">
          <div class="wall-view-stage" data-wall-stage>
            <img class="wall-view-room" src="<?=h(media_wall_view_url($view, true))?>" alt="Your uploaded room" data-wall-room>
            <svg class="wall-view-calibration" data-wall-calibration aria-hidden="true"><line></line><circle data-point="start"></circle><circle data-point="end"></circle></svg>
            <div class="wall-view-placements" data-wall-placements></div>
          </div>
          <p class="wall-view-stage-help" data-wall-instruction>Click the two ends of a distance you know on the wall.</p>
        </section>
        <aside class="wall-view-controls">
          <section><span class="wall-view-step">01 / SCALE</span><h2>Mark one known distance</h2><p>Click one end and then the other on the photograph. Enter the real distance between those points.</p><div class="wall-view-measure"><input type="number" min="0.01" max="100000" step="0.01" value="<?=h($view['wall_measurement']!==null?decimal_display($view['wall_measurement']):'')?>" placeholder="e.g. 80" data-wall-measurement><select data-wall-unit><option value="in"<?=$view['measurement_unit']==='in'?' selected':''?>>inches</option><option value="cm"<?=$view['measurement_unit']==='cm'?' selected':''?>>centimetres</option></select></div><button type="button" class="wall-view-secondary" data-wall-reset>Mark the distance again</button></section>
          <section><span class="wall-view-step">02 / WORKS</span><h2>Compare on the wall</h2><p>Add up to four works. Their size is fixed by the measurement; drag them into position.</p><div class="wall-view-work-list">
            <?php foreach($artworks as $artwork): ?><button type="button" data-wall-toggle="<?=(int)$artwork['id']?>"><img src="<?=h(public_versioned_image_url((string)$artwork['primary_image'],$artwork['updated_at']??''))?>" alt=""><span><strong><?=h((string)$artwork['title'])?></strong><small><?=h(decimal_display($artwork['height']).' × '.decimal_display($artwork['width']).' '.$artwork['dimension_unit'])?></small></span><b data-toggle-label>Add</b></button><?php endforeach ?>
          </div></section>
          <form method="post" action="<?=h(wall_view_token_link((string)$view['public_token']))?>" data-wall-save>
            <?=csrf_field()?>
            <input type="hidden" name="wall_view_action" value="save"><input type="hidden" name="wall_measurement" data-save-measurement><input type="hidden" name="measurement_unit" data-save-unit><input type="hidden" name="calibration_json" data-save-calibration><input type="hidden" name="placements_json" data-save-placements>
            <button type="submit" class="wall-view-save">Save wall view</button>
          </form>
          <?php if(!empty($view['saved_at'])): ?><a class="wall-view-inquire" href="<?=h(public_artwork_link($primary,['inquire'=>1,'wall_view'=>(string)$view['public_token']]))?>"><span>Include with an inquiry</span><small>The artist will receive this private room view with your message.</small></a><?php endif ?>
        </aside>
      </div>
    </main>
    <?php /* Studio's own popup for the one question on this page, never the browser's (owner, 24 October 2026). */ ?>
    <link rel="stylesheet" href="<?=h(asset_url('assets/destructive-alert-dialog.css'))?>">
    <script src="<?=h(asset_url('assets/destructive-alert-dialog.js'))?>" defer></script>
    <script src="<?=h(asset_url('assets/wall-view.js'))?>" defer></script></body></html><?php
}

function render_public_wall_view(): void
{
    $token = trim((string) ($_GET['token'] ?? ''));
    if ($token !== '') {
        $view = wall_view_by_token($token);
        if (!$view) { http_response_code(404); echo 'Wall view not found.'; return; }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['wall_view_action'] ?? '') === 'save') save_wall_view($view);
        render_wall_view_editor($view);
        return;
    }
    $studio = public_studio();
    if (!$studio) { http_response_code(404); echo 'Artwork not found.'; return; }
    $artwork = public_artwork((int) $studio['id'], max(0, (int) ($_GET['artwork'] ?? 0)));
    if (!$artwork || empty($artwork['images'][0]) || (float) ($artwork['height'] ?? 0) <= 0 || (float) ($artwork['width'] ?? 0) <= 0) {
        http_response_code(404);
        render_public_head('Wall view unavailable', $studio, ['private' => true]);
        echo '<main class="gallery-shell"><p>This work cannot be placed to scale until its image and dimensions are available.</p></main></body></html>';
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['wall_view_action'] ?? '') === 'upload') create_wall_view($studio, $artwork);
    render_wall_view_upload($studio, $artwork);
}
