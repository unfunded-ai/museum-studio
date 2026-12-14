<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';

require_once __DIR__ . '/shipping_pricing.php';
require_once __DIR__ . '/artwork_sale_state.php';

/** Saved estimate only: buyer shipping charges are income; private costs are deducted. */
function render_record_proceeds(array $artwork): void
{
    $terms = artwork_shipping_pricing($artwork);
    $price = max(0, (int) $artwork['price_minor']);
    $charged = max(0, (int) ($terms['charge_minor'] ?? 0));
    $cost = max(0, (int) ($artwork['shipping_cost_minor'] ?? 0));
    $gross = $price + $charged;
    $keep = artwork_keep_minor($artwork);
    $basis = max($gross, $cost);
    $keepPercent = $basis > 0 ? round($keep / $basis * 100, 3) : 0;
    $currency = (string) $artwork['currency_code'];
    ?><section class="record-keep-detail record-proceeds">
      <h3>What you keep after shipping</h3>
      <dl class="record-proceeds-values">
        <div><dt>You keep</dt><dd><?= h(format_money($keep, $currency)) ?></dd></div>
        <?php if ($cost > 0): ?><div><dt>Shipping costs you</dt><dd><?= h(format_money($cost, $currency)) ?></dd></div><?php endif ?>
      </dl>
      <?php if ($basis > 0): ?><div class="record-proceeds-bar" aria-hidden="true">
        <?php if ($keep > 0): ?><i style="width:<?= $keepPercent ?>%"></i><?php endif ?>
        <?php if ($cost > 0): ?><b style="width:<?= 100 - $keepPercent ?>%"></b><?php endif ?>
      </div><?php endif ?>
      <p class="record-proceeds-note"><?= h(format_money($price, $currency)) ?> asking price<?php if ($charged > 0): ?> + <?= h(format_money($charged, $currency)) ?> shipping charged to the buyer<?php endif ?><?php if ($cost > 0): ?> − <?= h(format_money($cost, $currency)) ?> your shipping cost<?php else: ?>. No shipping cost deducted<?php endif ?>.</p>
      <?php if ($cost > $gross): ?><p class="record-proceeds-note">Your shipping cost exceeds the buyer total by <?= h(format_money($cost - $gross, $currency)) ?>.</p><?php endif ?>
      <p class="record-proceeds-note">Estimate from saved prices, before other fees.<?php if ($terms['mode'] === 'not_set'): ?> Buyer shipping is still to be agreed and is not included in this estimate.<?php endif ?></p>
    </section><?php
}

function handle_artwork_record(array $user, int $artworkId): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    verify_csrf();
    try {
        if (function_exists('studio_artwork_limit_lock')) studio_artwork_limit_lock((int)$user['studio_id']);
    } catch (InvalidArgumentException $busy) {
        flash('error', $busy->getMessage());
        redirect(url('artwork', ['id'=>$artworkId]));
        return;
    }
    $artwork = get_artwork((int) $user['studio_id'], $artworkId);
    if ($artwork === null) {
        return;
    }

    $section = (string) ($_POST['record_section'] ?? 'facts');
    $tab = (string) ($_POST['return_tab'] ?? $section);
    $now = gmdate('Y-m-d H:i:s');

    if($section==='delete'&&($_POST['confirm_artwork_delete']??'')!=='1'){
        flash('error','Tick the confirmation box before removing this artwork. Nothing was deleted.');
        redirect(url('artwork',['id'=>$artworkId,'tab'=>$tab]));
    }
    try{
        if(function_exists('optimistic_claim_artwork'))optimistic_claim_artwork(db(),(int)$user['studio_id'],$artworkId,optimistic_expected_version($_POST,'artwork_version'));
    }catch(OptimisticLockException $conflict){
        flash('error',$conflict->getMessage());
        redirect(url('artwork',['id'=>$artworkId,'tab'=>$tab]));
    }

    if(in_array($section,['ai_generate','ai_apply','ai_discard'],true)){
        try{
            artwork_ai_assert_artist($user);
            if($section==='ai_generate'){
                if(($_POST['ai_consent']??'')!=='1')throw new InvalidArgumentException('Choose Yes, finish my entry from the artwork page.');
                $note=trim((string)($_POST['concept_note']??''));
                if(preg_match_all('/[\p{L}\p{N}]+/u',$note,$noteWords)<10)throw new InvalidArgumentException('Write at least 10 words about the work so Museum.Studio can finish your entry.');
                if(mb_strlen($note)>1200)throw new InvalidArgumentException('Keep your note to 1,200 characters.');
                $key=(string)($_POST['ai_request_key']??'');
                if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new InvalidArgumentException('Reload the artwork before asking for a draft.');
                $prior=db()->prepare('SELECT id FROM artwork_ai_drafts WHERE studio_id=? AND request_key=?');$prior->execute([(int)$user['studio_id'],$key]);
                if(!$prior->fetchColumn()&&$note!==(string)($artwork['concept_note']??'')){
                    record_save_revision($user,$artwork,'Before updating the writing note');
                    db()->prepare('UPDATE artworks SET concept_note=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND studio_id=?')->execute([$note,$artworkId,(int)$user['studio_id']]);
                }
                artwork_ai_request($user,$artworkId,$key,true);
                flash('success','Your artwork is saved. Review the writing in the Words tab.');
            }elseif($section==='ai_apply'){
                artwork_ai_apply($user,$artworkId,(int)($_POST['draft_id']??0),$_POST);
                flash('success','The selected writing was saved. Your previous version is in History.');
            }else{
                artwork_ai_discard($user,$artworkId,(int)($_POST['draft_id']??0));
                flash('success','The AI draft was discarded. Your artwork writing is unchanged.');
            }
        }catch(Throwable $e){
            flash('error',$e instanceof InvalidArgumentException?$e->getMessage():'The writing request could not be completed. Reopen this artwork to see its saved state before trying again.');
        }
        redirect(url('artwork',['id'=>$artworkId,'tab'=>'words']));
    }

    try {
        if ($section === 'delete') {
            if (($_POST['confirm_artwork_delete'] ?? '') !== '1') {
                throw new InvalidArgumentException('Tick the confirmation box before removing this artwork. Nothing was deleted.');
            }
            delete_artwork_record($user, $artwork);
            flash('success', 'The work is in Recently deleted for 30 days. Its old offers are closed.');
            redirect(url('artworks'));
        }

        if ($section === 'duplicate') {
            $newId = duplicate_artwork_record($user, $artwork);
            record_history_add($user, $artworkId, 'duplicated', 'A new draft was made from this artwork.');
            flash('success', 'A private draft copy was created with its own inventory ID.');
            redirect(url('artwork', ['id' => $newId]));
        }

        if ($section === 'words') {
            record_validate_public_writing($_POST);
        }
        record_save_revision($user, $artwork, 'Before ' . str_replace('_', ' ', $section));

        if ($section === 'restore') {
            $revisionId = (int) ($_POST['revision_id'] ?? 0);
            record_restore_revision($user, $artworkId, $revisionId);
            record_history_add($user, $artworkId, 'revision_restored', 'An earlier version of the artwork record was restored.');
            flash('success', 'The earlier version was restored. The version you replaced was kept too.');
            redirect(url('artwork', ['id' => $artworkId, 'tab' => 'history']));
        }

        if ($section === 'reserve') {
            $statement = db()->prepare("UPDATE artworks SET availability_status='reserved', updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id");
            $statement->execute(['updated_at'=>$now,'id'=>$artworkId,'studio_id'=>(int)$user['studio_id']]);
            record_history_add($user, $artworkId, 'reserved', 'The artwork was placed on hold.');
            flash('success', 'The artwork is now being held.');
            redirect(url('artwork', ['id'=>$artworkId,'tab'=>'price']));
        }

        if ($section === 'publish') {
            $publish = (string) $artwork['record_status'] !== 'published';
            if ($publish) {
                $missing = record_publish_missing($artwork);
                if ($missing !== []) throw new InvalidArgumentException('Before publishing, complete: ' . implode(', ', $missing) . '.');
            }
            $statement = db()->prepare('UPDATE artworks SET record_status = :status, public_site_visible = :visible, published_at = :published_at, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute([
                'status' => $publish ? 'published' : 'draft',
                'visible' => $publish ? 1 : 0,
                'published_at' => $publish ? $now : null,
                'updated_at' => $now,
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            record_history_add($user, $artworkId, $publish ? 'published' : 'unpublished', $publish ? 'Published on the public gallery.' : 'Removed from the public gallery.');
            flash('success', $publish ? 'The artwork is now published.' : 'The artwork is now a private draft.');
            redirect(url('artwork', ['id' => $artworkId, 'tab' => $tab]));
        }

        if ($section === 'visibility') {
            $publish = (string) ($_POST['record_status'] ?? 'draft') === 'published';
            if ($publish) {
                $missing = record_publish_missing($artwork);
                if ($missing !== []) throw new InvalidArgumentException('Before publishing, complete: ' . implode(', ', $missing) . '.');
            }
            $statement = db()->prepare('UPDATE artworks SET record_status = :status, public_site_visible = :visible, published_at = :published_at, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute([
                'status' => $publish ? 'published' : 'draft',
                'visible' => $publish ? 1 : 0,
                'published_at' => $publish ? ($artwork['published_at'] ?: $now) : null,
                'updated_at' => $now,
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            record_history_add($user, $artworkId, $publish ? 'published' : 'unpublished', $publish ? 'Publication state changed to published.' : 'Publication state changed to draft.');
            flash('success', $publish ? 'The artwork is now published.' : 'The artwork is now a private draft.');
            redirect(url('artwork', ['id' => $artworkId, 'tab' => $tab]));
        }

        if ($section === 'facts') {
            $facts = [
                'title' => trim((string) ($_POST['title'] ?? '')),
                'category' => (string) ($_POST['category'] ?? ''),
                'year_created' => (int) ($_POST['year_created'] ?? 0),
                'height' => (string) ($_POST['height'] ?? ''),
                'width' => (string) ($_POST['width'] ?? ''),
                'depth' => (string) ($_POST['depth'] ?? ''),
                'dimension_unit' => (string) ($_POST['dimension_unit'] ?? 'in'),
                'medium_materials' => trim((string) ($_POST['medium_materials'] ?? '')),
                'support_materials' => trim((string) ($_POST['support_materials'] ?? '')),
            ];
            $errors = validate_artwork_input($facts);
            if ($errors !== []) {
                throw new InvalidArgumentException(implode(' ', $errors));
            }
            // Facts must not validate or rewrite fields owned by Price, Words,
            // or Selling. A new draft legitimately has no asking price yet.
            update_artwork_facts($user, $artworkId, $facts, true);
            $extra = db()->prepare('UPDATE artworks SET series_text = :series, subject_text = :subject, style_tags = :styles, edition_text = :edition WHERE id = :id AND studio_id = :studio_id');
            $extra->execute([
                'series' => nullable_text($_POST['series_text'] ?? null),
                'subject' => nullable_text($_POST['subject_text'] ?? null),
                'styles' => nullable_text($_POST['style_tags'] ?? null),
                'edition' => nullable_text(mb_substr(trim((string) ($_POST['edition_text'] ?? '')), 0, 120)),
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            flash('success', 'The artwork facts were saved.');
            record_history_add($user, $artworkId, 'facts_saved', 'Artwork facts were updated.');
        } elseif ($section === 'words') {
            $statement = db()->prepare('UPDATE artworks SET catalog_caption = :caption, public_description = :description, public_specifications = :specifications, keywords = :keywords, slug = :slug, seo_title = :seo_title, seo_description = :seo_description, visual_interpretation = :visual, warnings = :warnings, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute([
                'caption' => nullable_text(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['catalog_caption'] ?? ''))),
                'description' => nullable_text(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['public_description'] ?? ''))),
                'specifications' => json_encode(record_lines((string) ($_POST['public_specifications'] ?? '')), JSON_UNESCAPED_SLASHES),
                'keywords' => json_encode(record_csv((string) ($_POST['keywords'] ?? '')), JSON_UNESCAPED_SLASHES),
                'slug' => record_clean_slug($user, $artworkId, (string) ($_POST['slug'] ?? ''), (string) $artwork['title']),
                'seo_title' => nullable_text($_POST['seo_title'] ?? null),
                'seo_description' => nullable_text($_POST['seo_description'] ?? null),
                'visual' => nullable_text($_POST['visual_interpretation'] ?? null),
                'warnings' => json_encode(record_lines((string) ($_POST['warnings'] ?? '')), JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            flash('success', 'The artwork words were saved.');
            record_history_add($user, $artworkId, 'words_saved', 'Public writing and search text were updated.');
        } elseif ($section === 'price') {
            $shippingTerms = shipping_pricing_input($_POST, $artwork);
            // The boxes show the studio's number style (2.670,00), so read them back the same way.
            $priceRaw = studio_money_input_plain((string) ($_POST['price'] ?? ''));
            $priceMinor = $priceRaw === '' ? 0 : money_to_minor($priceRaw);
            $specialPriceMinor = trim((string) ($_POST['special_price'] ?? '')) === '' ? null : artwork_price_to_minor(studio_money_input_plain((string) $_POST['special_price']));
            $shippingMinor = trim((string) ($_POST['shipping_cost'] ?? '')) === '' ? 0 : money_to_minor(studio_money_input_plain((string) $_POST['shipping_cost']));
            $availability = in_array($_POST['availability_status'] ?? '', ['available', 'reserved', 'sold', 'not_for_sale', 'not_set'], true) ? (string) $_POST['availability_status'] : 'not_set';
            $openSale = artwork_open_sale((int)$user['studio_id'], $artworkId);
            if ($openSale && $availability !== ($openSale['status'] === 'paid' ? 'sold' : 'reserved')) {
                throw new InvalidArgumentException('This work has a sale. Manage its payment or cancellation in Sales before changing its availability.');
            }
            $purchaseMode = in_array($_POST['purchase_mode'] ?? '', ['site', 'arrangement'], true) ? (string) $_POST['purchase_mode'] : 'site';
            $catalogueStatus = in_array($_POST['catalogue_status'] ?? '', ['active', 'archived'], true) ? (string) $_POST['catalogue_status'] : 'active';
            $statement = db()->prepare('UPDATE artworks SET price_minor = :price, special_price_minor = :special_price, shipping_cost_minor = :shipping, shipping_price_mode = :shipping_mode, shipping_charge_minor = :shipping_charge, shipping_terms_note = :shipping_note, availability_status = :availability, purchase_mode = :purchase_mode, catalogue_status = :catalogue_status, public_site_visible = :visible, high_resolution_available = :high_resolution, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute([
                'price' => $priceMinor,
                'special_price' => $specialPriceMinor,
                'shipping' => $shippingMinor,
                'shipping_mode' => $shippingTerms['mode'], 'shipping_charge' => $shippingTerms['charge_minor'], 'shipping_note' => $shippingTerms['note'],
                'availability' => $availability,
                'purchase_mode' => $purchaseMode,
                'catalogue_status' => $catalogueStatus,
                'visible' => (string) $artwork['record_status'] === 'published' && isset($_POST['public_site_visible']) ? 1 : 0,
                'high_resolution' => isset($_POST['high_resolution_available']) ? 1 : 0,
                'updated_at' => $now,
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            if (function_exists('studio_artwork_save_place')) studio_artwork_save_place($user, $artworkId, $_POST);
            flash('success', 'Price and availability were saved.');
            record_history_add($user, $artworkId, 'price_saved', 'Price, availability or public visibility changed.');
        } elseif ($section === 'selling') {
            $packingType = in_array($_POST['packing_type'] ?? '', ['box', 'crate', 'tube'], true) ? (string) $_POST['packing_type'] : 'box';
            $weightRaw = trim((string) ($_POST['weight'] ?? ''));
            if ($weightRaw !== '' && nullable_decimal($weightRaw) === null) {
                throw new InvalidArgumentException('Enter a valid non-negative weight, or leave it blank.');
            }
            $baseDiameterRaw = trim((string) ($_POST['base_diameter'] ?? ''));
            if (array_key_exists('base_diameter', $_POST) && $baseDiameterRaw !== '' && nullable_decimal($baseDiameterRaw) === null) {
                throw new InvalidArgumentException('Enter a valid non-negative base diameter, or leave it blank.');
            }
            $statement = db()->prepare('UPDATE artworks SET packing_type = :packing_type, weight = :weight, weight_unit = :weight_unit, base_diameter = :base_diameter, panel_count = :panel_count, ready_to_hang = :ready_to_hang, decorative_frame = :decorative_frame, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute([
                'packing_type' => $packingType,
                'weight' => nullable_decimal($weightRaw),
                'weight_unit' => in_array($_POST['weight_unit'] ?? '', ['lb', 'kg'], true) ? (string) $_POST['weight_unit'] : 'lb',
                'base_diameter' => array_key_exists('base_diameter', $_POST) ? nullable_decimal($baseDiameterRaw) : ($artwork['base_diameter'] ?? null),
                'panel_count' => max(1, (int) ($_POST['panel_count'] ?? 1)),
                'ready_to_hang' => isset($_POST['ready_to_hang']) ? 1 : 0,
                'decorative_frame' => isset($_POST['decorative_frame']) ? 1 : 0,
                'updated_at' => $now,
                'id' => $artworkId,
                'studio_id' => (int) $user['studio_id'],
            ]);
            flash('success', 'Selling and shipping details were saved.');
            record_history_add($user, $artworkId, 'shipping_saved', 'Selling and shipping details were updated.');
        } elseif ($section === 'history') {
            $statement = db()->prepare('UPDATE artworks SET internal_notes = :notes, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
            $statement->execute(['notes' => nullable_text($_POST['internal_notes'] ?? null), 'updated_at' => $now, 'id' => $artworkId, 'studio_id' => (int) $user['studio_id']]);
            flash('success', 'Your private notes were saved.');
            record_history_add($user, $artworkId, 'notes_saved', 'Private notes were updated.');
        } elseif ($section === 'image_order') {
            $ownedIds = array_map(static fn(array $image): int => (int) $image['id'], $artwork['images']);
            $requested = array_values(array_filter(array_map('intval', explode(',', (string) ($_POST['rail_order'] ?? ''))), static fn(int $id): bool => in_array($id, $ownedIds, true)));
            foreach ($ownedIds as $imageId) if (!in_array($imageId, $requested, true)) $requested[] = $imageId;
            $reorder = db()->prepare('UPDATE artwork_images SET sort_order=:sort_order,image_role=:role WHERE id=:id AND artwork_id=:artwork_id');
            foreach ($requested as $order => $imageId) {
                $existing = '';
                foreach ($artwork['images'] as $image) if ((int) $image['id'] === $imageId) $existing = (string) ($image['image_role'] ?? 'additional');
                $reorder->execute(['sort_order' => $order, 'role' => $order === 0 ? 'primary' : ($existing === 'primary' ? 'additional' : ($existing ?: 'additional')), 'id' => $imageId, 'artwork_id' => $artworkId]);
            }
            flash('success', 'The image order was saved.');
            record_history_add($user, $artworkId, 'images_saved', 'The order of the artwork images was changed.');
        } elseif ($section === 'images') {
            $pdo = db();
            $pdo->beginTransaction();
            $removedPaths = [];
            $hadUploads = record_upload_has_files();
            try {
                $statement = $pdo->prepare('UPDATE artworks SET updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
                $statement->execute(['updated_at'=>$now,'id'=>$artworkId,'studio_id'=>(int)$user['studio_id']]);
                $allowedRoles = ['additional', 'detail', 'in_room', 'back', 'signature', 'alternate', 'studio'];
                $roleStatement = $pdo->prepare('UPDATE artwork_images SET image_role = :role WHERE id = :id AND artwork_id = :artwork_id');
                foreach ((array) ($_POST['image_roles'] ?? []) as $imageId => $role) {
                    if (!in_array($role, $allowedRoles, true)) continue;
                    $roleStatement->execute(['role'=>$role,'id'=>(int)$imageId,'artwork_id'=>$artworkId]);
                }
                $ownedIds = array_map(static fn(array $image): int => (int)$image['id'], $artwork['images']);
                $removeIds = array_values(array_intersect($ownedIds, array_map('intval', (array)($_POST['remove_images'] ?? []))));
                $remainingCount = count($ownedIds) - count($removeIds);
                if ((string)$artwork['record_status'] === 'published' && $remainingCount < 1) {
                    throw new InvalidArgumentException('Take this work off your site before removing its last image.');
                }
                foreach ($artwork['images'] as $image) {
                    if (in_array((int)$image['id'], $removeIds, true)) $removedPaths[] = (string)$image['storage_path'];
                }
                if ($removeIds !== []) {
                    $delete = $pdo->prepare('DELETE FROM artwork_images WHERE id=:id AND artwork_id=:artwork_id');
                    foreach ($removeIds as $imageId) $delete->execute(['id'=>$imageId,'artwork_id'=>$artworkId]);
                    foreach ($removedPaths as $relativePath) queue_media_cleanup($pdo, (int)$user['studio_id'], $relativePath, 'artwork-image-removed');
                }
                $requestedOrder = array_values(array_filter(array_map('intval', (array)($_POST['image_order'] ?? [])), static fn(int $id): bool => in_array($id, $ownedIds, true) && !in_array($id, $removeIds, true)));
                foreach ($ownedIds as $imageId) if (!in_array($imageId, $requestedOrder, true) && !in_array($imageId, $removeIds, true)) $requestedOrder[] = $imageId;
                $reorder = $pdo->prepare('UPDATE artwork_images SET sort_order=:sort_order,image_role=:role WHERE id=:id AND artwork_id=:artwork_id');
                foreach ($requestedOrder as $order => $imageId) $reorder->execute(['sort_order'=>$order,'role'=>$order===0?'primary':((string)($_POST['image_roles'][$imageId]??'additional')),'id'=>$imageId,'artwork_id'=>$artworkId]);
                if ($hadUploads) {
                    $remaining = $artwork;
                    $remaining['images'] = array_values(array_filter($artwork['images'], static fn(array $image): bool => !in_array((int)$image['id'], $removeIds, true)));
                    append_record_images($user, $remaining);
                }
                $pdo->commit();
            } catch (Throwable $imageException) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $imageException;
            }
            if ($removedPaths !== []) run_media_cleanup_jobs(db(), count($removedPaths));
            flash('success', $hadUploads ? 'The image details and new artwork images were saved.' : 'The image details were saved.');
            record_history_add($user, $artworkId, 'images_saved', 'Artwork images, their order or their roles were updated.');
        }
        // Publish pressed with unsaved edits: the edits are saved above, then published.
        if (($_POST['then_publish'] ?? '') === '1') record_publish_after_save($user, $artworkId, $now);
        redirect(url('artwork', ['id' => $artworkId, 'tab' => $tab]));
    } catch (Throwable $exception) {
        error_log('Artwork record update error: ' . $exception->getMessage());
        // "Could not be saved" tells the artist nothing about whether to retry
        // or give up. The real fault still goes to the error log, where it
        // belongs, but the sentence they read now says what to do next.
        $message = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : ($exception instanceof PDOException
                ? 'Your changes did not reach the database, so nothing was altered. Try saving again in a moment. If it keeps happening, the studio needs looking at rather than the work.'
                : 'Something went wrong while saving and your changes were not stored. Your work is unchanged. Try again, and if it happens twice, note what you were editing before asking for help.');
        flash('error', $message);
        redirect(url('artwork', ['id' => $artworkId, 'tab' => $tab]));
    }
}

/** After a tab save that came from the Publish button, publish the freshly saved record. */
function record_publish_after_save(array $user, int $artworkId, string $now): void
{
    $fresh = get_artwork((int) $user['studio_id'], $artworkId);
    if ($fresh === null || (string) $fresh['record_status'] === 'published') return;
    $missing = record_publish_missing($fresh);
    if ($missing !== []) {
        flash('error', 'Your changes were saved. Before publishing, complete: ' . implode(', ', $missing) . '.');
        return;
    }
    $statement = db()->prepare('UPDATE artworks SET record_status = :status, public_site_visible = 1, published_at = :published_at, updated_at = :updated_at WHERE id = :id AND studio_id = :studio_id');
    $statement->execute(['status' => 'published', 'published_at' => $now, 'updated_at' => $now, 'id' => $artworkId, 'studio_id' => (int) $user['studio_id']]);
    record_history_add($user, $artworkId, 'published', 'Published on the public gallery.');
    flash('success', 'Your changes were saved and the artwork is now published.');
}

/**
 * A POST that exceeds the server's post_max_size arrives with empty $_POST and
 * $_FILES, so the save appears to do nothing at all. Detect that and say so.
 */
function record_upload_exceeded_server_limit(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return false;
    }
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    return $length > 0 && $_POST === [] && $_FILES === [];
}

function record_upload_limit_message(): string
{
    $post = trim((string) ini_get('post_max_size'));
    $file = trim((string) ini_get('upload_max_filesize'));
    return 'Those images were larger than this server currently accepts, so nothing was saved. The server limit is ' . ($post !== '' ? $post : 'unknown') . ' for a whole upload and ' . ($file !== '' ? $file : 'unknown') . ' for one file. Add fewer images at a time, or ask for the server limit to be raised.';
}

/** Add an artwork: the one plain line when the pictures were too large to send together. */
function artwork_new_upload_too_large_message(): string
{
    return t('artwork_new.upload_too_large', 'Your pictures were too large to send together. Add them in smaller groups or use smaller files.');
}

/**
 * What this server accepts in one Add an artwork upload, so the form can check
 * before sending. post: the whole upload; file: one picture. 0 means not set or unknown.
 */
function artwork_new_server_upload_limits(): array
{
    require_once __DIR__ . '/reply_photos.php';
    return [
        'post' => reply_photo_ini_bytes((string) ini_get('post_max_size')),
        'file' => reply_photo_ini_bytes((string) ini_get('upload_max_filesize')),
    ];
}

function record_upload_has_files(): bool
{
    $files = $_FILES['record_images'] ?? null;
    if (!is_array($files) || !isset($files['error']) || !is_array($files['error'])) return false;
    foreach ($files['error'] as $error) {
        if ((int) $error !== UPLOAD_ERR_NO_FILE) return true;
    }
    return false;
}

function record_save_revision(array $user, array $artwork, string $label): void
{
    $snapshot = $artwork;
    unset($snapshot['images']);
    db()->prepare('INSERT INTO artwork_revisions (studio_id,artwork_id,user_id,revision_label,snapshot_json,created_at) VALUES (:studio_id,:artwork_id,:user_id,:label,:snapshot,:created_at)')->execute([
        'studio_id'=>(int)$user['studio_id'],'artwork_id'=>(int)$artwork['id'],'user_id'=>(int)$user['id'],'label'=>$label,
        'snapshot'=>json_encode($snapshot, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),'created_at'=>gmdate('Y-m-d H:i:s'),
    ]);
}

function record_history_add(array $user, int $artworkId, string $eventType, string $note): void
{
    db()->prepare('INSERT INTO artwork_history (studio_id,artwork_id,user_id,event_type,note,created_at) VALUES (:studio_id,:artwork_id,:user_id,:event_type,:note,:created_at)')->execute([
        'studio_id'=>(int)$user['studio_id'],'artwork_id'=>$artworkId,'user_id'=>(int)$user['id'],'event_type'=>$eventType,'note'=>$note,'created_at'=>gmdate('Y-m-d H:i:s'),
    ]);
}

function record_restore_revision(array $user, int $artworkId, int $revisionId): void
{
    if (function_exists('studio_artwork_limit_lock')) studio_artwork_limit_lock((int)$user['studio_id']);
    $q=db()->prepare('SELECT snapshot_json FROM artwork_revisions WHERE id=:id AND artwork_id=:artwork_id AND studio_id=:studio_id');
    $q->execute(['id'=>$revisionId,'artwork_id'=>$artworkId,'studio_id'=>(int)$user['studio_id']]);$snapshot=json_decode((string)$q->fetchColumn(),true);
    if(!is_array($snapshot))throw new InvalidArgumentException('That earlier version could not be found.');
    $columns=['title','series_text','category','subject_text','year_created','height','width','depth','dimension_unit','medium_materials','support_materials','style_tags','edition_text','weight','weight_unit','price_minor','special_price_minor','shipping_cost_minor','shipping_price_mode','shipping_charge_minor','shipping_terms_note','currency_code','concept_note','ai_guidance','catalog_caption','public_description','public_specifications','keywords','slug','seo_title','seo_description','visual_interpretation','readiness_checks','warnings','ai_status','record_status','availability_status','purchase_mode','catalogue_status','public_site_visible','high_resolution_available','packing_type','packed_height','packed_width','packed_depth','base_diameter','panel_count','ready_to_hang','decorative_frame','frame_description','location_text','provenance_text','exhibition_history','condition_notes','internal_notes'];
    $sets=[];$params=['id'=>$artworkId,'studio_id'=>(int)$user['studio_id'],'updated_at'=>gmdate('Y-m-d H:i:s')];
    foreach($columns as $column){if(array_key_exists($column,$snapshot)){$sets[]="$column=:$column";$params[$column]=$snapshot[$column];}}
    if($sets===[])throw new InvalidArgumentException('That earlier version did not contain restorable fields.');
    $sets[]='updated_at=:updated_at';db()->prepare('UPDATE artworks SET '.implode(',',$sets).' WHERE id=:id AND studio_id=:studio_id')->execute($params);
}

function duplicate_artwork_record(array $user, array $artwork): int
{
    $pdo = db();
    $pdo->beginTransaction();
    $copiedFiles = [];
    try {
        $studioId = (int)$user['studio_id'];
        $inventory = next_inventory_id($pdo, $studioId);
        $now = gmdate('Y-m-d H:i:s');
        $columns=['is_sample','studio_id','created_by_user_id','inventory_id','title','series_text','category','subject_text','year_created','height','width','depth','dimension_unit','medium_materials','support_materials','style_tags','edition_text','weight','weight_unit','price_minor','special_price_minor','shipping_cost_minor','shipping_price_mode','shipping_charge_minor','shipping_terms_note','currency_code','concept_note','ai_guidance','catalog_caption','public_description','public_specifications','keywords','seo_title','seo_description','visual_interpretation','readiness_checks','warnings','ai_status','availability_status','purchase_mode','catalogue_status','high_resolution_available','packing_type','packed_height','packed_width','packed_depth','base_diameter','panel_count','ready_to_hang','decorative_frame','frame_description','location_text','provenance_text','exhibition_history','condition_notes','internal_notes','record_status','public_site_visible','created_at','updated_at'];
        $values=[];$params=[];
        foreach($columns as $column){$values[]=':'.$column;$params[$column]=match($column){'is_sample'=>sample_artwork_is_sample($artwork)?1:0,'studio_id'=>$studioId,'created_by_user_id'=>(int)$user['id'],'inventory_id'=>$inventory,'title'=>'Copy of '.(string)$artwork['title'],'record_status'=>'draft','public_site_visible'=>0,'availability_status'=>'not_set','shipping_price_mode'=>$artwork['shipping_price_mode']??'studio','created_at','updated_at'=>$now,default=>$artwork[$column]??null};}
        $pdo->prepare('INSERT INTO artworks ('.implode(',',$columns).') VALUES ('.implode(',',$values).')')->execute($params);
        $newId=(int)$pdo->lastInsertId();
        $relativeDirectory='private/'.$studioId.'/artworks/'.$newId;
        $directory=media_storage_root().DIRECTORY_SEPARATOR.$studioId.DIRECTORY_SEPARATOR.'artworks'.DIRECTORY_SEPARATOR.$newId;
        if ($artwork['images'] !== [] && !is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('The copied artwork image folder could not be created.');
        $image=$pdo->prepare('INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (:artwork_id,:role,:sort_order,:path,:name,:mime,:size,:width,:height,:public,:created_at)');
        foreach($artwork['images'] as $row){
            $sourceRelative=(string)$row['storage_path'];$source=media_absolute_path($sourceRelative);
            if(!is_file($source))throw new RuntimeException('One artwork image could not be copied because its source file is missing.');
            $extension=strtolower(pathinfo($sourceRelative,PATHINFO_EXTENSION));
            if($extension==='jpeg')$extension='jpg';
            if(!in_array($extension,['jpg','png','webp'],true))throw new RuntimeException('One artwork image could not be copied because its format is not supported.');
            $targetRelative=$relativeDirectory.'/'.bin2hex(random_bytes(20)).($extension!==''?'.'.$extension:'');$target=media_absolute_path($targetRelative);
            if(!copy($source,$target))throw new RuntimeException('One artwork image could not be copied.');
            $copiedFiles[]=$targetRelative;
            $image->execute(['artwork_id'=>$newId,'role'=>$row['image_role'],'sort_order'=>$row['sort_order'],'path'=>$targetRelative,'name'=>$row['original_name'],'mime'=>$row['mime_type'],'size'=>$row['size_bytes'],'width'=>$row['pixel_width'],'height'=>$row['pixel_height'],'public'=>$row['is_public'],'created_at'=>$now]);
        }
        $pdo->commit();audit_event('artwork.duplicated',(int)$user['id'],$studioId,['source_artwork_id'=>$artwork['id'],'new_artwork_id'=>$newId]);return $newId;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();foreach($copiedFiles as $path)media_discard_uncommitted($pdo,$studioId,$path,'artwork-duplicate-rollback');throw $e;}
}

function record_publish_missing(array $artwork): array
{
    $missing=[];if($artwork['images']===[])$missing[]='a main image';if(trim((string)($artwork['title']??''))==='')$missing[]='title';if(trim((string)($artwork['medium_materials']??''))==='')$missing[]='materials';if((float)($artwork['height']??0)<=0||(float)($artwork['width']??0)<=0)$missing[]='height and width';if((int)($artwork['year_created']??0)<1)$missing[]='the year it was made';if(trim((string)($artwork['public_description']??''))==='')$missing[]='description';if((int)($artwork['price_minor']??0)<1)$missing[]='price';if((string)($artwork['availability_status']??'not_set')==='not_set')$missing[]='availability';return $missing;
}

function append_record_images(array $user, array $artwork): void
{
    $files = $_FILES['record_images'] ?? null;
    if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])) {
        throw new InvalidArgumentException('Choose at least one image.');
    }
    $uploads = [];
    foreach ($files['name'] as $index => $name) {
        if ((int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $uploads[] = normalize_upload(['name' => $name, 'type' => $files['type'][$index] ?? '', 'tmp_name' => $files['tmp_name'][$index] ?? '', 'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE, 'size' => $files['size'][$index] ?? 0]);
    }
    if ($uploads === []) throw new InvalidArgumentException('Choose at least one image.');
    if (count($artwork['images']) + count($uploads) > ARTWORK_IMAGE_LIMIT) throw new InvalidArgumentException('Each artwork can have no more than 6 images.');
    $total = array_sum(array_map(static fn(array $image): int => (int) $image['size_bytes'], $artwork['images'])) + array_sum(array_map(static fn(array $image): int => (int) $image['size'], $uploads));
    if ($total > ARTWORK_IMAGES_TOTAL_MAX_BYTES) throw new InvalidArgumentException('Artwork images must total 28 MB or less.');
    $pdo = db();
    $order = count($artwork['images']);
    $storedFiles = [];
    try {
        foreach ($uploads as $upload) {
            $stored = store_artwork_image((int) $user['studio_id'], (int) $artwork['id'], $upload);
            $storedFiles[] = $stored['path'];
            $statement = $pdo->prepare('INSERT INTO artwork_images (artwork_id, image_role, sort_order, storage_path, original_name, mime_type, size_bytes, pixel_width, pixel_height, is_public, created_at) VALUES (:artwork_id, :role, :sort_order, :path, :name, :mime, :size, :width, :height, 1, :created_at)');
            $statement->execute(['artwork_id' => (int) $artwork['id'], 'role' => $order === 0 ? 'primary' : 'additional', 'sort_order' => $order++, 'path' => $stored['path'], 'name' => $upload['name'], 'mime' => $stored['mime'], 'size' => $stored['size'], 'width' => $stored['width'], 'height' => $stored['height'], 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
    } catch (Throwable $uploadException) {
        foreach ($storedFiles as $path) media_discard_uncommitted($pdo, (int) $user['studio_id'], $path, 'artwork-images-rollback');
        throw $uploadException;
    }
}


/**
 * The slug is the address a collector sees, so it is cleaned to safe
 * characters and kept unique within the studio. An empty box falls back to
 * the title rather than leaving the work with no readable address.
 */
function record_clean_slug(array $user, int $artworkId, string $requested, string $title): ?string
{
    $source = trim($requested) !== '' ? $requested : $title;
    $slug = strtolower(trim($source));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    if ($slug === '') return null;
    $slug = substr($slug, 0, 200);
    $check = db()->prepare('SELECT id FROM artworks WHERE studio_id = :studio_id AND slug = :slug AND id <> :id LIMIT 1');
    $candidate = $slug;
    $suffix = 2;
    while (true) {
        $check->execute(['studio_id' => (int) $user['studio_id'], 'slug' => $candidate, 'id' => $artworkId]);
        if ($check->fetchColumn() === false) return $candidate;
        $candidate = $slug . '-' . $suffix;
        $suffix++;
        if ($suffix > 50) return $slug . '-' . $artworkId;
    }
}

function record_lines(string $value): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/', $value) ?: [])));
}

function record_csv(string $value): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,\n]+/', $value) ?: [])));
}

function record_json_text(mixed $value, string $separator = "\n"): string
{
    if (!is_string($value) || $value === '') return '';
    $decoded = json_decode($value, true);
    return is_array($decoded) ? implode($separator, array_map('strval', $decoded)) : '';
}

/**
 * What the panel shows must come from the same place as what the Publish button
 * enforces, or the panel lies. It used to keep its own list of five: it omitted
 * title, materials and availability, demanded a catalogue caption that
 * publishing does not require, counted shipping which does not block anything,
 * and counted "On your website", which is the RESULT of publishing rather than
 * a condition for it. So a work could read "3 of 5 checks passed, finish the
 * missing items before publishing" and publish on the next click.
 */
function record_readiness(array $artwork): array
{
    $blocking = record_publish_missing($artwork);
    return [
        'blocking' => $blocking,
        'canPublish' => $blocking === [],
        'shippingSet' => (int) ($artwork['shipping_cost_minor'] ?? 0) > 0,
        'captionSet' => trim((string) ($artwork['catalog_caption'] ?? '')) !== '',
    ];
}

function record_readiness_target(string $missing):array
{
    $value=strtolower($missing);
    if(str_contains($value,'photo')||str_contains($value,'image'))return ['images','record-field-record_images'];
    if(str_contains($value,'availability'))return ['price','record-field-availability_status'];
    if(str_contains($value,'price'))return ['price','record-field-price'];
    if(str_contains($value,'description')||str_contains($value,'caption'))return ['words','record-field-public_description'];
    return ['facts','record-field-'.(str_contains($value,'material')?'medium_materials':(str_contains($value,'height')?'height':(str_contains($value,'year')?'year_created':'title')))];
}

function record_readiness_should_render(array $readiness): bool
{
    return ($readiness['blocking'] ?? []) !== [];
}

/**
 * The box above the tabs as a short numbered to-do list (owner, 24 October 2026:
 * the old "2 things are needed" chips named problems, not what to do). Every
 * blocking item stays on the list, in plain words, with where to do it. The
 * writing step is always first and shows as ticked once a description is saved.
 * While an AI draft waits, the description is missing only because the draft
 * has not been used yet, so the step says exactly that.
 *
 * Each step: key, text, action (link words), tab, anchor, done.
 */
function record_publish_steps(array $blocking, bool $draftWaiting, bool $published): array
{
    $steps = [];
    $descriptionMissing = in_array('description', $blocking, true);
    $steps[] = $draftWaiting && $descriptionMissing
        ? ['key' => 'writing', 'text' => t('record.steps.writing_draft', 'Read the writing below, then click Use selected text. Or discard it and write your own.'), 'action' => t('record.steps.writing_draft_go', 'Go to the writing'), 'tab' => 'words', 'anchor' => 'ai-review-title', 'done' => false]
        : ['key' => 'writing', 'text' => $descriptionMissing ? t('record.steps.writing', 'Write a description of the work on the Words tab.') : t('record.steps.writing_done', 'The writing is saved.'), 'action' => t('record.steps.writing_go', 'Open Words'), 'tab' => 'words', 'anchor' => 'record-field-public_description', 'done' => !$descriptionMissing];
    $others = [
        'a main image' => [t('record.steps.image', 'Add a main image. Click Add images on the left.'), t('record.steps.image_go', 'Add images'), 'images', 'record-field-record_images'],
        'title' => [t('record.steps.title', 'Give the work a title on the Facts tab.'), t('record.steps.facts_go', 'Open Facts'), 'facts', 'record-field-title'],
        'materials' => [t('record.steps.materials', 'Say what it is made with on the Facts tab.'), t('record.steps.facts_go', 'Open Facts'), 'facts', 'record-field-medium_materials'],
        'height and width' => [t('record.steps.size', 'Add its height and width on the Facts tab.'), t('record.steps.facts_go', 'Open Facts'), 'facts', 'record-field-height'],
        'the year it was made' => [t('record.steps.year', 'Add the year it was made on the Facts tab.'), t('record.steps.facts_go', 'Open Facts'), 'facts', 'record-field-year_created'],
        'price' => [t('record.steps.price', 'Set its asking price on the Price tab.'), t('record.steps.price_go', 'Open Price'), 'price', 'record-field-price'],
        'availability' => [t('record.steps.availability', 'Mark the work For sale, or choose another status, under Right now it is on the Price tab.'), t('record.steps.price_go', 'Open Price'), 'price', 'record-field-availability_status'],
    ];
    foreach ($others as $item => [$text, $action, $tab, $anchor]) {
        if (in_array($item, $blocking, true)) $steps[] = ['key' => $item, 'text' => $text, 'action' => $action, 'tab' => $tab, 'anchor' => $anchor, 'done' => false];
    }
    if (!$published) $steps[] = ['key' => 'publish', 'text' => t('record.steps.publish', 'Click Publish it. The work then shows on your site.'), 'action' => '', 'tab' => '', 'anchor' => '', 'done' => false];
    return $steps;
}

function record_token_values(mixed $value): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,\n]+/', (string) $value) ?: [])));
}

function record_validate_public_writing(array $input): void
{
    foreach (['catalog_caption'=>['Catalog caption',250], 'public_description'=>['Description',1000]] as $field=>[$label,$max]) {
        $value = $input[$field] ?? '';
        if (!is_string($value) || record_text_length(trim(str_replace(["\r\n", "\r"], "\n", $value))) > $max) {
            throw new InvalidArgumentException($label . ' must be ' . number_format($max) . ' characters or fewer. Your saved writing has not changed.');
        }
    }
}

function record_text_length(mixed $value): int
{
    $text = (string) $value;
    return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
}

function record_image_role_labels(): array
{
    return [
        'additional' => 'Another view',
        'detail' => 'Close-up detail',
        'in_room' => 'Hanging on a wall',
        'back' => 'Back of the work',
        'signature' => 'Signature',
        'alternate' => 'Another view',
        'studio' => 'In the studio',
    ];
}

function render_artwork_delete_footer(array $artwork, int $artworkId, string $active): void
{
    ?>
    <div class="record-delete-zone">
        <form method="post" action="<?= h(url('artwork', ['id' => $artworkId])) ?>" data-delete-label="<?= h($artwork['title']) ?> from your catalog">
            <?= csrf_field() ?>
            <input type="hidden" name="record_section" value="delete">
            <input type="hidden" name="return_tab" value="<?= h($active) ?>">
            <button class="button record-delete-button" type="submit">Delete artwork entry</button>
        </form>
    </div>
    <?php
}

function render_artwork_record(array $user, int $artworkId): void
{
    $artwork = get_artwork((int) $user['studio_id'], $artworkId);
    if ($artwork === null) {
        http_response_code(404);
        render_not_found($user);
        return;
    }
    $tabs = [
        'facts' => 'Facts', 'words' => 'Words', 'images' => 'Images', 'price' => 'Price',
        'interest' => 'Who wants it', 'selling' => 'Selling & shipping', 'paperwork' => 'Paperwork', 'history' => 'History',
    ];
    $active = (string) ($_GET['tab'] ?? 'facts');
    if (!isset($tabs[$active])) $active = 'facts';
    $published = (string) $artwork['record_status'] === 'published';
    $sold = (string)$artwork['availability_status'] === 'sold';
    $held = (string)$artwork['availability_status'] === 'reserved';
    $publicVisible = $published && !empty($artwork['public_site_visible']);
    $siteState = !$published ? 'Draft, not on your site yet' : ($publicVisible ? 'Published on your site' : 'Published, hidden from your site');
    if ($sold) $siteState = 'Sold';
    elseif ($held) $siteState = 'Being held';
    // Rentals: lending the work for a fee. Out on rental shows on the record.
    $openRental = function_exists('studio_artwork_open_rental') ? studio_artwork_open_rental((int)$user['studio_id'], $artworkId) : null;
    $onRental = $openRental !== null && (string)$openRental['status'] === 'out';
    if ($onRental && !$sold) $siteState = t('rentals.state.out', 'Out on rental');
    $placeText = function_exists('studio_artwork_place_text') ? studio_artwork_place_text($artwork, (int)$user['studio_id']) : '';
    $dimensionParts = array_filter([decimal_display($artwork['height']), decimal_display($artwork['width']), decimal_display($artwork['depth'])], static fn(string $v): bool => $v !== '');
    $dimensions = $dimensionParts ? implode(' × ', $dimensionParts) . ' ' . (string)$artwork['dimension_unit'] : 'Not set';
    $shipping = (int) ($artwork['shipping_cost_minor'] ?? 0);
    $buyerShipping = (int) (artwork_shipping_pricing($artwork)['charge_minor'] ?? 0);
    $keep = artwork_keep_minor($artwork);
    $readiness = record_readiness($artwork);
    $blocking = $readiness['blocking'];
    // An AI draft waiting for the artist's review (owner, 24 October 2026): the to-do list says so.
    // A draft written before the work changed cannot be used, so it does not count as waiting.
    $waitingDraft = ($user['account_kind'] ?? 'artist') === 'artist' && function_exists('artwork_ai_draft') ? artwork_ai_draft($user, $artworkId) : null;
    $draftWaiting = $waitingDraft !== null && hash_equals((string) $waitingDraft['source_hash'], artwork_ai_fingerprint($artwork));
    $advice = [];
    // Neither line blocks publishing, so each is one quiet optional line under the list.
    if (!$readiness['shippingSet']) $advice[] = t('record.steps.optional_shipping', 'Optional: add what shipping costs you on the Price tab, so what you keep is exact.');
    if (!$readiness['captionSet'] && !$draftWaiting) $advice[] = 'There is no short caption yet. It is the line lookbooks use, and it is what a collector reads on the public page when there is no longer description.';
    $currency = (string) $artwork['currency_code'];
    $backHref = url('artworks');
    $backLabel = 'All works';

    $GLOBALS['studio_artwork_form_version']=(int)($artwork['row_version']??0);
    render_app_start($user, (string) $artwork['title'], 'artworks', true, 'workspace-main--record');
    ?>
    <?php /* Unsent typing is kept in this browser per studio and signed-in person only (record-tabs.js). */ ?>
    <div class="record-editor" data-keep-scope="<?= (int) $user['studio_id'] ?>-<?= (int) ($user['id'] ?? 0) ?>">
        <aside class="record-rail">
            <a class="record-back" href="<?= h($backHref) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"></path></svg><?= h($backLabel) ?></a>
            <h1><?= h($artwork['title']) ?></h1>
            <div class="record-identity"><span class="record-pub-pill<?= $publicVisible ? ' is-live' : '' ?>"><i></i><?= h($siteState) ?></span><code><?= h($artwork['inventory_id']) ?></code></div>
            <?php
            // The four coloured tiles became one block in the rail that opens a short menu (owner decision, 15 October 2026).
            $rentalIcon = 'M3 6h11v10H3zM14 10h4l3 3v3h-7M6.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3zM17.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3z';
            $sellItem = static fn (string $href, string $label, string $note): string => '<a class="ui-menu-item" href="' . h($href) . '">' . h($label) . '<small>' . h($note) . '</small></a>';
            if ($onRental && !$sold) {
                $sellIcon = $rentalIcon;
                $sellTitle = t('rentals.record.out_title', 'This work is out on rental');
                $sellNote = t('rentals.record.out_note', 'Open the rental or record its return');
                $sellItems = [
                    $sellItem(url('rental', ['id' => (int)$openRental['id']]), t('rentals.record.open', 'Open the rental'), t('rentals.record.open_note', 'dates, money and paperwork')),
                    $sellItem(url('rental', ['id' => (int)$openRental['id']]).'#record-return', t('rentals.record.return', 'Record its return'), t('rentals.record.return_note', 'condition and date')),
                ];
            } elseif ($sold) {
                $sellIcon = 'M20 6L9 17l-5-5';
                $sellTitle = 'This work is sold';
                $sellNote = 'Open the sale or print its paperwork';
                $sellItems = [
                    $sellItem(url('sales'), 'Open the sale', 'payment and delivery'),
                    $sellItem(url('artwork', ['id'=>$artworkId, 'tab'=>'paperwork']), 'Print paperwork', 'documents for this work'),
                ];
            } else {
                // A banknote, not a dollar sign: the studio may sell in any currency.
                $sellIcon = 'M4 6h16a2 2 0 012 2v8a2 2 0 01-2 2H4a2 2 0 01-2-2V8a2 2 0 012-2zM12 9.5a2.5 2.5 0 100 5 2.5 2.5 0 000-5zM6 10v4M18 10v4';
                $sellTitle = 'Sell or rent this work';
                $sellNote = 'Offer a price, record a sale, rent it out';
                $sellItems = [
                    $sellItem(url('private-prices', ['artwork_id'=>$artworkId]), 'Offer someone a price', 'private, just for them'),
                    '<a class="ui-menu-item" href="' . h(url('sales', ['artwork_id'=>$artworkId]).'#record-a-sale') . '" data-dialog-open="record-a-sale">I sold it myself<small>'.h(t('record.sale.examples', 'cash, check, studio visit')).'</small></a>',
                ];
                if ($openRental !== null) {
                    $sellItems[] = $sellItem(url('rental', ['id' => (int)$openRental['id']]), t('rentals.record.agreed', 'Rental agreed'), t('rentals.record.agreed_note', 'goes out {date}', ['date' => studio_format_date('M j', (string)$openRental['start_on'], (int)$user['studio_id'])]));
                } elseif (!$held) {
                    $sellItems[] = '<a class="ui-menu-item" href="' . h(url('sales', ['view' => 'rentals', 'rent' => $artworkId]).'#rent-out-a-work') . '" data-dialog-open="rent-out-a-work">' . h(t('rentals.record.rent', 'Rent it out')) . '<small>' . h(t('rentals.record.rent_note', 'a set, a restaurant, an office')) . '</small></a>';
                }
                $sellItems[] = '<hr class="ui-menu-rule">' . $sellItem(url('getting-paid'), 'Payment options', 'checkout or inquiries');
            }
            ?>
            <details class="ui-menu record-sell">
                <summary class="record-sell-button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?= h($sellIcon) ?>"></path></svg><span><strong><?= h($sellTitle) ?></strong><small><?= h($sellNote) ?></small></span><svg class="record-sell-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"></path></svg></summary>
                <div class="ui-menu-panel ui-menu-panel--full" aria-label="<?= h($sold || $onRental ? $sellTitle : 'What would you like to do with this work?') ?>"><?= implode('', $sellItems) ?></div>
            </details>
            <form method="post" action="<?= h(url('artwork', ['id' => $artworkId])) ?>"><?= csrf_field() ?><input type="hidden" name="record_section" value="publish"><input type="hidden" name="return_tab" value="<?= h($active) ?>"><button class="record-publish<?= $published ? ' is-secondary' : ($blocking || $draftWaiting ? ' is-waiting' : '') ?>" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?= $published ? 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zM4 4l16 16' : 'M12 19V5M5 12l7-7 7 7' ?>"></path></svg><?= $published ? 'Take it off your site' : 'Publish it' ?></button></form>
            <?php if ($artwork['images'] !== []): ?><div class="record-hero"><?php $src = public_versioned_image_url((string)$artwork['images'][0]['storage_path'],$artwork['updated_at']??''); if ($src !== ''): ?><img src="<?= h($src) ?>" alt="<?= h($artwork['title']) ?>"><?php else: ?><?= icon('image') ?><?php endif; ?></div><?php else: ?><label class="record-hero record-hero--empty" for="record-quick-image" tabindex="0" data-quick-image-trigger><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17V3m0 0L6.5 8.5M12 3l5.5 5.5M4 17v2.5A1.5 1.5 0 005.5 21h13a1.5 1.5 0 001.5-1.5V17"></path></svg><strong>Add images</strong><span>JPG, PNG, WebP or HEIC. Up to 10 MB each.</span></label><?php endif; ?>
            <form class="record-miniatures-form" method="post" action="<?= h(url('artwork', ['id' => $artworkId])) ?>" data-rail-form><?= csrf_field() ?><input type="hidden" name="record_section" value="image_order"><input type="hidden" name="return_tab" value="<?= h($active) ?>"><input type="hidden" name="rail_order" data-rail-value value="<?= h(implode(',', array_map(static fn(array $i): string => (string) $i['id'], $artwork['images']))) ?>">
              <div class="record-miniatures" data-rail-sort data-reorder-horizontal><?php foreach ($artwork['images'] as $image): ?><span class="record-miniature" data-rail-item data-image-id="<?= (int) $image['id'] ?>"><?php $src = public_versioned_image_url((string)$image['storage_path'],$artwork['updated_at']??''); if ($src !== ''): ?><img src="<?= h($src) ?>" alt=""><?php endif; ?></span><?php endforeach; ?><?php if (count($artwork['images']) < ARTWORK_IMAGE_LIMIT): ?><label class="record-miniature-add" for="record-quick-image" tabindex="0" aria-label="Add images" data-quick-image-trigger>+</label><?php else: ?><a class="record-miniature-add" href="<?= h(url('artwork', ['id' => $artworkId, 'tab' => 'images'])) ?>" aria-label="Manage images">+</a><?php endif; ?></div>
              <?php if (count($artwork['images']) > 1): ?><p class="record-miniatures-hint">Drag a thumbnail to change the order.</p><?php endif; ?>
            </form>
            <?php if (count($artwork['images']) < ARTWORK_IMAGE_LIMIT): ?><form class="record-quick-upload" method="post" enctype="multipart/form-data" action="<?= h(url('artwork', ['id' => $artworkId])) ?>" data-quick-image-form hidden><?= csrf_field() ?><input type="hidden" name="record_section" value="images"><input type="hidden" name="return_tab" value="<?= h($active) ?>"><?php foreach ($artwork['images'] as $image): ?><input type="hidden" name="image_order[]" value="<?= (int) $image['id'] ?>"><input type="hidden" name="image_roles[<?= (int) $image['id'] ?>]" value="<?= h((string) ($image['image_role'] ?? 'additional')) ?>"><?php endforeach; ?><input type="file" id="record-quick-image" name="record_images[]" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif" multiple data-quick-image-input></form><?php endif; ?>
            <div class="record-image-count"><?= count($artwork['images']) ?> image<?= count($artwork['images']) === 1 ? '' : 's' ?>, manage them</div>
            <div class="record-preview-actions"><a class="record-preview" target="_blank" href="<?= h(public_artwork_link($artwork, ['preview' => 1])) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zM12 15a3 3 0 100-6 3 3 0 000 6z"></path></svg>Preview this artwork</a><?php if($publicVisible):?><button class="record-copy-public" type="button" data-copy-text="<?= h(studio_canonical_origin().rtrim(dirname($_SERVER['SCRIPT_NAME']??'/'),'/').'/'.ltrim(public_artwork_link($artwork),'./')) ?>">Copy the link</button><?php else:?><button class="record-copy-public" type="button" disabled title="Publish this work before sharing its public link.">Copy the link</button><?php endif?></div>
            <p class="record-preview-note">Preview the collector-facing page. Copy its public link after publishing.</p>
            <dl class="record-vitals"><div><dt>Size</dt><dd><?= h($dimensions) ?></dd></div><div><dt>Made in</dt><dd><?= (int)$artwork['year_created'] > 0 ? h($artwork['year_created']) : 'Not set' ?></dd></div><div><dt>Materials</dt><dd><?= trim((string)$artwork['medium_materials']) !== '' ? h($artwork['medium_materials']) : 'Not set' ?></dd></div><?php if ($placeText !== ''): ?><div><dt><?= h(t('rentals.place.row', 'Where it is')) ?></dt><dd><?= h($placeText) ?></dd></div><?php endif ?><div><dt>Shipping costs you</dt><dd><?= $shipping > 0 ? h(format_money($shipping, (string) $artwork['currency_code'])) : 'Not set' ?></dd></div></dl>
            <form class="record-site-state" method="post" action="<?= h(url('artwork', ['id' => $artworkId])) ?>"><?= csrf_field() ?><input type="hidden" name="record_section" value="visibility"><input type="hidden" name="return_tab" value="<?= h($active) ?>"><label for="record-site-status">Shown on your site as</label><select id="record-site-status" name="record_status"><option value="draft"<?= !$published ? ' selected' : '' ?>>Draft, only you can see it</option><option value="published"<?= $published ? ' selected' : '' ?>>Published, show it on my site</option></select></form>
            <?php if (!$sold): ?>
            <div class="record-keep"><strong>If this sells, you keep</strong><div><span>You keep</span><b><?= h(format_money($keep, $currency)) ?></b></div><div class="record-meter"><i style="width:<?= $artwork['price_minor'] > 0 ? min(100, round($keep / (int) $artwork['price_minor'] * 100)) : 0 ?>%"></i></div><div><span>Shipping costs you</span><b><?= $shipping > 0 ? h(format_money($shipping, $currency)) : 'Not set' ?></b></div><div class="record-meter"><i class="is-shipping" style="width:<?= $artwork['price_minor'] > 0 ? min(100, round($shipping / (int) $artwork['price_minor'] * 100)) : 0 ?>%"></i></div><p>Priced at <?= h(format_money((int) $artwork['price_minor'], $currency)) ?>. <?= $shipping > 0 ? 'Shipping costs you about ' . h(format_money($shipping, $currency)) . '.' : 'What shipping costs you is not set.' ?></p></div>
            <?php endif; ?>
        </aside>

        <section class="record-body record-body--with-delete">
            <header class="record-command">
                <?php if (!$sold && record_readiness_should_render($readiness)): ?>
                <?php
                  // A work that is already published keeps its badge; the list then says what is missing, not "before you can publish".
                  $headline = $published
                        ? (count($blocking) === 1
                            ? t('record.ready.published_one', 'Published, but one thing is still missing.')
                            : t('record.ready.published_many', 'Published, but {count} things are still missing.', ['count' => count($blocking)]))
                        : t('record.steps.heading', 'To publish this work');
                  $steps = record_publish_steps($blocking, $draftWaiting, $published);
                  $nextKey = null;
                  foreach ($steps as $step) { if (!$step['done']) { $nextKey = $step['key']; break; } }
                ?>
                <div class="record-ready record-ready--steps"><strong><?= h($headline) ?></strong><ol class="record-steps"><?php foreach ($steps as $number => $step): ?><?php $isNext = $step['key'] === $nextKey; ?><li class="<?= $step['done'] ? 'is-done' : ($isNext ? 'is-next' : '') ?>"><span class="cjob-dot" aria-hidden="true"><?= $step['done'] ? '✓' : (int) $number + 1 ?></span><span class="record-step-text"><?= $step['done'] ? '<span class="sr-only">' . h(t('record.steps.done', 'Done:')) . ' </span>' : '' ?><?= h($step['text']) ?></span><?php if (!$step['done'] && $step['action'] !== ''): ?><?php if ($step['key'] === 'a main image' && count($artwork['images']) < ARTWORK_IMAGE_LIMIT): ?><label class="record-step-go" for="record-quick-image" tabindex="0" data-quick-image-trigger><?= h($step['action']) ?></label><?php else: ?><a class="record-step-go" href="<?= h(url('artwork', ['id' => $artworkId, 'tab' => $step['tab']]) . '#' . $step['anchor']) ?>" data-record-step-link data-step-tab="<?= h($step['tab']) ?>" data-other-label="<?= h($step['action']) ?>" data-here-label="<?= h(t('record.steps.here', 'Show me')) ?>"><?= h($step['tab'] === $active ? t('record.steps.here', 'Show me') : $step['action']) ?></a><?php endif; ?><?php endif; ?></li><?php endforeach; ?></ol><?php if ($advice): ?><p class="record-ready-advice"><?php foreach ($advice as $line): ?><span><?= h($line) ?></span><?php endforeach; ?></p><?php endif ?></div>
                <?php endif; ?>
                <nav class="record-tabs"><?php foreach ($tabs as $key => $label): ?><a class="<?= $active === $key ? 'is-active' : '' ?>" href="<?= h(url('artwork', ['id' => $artworkId, 'tab' => $key])) ?>"><?= h($label) ?></a><?php endforeach; ?></nav>
            </header>
            <div class="record-tab-content">
                <?php render_record_tab($user, $artwork, $active); ?>
            </div>
            <?php render_artwork_delete_footer($artwork, $artworkId, $active); ?>
        </section>
    </div>
    <?php
    unset($GLOBALS['studio_artwork_form_version']);
    // Sell or rent this work opens its windows here, and saving comes back here (owner decision, 15 October 2026).
    if (!$sold && !$onRental) {
        $studioId = (int)$user['studio_id'];
        $contacts = studio_contacts($studioId);
        $offerDefaults = sale_offer_defaults($studioId);
        render_record_sale_dialog($user, $contacts, sale_artwork_choices($studioId), $artworkId, $offerDefaults, $offerDefaults[$artworkId] ?? [], false, $artworkId);
        if ($openRental === null && !$held) render_studio_rental_form($user, $contacts, null, [], $artworkId);
    }
    // Wall label on the Paperwork tab: the tab can arrive without a page load, so its script is here.
    echo '<script defer src="' . h(asset_url('assets/fair-kit.js')) . '"></script>';
    render_app_end();
}

/**
 * The tax line on the Price tab, in the studio's own word (Moms in Denmark).
 * In the US the tax is added on top at checkout. Elsewhere it is already in the
 * price and comes off outside the EU or the artist's country (issue #676).
 */
function record_price_tax_note(string $countryCode): string
{
    require_once __DIR__ . '/selling_settings.php';
    $country = strtoupper(trim($countryCode));
    if ($country === '' || $country === 'US') {
        return t('record.price.tax_note', '{tax} is never in these numbers. Checkout adds it on top of the price.', ['tax' => studio_sale_tax_name($countryCode)]);
    }
    return t('record.price.tax_note_included', '{tax} is already in these prices. It comes off for buyers outside {area}.', ['tax' => studio_price_tax_word($country), 'area' => studio_vat_home_area_name($country)]);
}

function render_record_tab(array $user, array $artwork, string $active): void
{
    $id = (int) $artwork['id'];
    $action = url('artwork', ['id' => $id, 'tab' => $active]);
    $price = (int)$artwork['price_minor'] > 0 ? studio_money_input_value((int) $artwork['price_minor']) : '';
    $specialPrice = $artwork['special_price_minor'] === null ? '' : studio_money_input_value((int) $artwork['special_price_minor']);
    // Nothing filled in is stored as 0. Show an empty box, as the rest of the page says "not filled in".
    $shipping = (int) ($artwork['shipping_cost_minor'] ?? 0) > 0 ? studio_money_input_value((int) $artwork['shipping_cost_minor']) : '';
    if ($active === 'facts'): ?>
        <form class="record-tab-form" method="post" action="<?= h($action) ?>"><?= csrf_field() ?><input type="hidden" id="record-facts" name="record_section" value="facts"><input type="hidden" name="return_tab" value="facts">
            <section class="record-panel"><h2>The basics</h2><div class="record-fields record-fields--three"><label>Title <input name="title" value="<?= h($artwork['title']) ?>" required></label><label>Series <span class="help-dot" title="Leave empty if this is a one-off.">?</span><input name="series_text" value="<?= h($artwork['series_text'] ?? '') ?>" placeholder="Leave empty if it is a one-off"></label><label>Your reference number <span class="help-dot" title="Created by Museum.Studio.">?</span><input value="<?= h($artwork['inventory_id']) ?>" readonly></label><label>Year made <span class="help-dot" title="The year the artwork was completed.">?</span><input name="year_created" type="number" value="<?= (int)$artwork['year_created'] > 0 ? h($artwork['year_created']) : '' ?>"></label><label>Kind of work <span class="help-dot" title="The artwork category.">?</span><select name="category"><?php foreach (['Painting','Sculpture','Photography','Drawing','Collage'] as $category): ?><option<?= $artwork['category'] === $category ? ' selected' : '' ?>><?= h($category) ?></option><?php endforeach; ?></select></label><label>What it shows <span class="help-dot" title="A plain description such as people, landscape or abstract. Separate each one with a comma.">?</span><input name="subject_text" value="<?= h($artwork['subject_text'] ?? '') ?>"></label></div></section>
            <section class="record-panel"><h2>Size and what it is made of</h2><p>Use anything you like. If your material is not in the list, type it in and press Enter, it is saved for next time.</p><div class="record-fields record-fields--four"><label>Height <?=field_help('Measure the work itself from bottom to top, without adding packing. Use the same unit selected at the end of this row.','How is height measured?')?><input name="height" value="<?= h(decimal_display($artwork['height'])) ?>"></label><label>Width <?=field_help('Measure the work itself from side to side, without adding packing. Use the same unit selected at the end of this row.','How is width measured?')?><input name="width" value="<?= h(decimal_display($artwork['width'])) ?>"></label><label>Depth <?=field_help('The front-to-back depth of the work itself. Leave it empty for a flat work when depth is not part of the catalog dimensions.','When should I enter depth?')?><input name="depth" value="<?= h(decimal_display($artwork['depth'])) ?>"></label><label>Measured in <?=field_help('The unit applied to height, width and depth on this record. Changing it relabels the saved numbers, it does not convert them automatically.','Does this convert the numbers?')?><select name="dimension_unit"><option value="in"<?= $artwork['dimension_unit'] === 'in' ? ' selected' : '' ?>>inches</option><option value="cm"<?= $artwork['dimension_unit'] === 'cm' ? ' selected' : '' ?>>centimeters</option></select></label></div><div class="record-fields record-fields--three"><?php foreach ([
                ['medium_materials', $artwork['category'] === 'Painting' ? 'Painted with' : 'Made with', $artwork['medium_materials']],
                ['support_materials', $artwork['category'] === 'Painting' ? 'Painted on' : 'Made on', $artwork['support_materials'] ?? ''],
                ['style_tags', 'Style', $artwork['style_tags'] ?? ''],
            ] as [$name, $label, $value]): $tokenHelp=match($name){'medium_materials'=>'The substances and processes used to make the work, for example acrylic, ink or bronze. Add each distinct material as its own item.','support_materials'=>'What the work is physically made on or supported by, for example canvas, linen, paper, panel or wood.','style_tags'=>'A few accurate terms collectors might use to find this work, for example figurative, abstract or neo-expressionist. Use only terms that truly apply.',default=>''}; ?><label><?= h($label) ?> <?=field_help($tokenHelp,'What belongs here?')?><span class="record-token-field" data-token-field><span class="record-token-list"><?php foreach (record_token_values($value) as $token): ?><button type="button" data-token-remove><?= h($token) ?><span aria-hidden="true">×</span></button><?php endforeach; ?></span><input type="hidden" name="<?= h($name) ?>" value="<?= h($value) ?>" data-token-value><input type="text" placeholder="Add your own…" data-token-input aria-label="Add <?= h(strtolower($label)) ?>"></span></label><?php endforeach; ?></div></section>
            <section class="record-panel"><h2>Edition</h2><div class="record-fields"><label>Edition <?=field_help('Whether this is one of a kind or one of several. Write it the way you want a collector to read it, for example Unique, 1 of 1, or 3 of 25. Leave it empty and the public page shows no edition line.','What do I write here?')?> <span class="optional">Optional</span><input name="edition_text" maxlength="120" value="<?= h($artwork['edition_text'] ?? '') ?>" placeholder="For example, 2/10"></label></div></section>
            <button class="record-save" type="submit">Save facts</button>
        </form>
    <?php elseif ($active === 'words'): ?>
        <?php render_artwork_ai_panel($user,$artwork); ?>
        <?php // While an AI draft waits, the choice is use it or discard it. The empty fields below appear only after a discard, or when no draft was asked for (owner, 24 October 2026). ?>
        <?php $waitingDraft = ($user['account_kind'] ?? 'artist') === 'artist' && function_exists('artwork_ai_draft') ? artwork_ai_draft($user, $id) : null;
        // A draft written before the work changed cannot be used, so the editor stays on screen to copy from it.
        $draftWaiting = $waitingDraft !== null && hash_equals((string) $waitingDraft['source_hash'], artwork_ai_fingerprint($artwork)); ?>
        <form class="record-tab-form" method="post" action="<?= h($action) ?>"<?= $draftWaiting ? ' hidden data-words-wait-for-draft' : '' ?>><?= csrf_field() ?><input type="hidden" name="record_section" value="words"><input type="hidden" name="return_tab" value="words">
            <?php $aiRan = (string) ($artwork['ai_status'] ?? 'not_requested') === 'reviewed'; ?>
            <section class="record-panel record-ai-panel"><header><div><h2><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z"></path></svg><?= $aiRan ? 'What Museum.Studio completed' : 'The words on this work' ?></h2><p><?= $aiRan ? 'Your saved writing includes text you reviewed. You can edit any field here.' : h(t('record.words.own_intro', 'Write your own words here. Each box says what it is for. Click Save words when you are done.')) ?></p></div></header>
                <label class="record-copy-field"><span>Catalog caption <?=field_help('One short sentence introducing the work in buyer sheets, lookbooks and the artwork page. Maximum 250 characters, including spaces.','Where is the catalog caption used?')?></span><small><span data-character-count="catalog_caption"><?= record_text_length($artwork['catalog_caption'] ?? '') ?></span> / 250</small><textarea name="catalog_caption" maxlength="250" rows="3" data-counted-field><?= h($artwork['catalog_caption'] ?? '') ?></textarea><em>A short introduction. Maximum 250 characters.</em></label>
                <label class="record-copy-field"><span>Description <?=field_help('A concise description for the public artwork page. Connect the work to its idea, inspiration or distinctive artistic choices. Maximum 1,000 characters, including spaces and paragraph breaks.','Where does this description appear?')?></span><small><span data-character-count="public_description"><?= record_text_length($artwork['public_description'] ?? '') ?></span> / 1,000</small><textarea name="public_description" maxlength="1000" rows="8" data-counted-field><?= h($artwork['public_description'] ?? '') ?></textarea><em>The story and character of the work. Maximum 1,000 characters.</em></label>
                <label>Public specifications <?=field_help('Short factual lines collectors may need beyond the standard fields, for example Framed dimensions or Installation hardware included. Enter one item per line.','What belongs in specifications?')?> <small><?= h(t('record.words.specs_note', 'Short facts a collector may need, such as framing or hanging hardware. One item per line.')) ?></small><textarea name="public_specifications" rows="5"><?= h(record_json_text($artwork['public_specifications'] ?? null)) ?></textarea></label>
                <label><?= $aiRan ? 'What it sees in the image' : 'What the image shows' ?><small>Working notes for the description. Never shown on your site.</small><textarea name="visual_interpretation" rows="6"><?= h($artwork['visual_interpretation'] ?? '') ?></textarea></label>
                <h3 class="record-subhead">How this work appears in search and in links</h3><div class="record-fields record-fields--two"><label>Page address <?=field_help('The final readable part of this work\'s web address. Leave it empty to make one from the title. Changing it later can break links you already sent.','Should I change the page address?')?><small>The end of the web address for this work. Leave it empty and the title is used.</small><input name="slug" value="<?= h($artwork['slug'] ?? '') ?>" placeholder="<?= h($artwork['slug'] ?? '') === '' ? 'made-from-the-title' : '' ?>"></label><label>Search keywords <?=field_help('Specific words a collector might type when looking for this work. Separate them with commas. Use subjects, materials, style and location, but do not repeat the title.','What makes a useful keyword?')?><small>Plain words people might type to find it. Separate each one with a comma.</small><input name="keywords" value="<?= h(record_json_text($artwork['keywords'] ?? null, ', ')) ?>"></label><label>Title shown in search results <?=field_help('The clickable title search engines may show. Leave it empty to use the artwork title with your name, which is usually the clearest choice.','When should I fill this in?')?><small>Leave empty to use the artwork title and your name.</small><input name="seo_title" maxlength="255" value="<?= h($artwork['seo_title'] ?? '') ?>"></label><label>Description shown in search results <?=field_help('The short summary search engines may show below the title. Leave it empty to use the catalog caption. Search engines may shorten or rewrite it.','Where can this text appear?')?><small>Leave empty to use the catalog caption.</small><textarea name="seo_description" rows="3"><?= h($artwork['seo_description'] ?? '') ?></textarea></label></div>
                <?php $notesText = record_json_text($artwork['warnings'] ?? null); // A private note is a quiet link at the end, open only when there is one (owner, 24 October 2026). ?>
                <details class="record-own-notes"<?= trim($notesText) !== '' ? ' open' : '' ?>><summary><?= h(t('record.words.notes_link', 'Add a note to yourself')) ?></summary><label><?= h(t('record.words.notes_label', 'A note only you see, for example something to check before publishing. One per line.')) ?><textarea name="warnings" rows="2"><?= h($notesText) ?></textarea></label></details>
            </section><button class="record-save" type="submit">Save words</button>
        </form>
        <?php if($aiRan): ?><div class="artwork-gallery-preview-row artwork-gallery-preview-row--record"><span aria-hidden="true"></span><a class="button button--secondary" data-artwork-gallery-preview target="_blank" rel="noopener" href="<?=h(url('public-artwork',['id'=>$id,'preview'=>1]))?>">Preview this entry in gallery</a></div><?php endif ?>
    <?php elseif ($active === 'images'): ?>
        <form class="record-tab-form" method="post" enctype="multipart/form-data" action="<?= h($action) ?>" data-record-images-form data-delete-label="the selected photographs of <?=h($artwork['title'])?>"><?= csrf_field() ?><input type="hidden" name="record_section" value="images"><input type="hidden" name="return_tab" value="images"><section class="record-panel"><h2>Photographs of the work</h2><p>The first one is what collectors see first. Drag the cards into order and say what every additional image shows.</p><label class="record-image-drop"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17V3m0 0L6.5 8.5M12 3l5.5 5.5M4 17v2.5A1.5 1.5 0 005.5 21h13a1.5 1.5 0 001.5-1.5V17"></path></svg><strong><?= count($artwork['images']) >= ARTWORK_IMAGE_LIMIT ? 'Six images is the limit' : 'Add images, or drop them here' ?></strong><span><?= count($artwork['images']) >= ARTWORK_IMAGE_LIMIT ? 'To put a better photograph in, tick Remove on the one it replaces and save. You can then add the new one.' : 'Upload up to 6 images. JPG, PNG, WebP, HEIC or HEIF. Maximum 10 MB each.' ?></span><span class="record-image-chosen" data-image-chosen></span><input type="file" name="record_images[]" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif" multiple data-image-input<?= count($artwork['images']) >= ARTWORK_IMAGE_LIMIT ? ' disabled' : '' ?>></label><div class="client-error" data-image-error aria-live="polite"></div><div class="record-image-manager" data-image-sort><?php $roleLabels = record_image_role_labels(); foreach ($artwork['images'] as $index => $image): ?><figure draggable="true" data-image-card class="<?= $index === 0 ? 'is-front' : '' ?>"><input type="hidden" name="image_order[]" value="<?= (int)$image['id'] ?>"><span class="image-grip" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01"/></svg></span><div><?php $src = public_versioned_image_url((string)$image['storage_path'],$artwork['updated_at']??''); if ($src !== ''): ?><img src="<?= h($src) ?>" alt="<?= h($artwork['title']) ?>, <?= $index === 0 ? 'main photograph' : h($roleLabels[$image['image_role']] ?? 'another view') ?>"><?php endif; ?><span data-image-position><?= $index === 0 ? 'Front image' : 'Image ' . ($index + 1) ?></span></div><figcaption><?php if ($index === 0): ?><strong>Main photograph</strong><?php else: ?><select name="image_roles[<?= (int) $image['id'] ?>]" aria-label="What image <?= $index + 1 ?> shows"><?php foreach ($roleLabels as $value => $label): ?><option value="<?= h($value) ?>"<?= ($image['image_role'] ?? '') === $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select><?php endif; ?><label class="image-remove"><input type="checkbox" name="remove_images[]" value="<?= (int)$image['id'] ?>">Remove</label></figcaption></figure><?php endforeach; ?></div><p class="record-image-order-note"><?= count($artwork['images']) ?> of <?= ARTWORK_IMAGE_LIMIT ?> image<?= count($artwork['images']) === 1 ? '' : 's' ?> used. Drag to reorder. The first remaining image becomes the public front image.</p></section><button class="record-save" type="submit">Save image details</button></form>
    <?php elseif ($active === 'price'): ?>
        <form class="record-tab-form" method="post" action="<?= h($action) ?>"><?= csrf_field() ?><input type="hidden" id="record-price" name="record_section" value="price"><input type="hidden" name="return_tab" value="price"><section class="record-panel"><h2>What it costs, and what you keep</h2><p><?= h(record_price_tax_note((string) ($user['country_code'] ?? '')))?></p><div class="record-fields record-fields--three"><label>Asking price <?=field_help('What a collector pays for the work under your current shipping policy.','What does the asking price include?')?><input name="price" value="<?= h($price) ?>" inputmode="decimal" placeholder="Leave blank until you decide"></label><label>Special price <?=field_help('A work-level alternate price used only when you have agreed one outside a person-specific private offer. It is not the public asking price. Leave it empty unless you need it.','When should I use Special price?')?><input name="special_price" value="<?= h($specialPrice) ?>" inputmode="decimal" placeholder="Usually empty"></label><label>What shipping costs you <?=field_help('Your real expected cost to pack, insure and send this work. Collectors never see this private number. It is deducted when Museum.Studio estimates what you keep.','Who sees this shipping cost?')?><input name="shipping_cost" value="<?= h($shipping) ?>" inputmode="decimal"></label></div><?php render_record_proceeds($artwork); ?></section><?php render_shipping_pricing_fields($artwork); ?><section class="record-panel"><h2>Where and how it sells</h2><div class="record-fields record-fields--three"><label>How it can be bought <?=field_help('Straight from my site allows checkout when payments are connected. By arrangement only replaces the buy button with an inquiry so you can agree the sale personally.','How are these choices different?')?><select name="purchase_mode"><option value="site"<?= ($artwork['purchase_mode'] ?? 'site') === 'site' ? ' selected' : '' ?>>Straight from my site</option><option value="arrangement"<?= ($artwork['purchase_mode'] ?? '') === 'arrangement' ? ' selected' : '' ?>>By arrangement only</option></select></label><label>Right now it is <?=field_help('For sale can be offered. Being held keeps it for someone. Sold removes it from sale. Not for sale keeps the record active without offering it.','What does each availability state do?')?><select name="availability_status"><?php foreach (['available'=>'For sale','reserved'=>'Being held','sold'=>'Sold','not_for_sale'=>'Not for sale','not_set'=>'Not set'] as $value=>$label): ?><option value="<?= h($value) ?>"<?= $artwork['availability_status'] === $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label><label>In my catalog it is <?=field_help('Active keeps the work in your working catalog. Archived keeps its history but removes it from ordinary active lists. Archiving is not the same as marking it Sold.','What does Archived mean?')?><select name="catalogue_status"><option value="active"<?= ($artwork['catalogue_status'] ?? 'active') === 'active' ? ' selected' : '' ?>>Active</option><option value="archived"<?= ($artwork['catalogue_status'] ?? '') === 'archived' ? ' selected' : '' ?>>Archived</option></select></label></div><?php if (function_exists('studio_artwork_place')): $place = studio_artwork_place((int)$user['studio_id'], $artwork); $placeRental = studio_artwork_open_rental((int)$user['studio_id'], (int)$artwork['id']); ?><?php if ($placeRental && (string)$placeRental['status'] === 'out'): ?><p class="record-place-note"><?= h(t('rentals.place.price_note', '{place}. It comes back on record when you record the return.', ['place' => studio_artwork_place_text($artwork, (int)$user['studio_id'])])) ?></p><?php else: ?><div class="record-fields record-fields--three"><label><?= h(t('rentals.place.label', 'Where it is now')) ?> <?=field_help(t('rentals.place.help', 'Only you see this. It shows on the work as Where it is, so you always know whether a piece is in the studio, in storage, at a gallery or at a fair. A rental sets it for you.'), t('rentals.place.help_q', 'Who sees this?'))?><select name="where_kind"><?php foreach (STUDIO_PLACE_KINDS as $kind): ?><option value="<?= h($kind) ?>"<?= $place['kind'] === $kind ? ' selected' : '' ?>><?= h(studio_place_label($kind)) ?></option><?php endforeach; ?></select></label><label><?= h(t('rentals.place.name', 'Name of the place')) ?> <?=field_help(t('rentals.place.name_help', 'Optional. The gallery, the fair or the storage unit, for example Reyes Gallery. Leave it empty for your studio.'), t('rentals.help.what_q', 'What goes here?'))?><input name="where_name" maxlength="180" value="<?= h($place['kind'] === 'studio' ? '' : $place['name']) ?>" placeholder="<?= h(t('rentals.form.optional', 'Optional')) ?>"></label></div><?php endif; ?><?php endif; ?><div class="record-check-stack"><?php $isPublished = (string)$artwork['record_status'] === 'published'; ?><label class="record-checkbox<?= $isPublished ? '' : ' is-disabled' ?>"><input type="checkbox" name="public_site_visible" value="1"<?= !empty($artwork['public_site_visible']) ? ' checked' : '' ?><?= $isPublished ? '' : ' disabled' ?>><span class="record-checkbox-text">Show this work on my website <?=field_help('This controls whether a published work appears in your public gallery. A draft stays private even if this was previously switched on.','Why might this be unavailable?')?></span><?php if(!$isPublished): ?><small>Publish this work first. While it is a draft it stays off your website whatever you tick here.</small><?php endif ?></label><label class="record-checkbox"><input type="checkbox" name="high_resolution_available" value="1"<?= !empty($artwork['high_resolution_available']) ? ' checked' : '' ?>><span class="record-checkbox-text">I have a high-resolution file of this work <?=field_help('A private readiness note confirming you have a file suitable for print, press or close inspection. It does not upload or publish that high-resolution file.','Does this upload the file?')?></span></label></div></section><button class="record-save" type="submit">Save price</button></form>
    <?php elseif ($active === 'interest'): ?>
        <?php $interestQuery=db()->prepare('SELECT i.*,c.name,c.email FROM artwork_interests i JOIN contacts c ON c.id=i.contact_id AND c.studio_id=i.studio_id WHERE i.artwork_id=:artwork_id AND i.studio_id=:studio_id ORDER BY i.updated_at DESC');$interestQuery->execute(['artwork_id'=>$id,'studio_id'=>$user['studio_id']]);$interests=$interestQuery->fetchAll();$messageCounts=function_exists('message_artwork_counts')?message_artwork_counts((int)$user['studio_id'],$id):[];$offerQuery=db()->prepare('SELECT p.*,c.name FROM private_prices p JOIN contacts c ON c.id=p.contact_id AND c.studio_id=p.studio_id WHERE p.artwork_id=:artwork_id AND p.studio_id=:studio_id ORDER BY p.created_at DESC');$offerQuery->execute(['artwork_id'=>$id,'studio_id'=>$user['studio_id']]);$offers=$offerQuery->fetchAll(); ?>
        <div class="record-two-panels"><section class="record-panel"><div class="record-panel-heading"><h2>People interested in this work</h2><a href="<?= h(url('contacts',['artwork_id'=>$id])) ?>">Add someone</a></div><p>Anyone who asked about it, in person or through your site.</p><?php if(!$interests):?><div class="record-empty">No one has been linked to this work yet.</div><?php else:?><div class="data-list"><?php foreach($interests as $person):?><article><div><strong><?=h($person['name'])?></strong><small><?=h($person['email']?:$person['notes'])?></small></div><span class="status-pill"><?=h(ucfirst($person['interest_level']))?></span><div class="record-list-acts"><?php $talk=$messageCounts[(int)$person['contact_id']]??null;if($talk&&$talk['inquiry_id']):?><a href="<?=h(url('contacts',['view'=>'messages','message_id'=>(int)$talk['inquiry_id']]))?>#conversation"><?=h(t('messages.artwork.open','Messages ({count})',['count'=>(int)$talk['n']]))?></a><?php elseif(!empty($person['email'])):?><a href="<?=h(url('contacts',['id'=>(int)$person['contact_id'],'artwork_id'=>$id]))?>#messages"><?=h(t('messages.artwork.write','Messages'))?></a><?php endif?><a href="<?=h(url('contacts',['id'=>(int)$person['contact_id'],'artwork_id'=>$id]))?>">Open their record</a></div></article><?php endforeach?></div><?php endif?></section><section class="record-panel"><div class="record-panel-heading"><h2><?=h(t('offers.tab.head','Offers and private prices'))?></h2><?php if (($artwork['availability_status'] ?? '') !== 'sold'): ?><a href="<?= h(url('private-prices',['artwork_id'=>$id])) ?>">Offer a price</a><?php endif; ?></div><p><?=h(t('offers.tab.intro','A price you gave one person, or one they offered you. Never shown on your site.'))?></p><?php if(!$offers):?><div class="record-empty"><?=h(t('offers.tab.empty','No offers or private prices on this work yet.'))?></div><?php else:?><div class="data-list"><?php foreach($offers as $offer):?><article><div><strong><?=h($offer['name'])?></strong><small><?=h(format_money((int)$offer['price_minor'],$offer['currency_code']))?><?= $offer['expires_on'] ? ', until ' . h(studio_format_date('M j, Y',(string)$offer['expires_on'],(int)$user['studio_id'])) : '' ?></small></div><span class="status-pill"><?=h(function_exists('collector_offer_status_label')?collector_offer_status_label((string)$offer['status']):(string)$offer['status'])?></span><div class="record-list-acts"><?php if((string)$offer['status']==='offered'&&function_exists('render_collector_offer_answer_forms')):?><?php render_collector_offer_answer_forms($offer,$id);?><?php else:?><a target="_blank" rel="noopener" href="<?=h(url('public-price',['token'=>(string)$offer['public_token'],'preview'=>1]))?>">See the sheet</a><a href="<?=h(url('private-prices',['artwork_id'=>$id]))?>">Manage it</a><?php endif?></div></article><?php endforeach?></div><?php endif?></section></div>
    <?php elseif ($active === 'selling'): ?>
        <?php $sale=latest_artwork_sale((int)$user['studio_id'],$id); ?>
        <form class="record-tab-form" method="post" action="<?= h($action) ?>"><?= csrf_field() ?><input type="hidden" name="record_section" value="selling"><input type="hidden" name="return_tab" value="selling"><section class="record-unsold"><?php if($sale):?><strong><?=h(sale_tone($sale)['label'])?></strong><p><?=h($sale['contact_name']?:'Collector not recorded')?>, <?=h(format_money((int)$sale['artwork_minor']+(int)$sale['shipping_minor']+(int)$sale['tax_minor'],$sale['currency_code']))?></p><div><a href="<?=h(url('sales'))?>">Open the sale</a><a href="<?=h(url('artwork',['id'=>$id,'tab'=>'paperwork','sale_id'=>$sale['id']]))?>">Print paperwork</a></div><?php else:?><strong>This work has not sold yet.</strong><p>Website sales appear here automatically once checkout is connected. If you sell it yourself, record the sale here.</p><div><a href="<?= h(url('sales',['artwork_id'=>$id]).'#record-a-sale') ?>">I sold it myself</a><a href="<?= h(url('getting-paid')) ?>">Payment options</a></div><?php endif?></section><section class="record-panel"><h2>How it ships</h2><p>Used for the packing slip, and to work out insured shipping. What shipping <em>costs you</em> is set on the Price tab, because it comes out of what you keep. <a href="<?= h(url('artwork', ['id' => $id, 'tab' => 'price'])) ?>">Set it there<?= (int) ($artwork['shipping_cost_minor'] ?? 0) > 0 ? ', it is currently ' . h(format_money((int) $artwork['shipping_cost_minor'], (string) $artwork['currency_code'])) : ', it is not set yet' ?></a>.</p><div class="record-fields record-fields--four"><label>Packed in <?=field_help('The container this individual work normally ships in. This work-specific choice takes priority over the default packaging in Settings.','When is this choice used?')?><select name="packing_type"><option value="box"<?= ($artwork['packing_type'] ?? 'box') === 'box' ? ' selected' : '' ?>>Box</option><option value="crate"<?= ($artwork['packing_type'] ?? '') === 'crate' ? ' selected' : '' ?>>Crate</option><option value="tube"<?= ($artwork['packing_type'] ?? '') === 'tube' ? ' selected' : '' ?>>Tube</option></select></label><label>Weight <?=field_help('The measured weight of the artwork itself, not a guess and not the packed shipping weight. Packing weight is added from your Shipping defaults when estimating.','Which weight belongs here?')?><div class="record-input-pair"><input name="weight" value="<?= h(decimal_display($artwork['weight'] ?? null)) ?>" inputmode="decimal"><select name="weight_unit"><option value="lb"<?= ($artwork['weight_unit'] ?? 'lb') === 'lb' ? ' selected' : '' ?>>pounds</option><option value="kg"<?= ($artwork['weight_unit'] ?? '') === 'kg' ? ' selected' : '' ?>>kilograms</option></select></div></label><?php if (($artwork['category'] ?? '') === 'Sculpture'): ?><label>Base diameter <?=field_help('The widest measurement across the base the sculpture stands on. It can determine the crate footprint even when the sculpture above it is narrower.','How is base diameter used?')?><input name="base_diameter" value="<?= h(decimal_display($artwork['base_diameter'] ?? null)) ?>" inputmode="decimal"></label><?php endif ?><label>Number of panels <?=field_help('How many separate physical panels or pieces travel as one artwork. Enter 1 for a single canvas or sculpture.','What counts as a panel?')?><input name="panel_count" type="number" min="1" value="<?= h($artwork['panel_count'] ?? 1) ?>"></label></div><div class="record-check-stack"><label class="record-checkbox"><input type="checkbox" name="ready_to_hang" value="1"<?= !empty($artwork['ready_to_hang']) ? ' checked' : '' ?>>Ready to hang straight out of the box <?=field_help('Switch this on only when the work arrives with the necessary hanging hardware fitted and needs no framing or preparation before installation.','When is a work ready to hang?')?></label><label class="record-checkbox"><input type="checkbox" name="decorative_frame" value="1"<?= !empty($artwork['decorative_frame']) ? ' checked' : '' ?>>Has a decorative frame <?=field_help('A visible frame that is part of how the work is presented. Do not use this for a hidden support frame or stretcher bars behind a canvas.','What counts as a decorative frame?')?></label></div></section><button class="record-save" type="submit">Save shipping details</button></form>
    <?php elseif ($active === 'paperwork'): ?>
        <?php $sale=latest_artwork_sale((int)$user['studio_id'],$id,(int)($_GET['sale_id']??0));$receiptReady=$sale&&(string)$sale['status']==='paid';$certificateReady=!$sale||$sale['status']!=='refunded';
        // A sample work shows a popup instead of opening a refused tab (owner decision, 15 October 2026).
        $samplePaper=function_exists('sample_artwork_is_sample')&&sample_artwork_is_sample($artwork); ?>
        <p class="record-section-intro">Museum.Studio writes your paperwork for you. Everything below is filled in from this record, you never type an invoice.</p>
        <?php if(!$certificateReady):?><p>This sale was fully refunded. New receipts and certificates are unavailable.</p><?php endif?>
        <?php // Wall label sits beside the Certificate and opens the Print labels sheet with this work ticked (owner decision, 17 October 2026). ?>
        <section class="record-panel"><h2>You can print this now</h2><?php if($certificateReady):?><div class="record-document"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l2.4 2.1 3.1-.5 1 3 2.8 1.5-1.3 2.9 1.3 2.9-2.8 1.5-1 3-3.1-.5L12 20l-2.4-2.1-3.1.5-1-3L2.7 12l1.3-2.9-1.3-2.9 2.8-1.5 1-3 3.1.5z"></path></svg><div><strong>Certificate of Authenticity</strong><p>The signed document proving you made this work. Collectors expect one, and it travels with the piece forever.</p></div><div class="record-document-actions"><?php if($samplePaper):?><button class="button button--secondary" type="button" data-dialog-open="sample-paperwork">Open it</button><?php else:?><a class="button button--secondary" target="_blank" href="<?=h(url('document',['artwork_id'=>$id,'type'=>'certificate']))?>">Open it</a><?php endif?></div></div><?php endif?><?php require_once __DIR__.'/fair_kit.php'; echo fair_kit_record_document(); ?></section>
        <?= fair_kit_sheet($user, list_artworks((int)$user['studio_id']), [$id])?>
        <section class="record-panel"><h2><?= $sale?'Sale paperwork':'These appear when a sale is recorded' ?></h2><p><?= $sale?'Generated from the sale and its linked collector.':'They need the buyer’s name and address, so there is nothing to do here until a sale is recorded.' ?></p><div class="record-locked-docs"><?php foreach ([['invoice','Invoice','What they owe, before they pay'],['receipt','Receipt',$receiptReady?'Proof they paid':($sale&&(string)$sale['status']==='refunded'?'Not available, the sale was refunded':'Available after payment')],['packing-slip','Packing slip','Goes in the box'],['shipping-label','Shipping label','Print and stick on the box'],['shipping-summary','Shipping summary','For the courier and your records']] as [$type,$title,$note]): ?><?php if($sale&&$samplePaper&&($type!=='receipt'||$receiptReady)):?><button type="button" data-dialog-open="sample-paperwork"><strong><?=h($title)?></strong><small><?=h($note)?></small></button><?php elseif($sale&&($type!=='receipt'||$receiptReady)):?><a target="_blank" href="<?=h(url('document',['sale_id'=>$sale['id'],'type'=>$type]))?>"><strong><?=h($title)?></strong><small><?=h($note)?></small></a><?php else:?><span><strong><?=h($title)?></strong><small><?=h($note)?></small></span><?php endif?><?php endforeach; ?></div></section>
        <?php if($samplePaper):?><dialog class="sale-refund-dialog sales-form-dialog sample-paper-dialog" id="sample-paperwork" aria-labelledby="sample-paperwork-title"><div class="sales-form-body"><button class="sale-refund-close" type="button" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button><h2 id="sample-paperwork-title">Not available for sample artworks</h2><p class="sale-manual-note">Certificates and sale paperwork are made for your own work. Add one of your works and its certificate opens here any time.</p><div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Close</button><a class="button button--primary" href="<?=h(url('artwork-new'))?>">Add your own work</a></div></div></dialog><?php endif?>
    <?php else: ?>
        <?php $historyQuery=db()->prepare('SELECT * FROM artwork_history WHERE artwork_id=:artwork_id AND studio_id=:studio_id ORDER BY created_at DESC LIMIT 100');$historyQuery->execute(['artwork_id'=>$id,'studio_id'=>$user['studio_id']]);$history=$historyQuery->fetchAll();$revisionQuery=db()->prepare('SELECT id,revision_label,created_at FROM artwork_revisions WHERE artwork_id=:artwork_id AND studio_id=:studio_id ORDER BY created_at DESC LIMIT 20');$revisionQuery->execute(['artwork_id'=>$id,'studio_id'=>$user['studio_id']]);$revisions=$revisionQuery->fetchAll(); ?>
        <div class="record-history-layout"><div><form class="record-tab-form" method="post" action="<?= h($action) ?>"><?= csrf_field() ?><input type="hidden" name="record_section" value="history"><input type="hidden" name="return_tab" value="history"><section class="record-panel"><h2>Notes only you see</h2><p>Never shown to a collector, never printed on anything.</p><textarea name="internal_notes" rows="4" placeholder="Where it has been shown, who asked about it, what the crate cost, anything you want kept with this work."><?= h($artwork['internal_notes'] ?? '') ?></textarea><button class="record-save" type="submit">Save private notes</button></section></form><section class="record-panel"><h2>Everything that has happened to this work</h2><p>Kept automatically, so you never have to remember.</p><div class="record-log"><?php foreach($history as $event):?><p><code><?=h(studio_format_date('M j, Y',$event['created_at'],(int)$user['studio_id']))?></code> <?=h($event['note'])?></p><?php endforeach?><?php if(!$history):?><p><code><?= h(studio_format_date('M j, Y',(string) $artwork['created_at'],(int)$user['studio_id'])) ?></code> You added this work</p><?php endif?></div></section><section class="record-panel record-duplicate-action"><h2>Make a separate copy</h2><p>Creates a new private draft with its own reference number. This artwork stays unchanged.</p><form method="post" action="<?=h($action)?>"><?=csrf_field()?><input type="hidden" name="record_section" value="duplicate"><button class="button button--secondary" type="submit">Make a copy of this work</button></form></section></div><section class="record-panel record-versions"><h2>Go back to an earlier version</h2><p>A copy is saved before every change, so nothing is ever lost.</p><?php if(!$revisions):?><div class="record-empty">Earlier versions appear after the next saved change.</div><?php else:?><div class="data-list"><?php foreach($revisions as $revision):?><article><div><strong><?=h($revision['revision_label'])?></strong><small><?=h(studio_format_date('M j, Y, g:i a',$revision['created_at'],(int)$user['studio_id']))?></small></div><form method="post" action="<?=h($action)?>"><?=csrf_field()?><input type="hidden" name="record_section" value="restore"><input type="hidden" name="revision_id" value="<?=$revision['id']?>"><button class="button button--secondary">Restore</button></form></article><?php endforeach?></div><?php endif?></section></div>
    <?php endif;
}
