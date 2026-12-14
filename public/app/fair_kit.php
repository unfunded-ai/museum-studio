<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/ui_text.php';
require_once __DIR__ . '/fair_kit_pdf.php';
require_once __DIR__ . '/fair_kit_qr.php';

/*
 * Print labels (issue #759, owner yes 17 October 2026; the code still says fair
 * kit). Before a fair, open studio or show the artist ticks the works they are
 * bringing and downloads one PDF: a wall label for each work, a booth price list
 * and, where the plan includes it, a QR code on each label that opens the work
 * on the artist's own website.
 *
 * Ways in: Print labels under ••• on Your works, Wall label beside the
 * Certificate on each work's Paperwork tab, and Search (Go to and Documents).
 *
 * Every fact comes from the artwork record. AI writes nothing and nothing is
 * guessed: a fact the record does not hold is left off. Labels, the price list
 * and QR codes.
 */

const FAIR_KIT_MAX_WORKS = 500;

/** The label sizes the sheet offers. The first is the default. */
function fair_kit_label_sizes(): array
{
    return [
        '2x4' => t('fair_kit.size.2x4', '2 x 4 in labels, 10 on a sheet'),
        '3x5' => t('fair_kit.size.3x5', '3 x 5 in cards, 3 on a sheet'),
    ];
}

/** The choices from the print sheet, made safe. A plan without the paper choice gets the studio's own paper. */
function fair_kit_options(array $input, int $studioId, string $countryCode = ''): array
{
    $label = is_string($input['label'] ?? null) && isset(fair_kit_label_sizes()[$input['label']]) ? $input['label'] : '2x4';
    $paper = studio_paper($studioId, $countryCode);
    if (in_array($input['paper'] ?? null, studio_paper_sizes(), true)) $paper = (string) $input['paper'];
    $ids = [];
    foreach (is_array($input['works'] ?? null) ? $input['works'] : [] as $raw) {
        if (!is_string($raw) && !is_int($raw)) continue;
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false && !in_array($id, $ids, true)) $ids[] = $id;
        if (count($ids) >= FAIR_KIT_MAX_WORKS) break;
    }
    return ['label' => $label, 'paper' => $paper, 'price_list' => !empty($input['price_list']), 'works' => $ids];
}

/** The chosen works of this studio, in the order the artist chose them. Works of another studio are never read. */
function fair_kit_works(int $studioId, array $ids): array
{
    if ($ids === []) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $query = db()->prepare(
        "SELECT a.id,a.slug,a.title,a.year_created,a.medium_materials,a.height,a.width,a.depth,a.dimension_unit,a.price_minor,a.currency_code,a.availability_status,a.updated_at,i.storage_path primary_image
         FROM artworks a LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0
         WHERE a.studio_id=? AND a.deleted_at IS NULL AND a.id IN ($marks)"
    );
    $query->execute([$studioId, ...$ids]);
    $byId = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $byId[(int) $row['id']] ??= $row;
    $works = [];
    foreach ($ids as $id) if (isset($byId[$id])) $works[] = $byId[$id];
    return $works;
}

/** The artist's name, as the certificate prints it. */
function fair_kit_artist_name(array $user): string
{
    $studioId = (int) $user['studio_id'];
    return trim((string) studio_setting($studioId, 'public_artist_name', studio_setting($studioId, 'profile_display_name', $user['display_name'] ?? '')));
}

/** What the label says about the price: the price, or Sold, Not for sale or Price on request, as the record says. */
function fair_kit_price_text(array $art): string
{
    $status = (string) ($art['availability_status'] ?? '');
    if ($status === 'sold') return t('fair_kit.sold', 'Sold');
    if ($status === 'not_for_sale') return t('fair_kit.not_for_sale', 'Not for sale');
    if ((int) ($art['price_minor'] ?? 0) > 0) return format_money((int) $art['price_minor'], (string) $art['currency_code']);
    return t('fair_kit.price_on_request', 'Price on request');
}

/** The facts on one label, straight from the record. An empty string means the record does not hold it. */
function fair_kit_label_facts(array $art, string $artist): array
{
    $year = (int) ($art['year_created'] ?? 0);
    $dimensions = array_values(array_filter([decimal_display($art['height'] ?? null), decimal_display($art['width'] ?? null), decimal_display($art['depth'] ?? null)], static fn (string $part): bool => $part !== '' && $part !== '0'));
    return [
        'artist' => trim($artist),
        'title' => trim((string) ($art['title'] ?? '')),
        'year' => $year > 0 ? (string) $year : '',
        'medium' => trim((string) ($art['medium_materials'] ?? '')),
        'size' => $dimensions === [] ? '' : trim(implode(' × ', $dimensions) . ' ' . (string) ($art['dimension_unit'] ?? '')),
        'price' => fair_kit_price_text($art),
    ];
}

/**
 * The address of the artist's Studio website, only while it opens for visitors:
 * the same checks as the certificate's website line. Null means no QR codes.
 */
function fair_kit_website_origin(int $studioId): ?string
{
    if (!function_exists('microsite_get') || !function_exists('microsite_install_origin')) return null;
    try {
        $site = microsite_get(db(), $studioId);
        if ($site === null) return null;
        if (empty($site['is_online']) || $site['published'] === null) return null;
        if (function_exists('studio_website_online') && !studio_website_online($studioId, $site)) return null;
        $origin = microsite_install_origin();
        return $origin === '' ? null : $origin;
    } catch (Throwable) {
        return null;
    }
}

/**
 * What each label's QR code opens: the work's own page on the artist's website.
 * Only on a plan that includes Print labels, only while the website is online, and
 * only for works a visitor can open there. A code that opens nothing is never printed.
 *
 * @return array<int, string> artwork id => address
 */
function fair_kit_qr_addresses(int $studioId, array $works): array
{
    $origin = fair_kit_website_origin($studioId);
    if ($origin === null || !function_exists('public_artwork')) return [];
    $addresses = [];
    foreach ($works as $work) {
        $public = public_artwork($studioId, (int) $work['id']);
        if ($public === null) continue;
        $addresses[(int) $work['id']] = fair_kit_work_address($origin, $public);
    }
    return $addresses;
}

/** The work's page on a website, the address a visitor's phone opens. */
function fair_kit_work_address(string $origin, array $art): string
{
    $slug = trim((string) ($art['slug'] ?? ''));
    return $origin . website_url('artwork', [], $slug, (int) $art['id']);
}

/** A small JPEG of the work's main image for the price list, or null when there is none to read. */
function fair_kit_thumbnail(string $storagePath): ?array
{
    if (trim($storagePath) === '' || !function_exists('media_absolute_path')) return null;
    try {
        $path = media_absolute_path($storagePath);
    } catch (Throwable) {
        return null;
    }
    if (!is_file($path)) return null;
    try {
        if (class_exists('Imagick')) {
            $image = new Imagick();
            $image->setOption('jpeg:size', '600x600');
            $image->readImage($path . '[0]');
            $image->thumbnailImage(300, 300, true);
            $image->setImageBackgroundColor('white');
            $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $image->setImageColorspace(Imagick::COLORSPACE_SRGB);
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(82);
            $image->stripImage();
            $result = ['data' => $image->getImageBlob(), 'w' => $image->getImageWidth(), 'h' => $image->getImageHeight()];
            $image->clear();
            return $result;
        }
        if (!function_exists('imagecreatefromstring')) return null;
        $size = @getimagesize($path);
        if (!is_array($size) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 25000000) return null;
        $source = @imagecreatefromstring((string) file_get_contents($path));
        if (!$source) return null;
        $scale = min(1, 300 / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $small = imagecreatetruecolor($width, $height);
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        imagedestroy($source);
        ob_start();
        imagejpeg($small, null, 82);
        $data = (string) ob_get_clean();
        imagedestroy($small);
        return ['data' => $data, 'w' => $width, 'h' => $height];
    } catch (Throwable) {
        return null;
    }
}

/** Where the labels sit on the paper, in points. 2 x 4 in on US Letter lines up with Avery 5163, 3 x 5 in with Avery 5388. */
function fair_kit_sheet_layout(string $label, string $paper): array
{
    [$pageWidth, $pageHeight] = $paper === 'A4' ? [595.28, 841.89] : [612.0, 792.0];
    if ($label === '3x5') {
        return ['page' => [$pageWidth, $pageHeight], 'w' => 360.0, 'h' => 216.0, 'cols' => 1, 'rows' => 3, 'left' => ($pageWidth - 360) / 2, 'top' => ($pageHeight - 648) / 2, 'gap' => 0.0, 'cut' => true];
    }
    if ($paper === 'A4') {
        return ['page' => [$pageWidth, $pageHeight], 'w' => 288.0, 'h' => 144.0, 'cols' => 2, 'rows' => 5, 'left' => ($pageWidth - 585) / 2, 'top' => ($pageHeight - 720) / 2, 'gap' => 9.0, 'cut' => true];
    }
    return ['page' => [$pageWidth, $pageHeight], 'w' => 288.0, 'h' => 144.0, 'cols' => 2, 'rows' => 5, 'left' => 11.25, 'top' => 36.0, 'gap' => 13.5, 'cut' => false];
}

/**
 * The whole kit as one PDF: the labels, then the price list when asked for.
 *
 * @param array<int, string> $addresses artwork id => what its QR code opens
 * @param ?callable(array): ?array $picture the work's small image for the price list
 */
function fair_kit_pdf(array $works, array $options, string $artist, string $website, array $addresses, ?callable $picture = null): string
{
    $picture ??= static fn (array $work): ?array => fair_kit_thumbnail((string) ($work['primary_image'] ?? ''));
    $pdf = new FairKitPdf(t('fair_kit.document_title', 'Labels, {artist}', ['artist' => $artist]));
    $layout = fair_kit_sheet_layout((string) $options['label'], (string) $options['paper']);
    $perSheet = $layout['cols'] * $layout['rows'];
    foreach (array_values($works) as $index => $work) {
        $slot = $index % $perSheet;
        if ($slot === 0) $pdf->addPage(...$layout['page']);
        $x = $layout['left'] + ($slot % $layout['cols']) * ($layout['w'] + $layout['gap']);
        $top = $layout['top'] + intdiv($slot, $layout['cols']) * $layout['h'];
        if ($layout['cut']) $pdf->box($x, $top, $layout['w'], $layout['h'], 0.82, 0.4);
        $address = $addresses[(int) $work['id']] ?? null;
        fair_kit_draw_label($pdf, $x, $top, $layout['w'], $layout['h'], fair_kit_label_facts($work, $artist), $address === null ? null : FairKitQr::matrix($address), $options['label'] === '3x5');
    }
    if (!empty($options['price_list'])) fair_kit_draw_price_list($pdf, $works, $layout['page'], $artist, $website, $picture);
    return $pdf->output();
}

/** One wall label. The price sits at the bottom; a QR code, when there is one, at the bottom right. */
function fair_kit_draw_label(FairKitPdf $pdf, float $x, float $top, float $width, float $height, array $facts, ?array $qr, bool $large): void
{
    $scale = $large ? 1.3 : 1.0;
    $pad = $large ? 20.0 : 13.0;
    $qrSize = $large ? 104.0 : 78.0;
    if ($qr !== null) $pdf->qr($x + $width - $pad / 2 - $qrSize, $top + $height - $pad / 2 - $qrSize, $qrSize, $qr);
    $textWidth = $width - 2 * $pad - ($qr !== null ? $qrSize - $pad / 2 + 4 : 0);
    $left = $x + $pad;
    $line = 11.0 * $scale;
    $cursor = $top + $pad + 7.0 * $scale;
    foreach (FairKitPdf::wrap(mb_strtoupper($facts['artist']), false, 7.0 * $scale, $textWidth, 1) as $text) $pdf->text($left, $cursor, $text, false, 7.0 * $scale, 0.38);
    $cursor += 6.0 * $scale;
    foreach (FairKitPdf::wrap($facts['title'], true, 11.0 * $scale, $textWidth, 2) as $text) {
        $cursor += 13.0 * $scale;
        $pdf->text($left, $cursor, $text, true, 11.0 * $scale);
    }
    $cursor += 2.0 * $scale;
    $priceBaseline = $top + $height - $pad;
    $room = (int) floor(($priceBaseline - 14.0 * $scale - $cursor) / $line);
    $fixed = ($facts['year'] !== '' ? 1 : 0) + ($facts['size'] !== '' ? 1 : 0);
    $details = [];
    if ($facts['year'] !== '') $details[] = [FairKitPdf::encode($facts['year'])];
    if ($facts['medium'] !== '') $details[] = FairKitPdf::wrap($facts['medium'], false, 8.5 * $scale, $textWidth, max(1, min($large ? 3 : 2, $room - $fixed)));
    if ($facts['size'] !== '') $details[] = [FairKitPdf::encode($facts['size'])];
    foreach ($details as $lines) {
        foreach ($lines as $text) {
            if ($cursor + $line > $priceBaseline - 12.0 * $scale) break 2;
            $cursor += $line;
            $pdf->text($left, $cursor, $text, false, 8.5 * $scale, 0.2);
        }
    }
    foreach (FairKitPdf::wrap($facts['price'], true, 10.0 * $scale, $textWidth, 1) as $text) $pdf->text($left, $priceBaseline, $text, true, 10.0 * $scale);
}

/** The booth price list: one row per work, in the artist's order, with a small image, title, size, medium and price. */
function fair_kit_draw_price_list(FairKitPdf $pdf, array $works, array $page, string $artist, string $website, callable $picture): void
{
    [$pageWidth, $pageHeight] = $page;
    $margin = 54.0;
    $rowHeight = 70.0;
    $first = 118.0;
    $perPage = max(1, (int) floor(($pageHeight - $first - 60) / $rowHeight));
    $pages = max(1, (int) ceil(count($works) / $perPage));
    $imageSize = 54.0;
    $textLeft = $margin + $imageSize + 16;
    $priceRight = $pageWidth - $margin;
    $textWidth = $priceRight - 120 - $textLeft;
    foreach (array_values($works) as $index => $work) {
        $slot = $index % $perPage;
        if ($slot === 0) {
            $pdf->addPage($pageWidth, $pageHeight);
            $pageNumber = intdiv($index, $perPage) + 1;
            foreach (FairKitPdf::wrap($artist, true, 18, $pageWidth - 2 * $margin - 120, 1) as $text) $pdf->text($margin, $margin + 16, $text, true, 18);
            if ($website !== '') $pdf->text($margin, $margin + 32, FairKitPdf::encode($website), false, 9.5, 0.42);
            $pdf->textRight($priceRight, $margin + 16, FairKitPdf::encode(t('fair_kit.price_list', 'Price list')), false, 11, 0.42);
            $pdf->line($margin, $first - 12, $priceRight, $first - 12, 0.2, 0.8);
            if ($pages > 1) {
                $footer = FairKitPdf::encode(t('fair_kit.page_of', 'Page {page} of {pages}', ['page' => $pageNumber, 'pages' => $pages]));
                $pdf->text(($pageWidth - FairKitPdf::width($footer, false, 8)) / 2, $pageHeight - 32, $footer, false, 8, 0.5);
            }
        }
        $top = $first + $slot * $rowHeight;
        $image = $picture($work);
        if (is_array($image) && ($image['data'] ?? '') !== '') $pdf->jpeg('Im' . (int) $work['id'], (string) $image['data'], (int) $image['w'], (int) $image['h'], $margin, $top, $imageSize, $imageSize);
        $facts = fair_kit_label_facts($work, $artist);
        $cursor = $top + 12;
        foreach (FairKitPdf::wrap($facts['title'], true, 11, $textWidth, 2) as $i => $text) {
            if ($i > 0) $cursor += 13;
            $pdf->text($textLeft, $cursor, $text, true, 11);
        }
        $pdf->textRight($priceRight, $top + 12, FairKitPdf::encode($facts['price']), true, 11);
        if ($facts['size'] !== '') { $cursor += 13; $pdf->text($textLeft, $cursor, FairKitPdf::encode($facts['size']), false, 9.5, 0.3); }
        foreach (FairKitPdf::wrap($facts['medium'], false, 9.5, $textWidth, 2) as $text) {
            if ($cursor + 12 > $top + $rowHeight - 8) break;
            $cursor += 12;
            $pdf->text($textLeft, $cursor, $text, false, 9.5, 0.3);
        }
        $pdf->line($margin, $top + $rowHeight - 6, $priceRight, $top + $rowHeight - 6, 0.88, 0.5);
    }
}

/** Download PDF: the kit for the ticked works, built from their records. */
function fair_kit_download(array $user): never
{
    $studioId = (int) $user['studio_id'];
    $options = fair_kit_options($_GET, $studioId, (string) ($user['country_code'] ?? ''));
    $works = fair_kit_works($studioId, $options['works']);
    if ($works === []) {
        flash('error', t('fair_kit.none', 'Tick at least one work to print labels.'));
        redirect(url('artworks'));
    }
    require_once __DIR__ . '/certificate.php';
    @set_time_limit(120);
    $pdf = fair_kit_pdf($works, $options, fair_kit_artist_name($user), certificate_website($studioId), fair_kit_qr_addresses($studioId, $works));
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="labels.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
}

/**
 * The address that opens Your works with the print sheet showing, and one work
 * already ticked when there is one.
 */
function fair_kit_sheet_url(int $artworkId = 0): string
{
    return url('artworks', ['labels' => 'open'] + ($artworkId > 0 ? ['tick' => $artworkId] : []));
}

/** Print labels under ••• on Your works, and its print sheet. A link from Search opens the sheet at once. */
function fair_kit_menu(array $user, array $artworks): string
{
    $open = ($_GET['labels'] ?? '') === 'open';
    $tick = $open ? (int) ($_GET['tick'] ?? 0) : 0;
    ob_start(); ?>
    <details class="ui-menu works-more"><summary class="ui-more-button" aria-label="<?= h(t('fair_kit.more', 'More for your works')) ?>"><span aria-hidden="true">•••</span></summary><div class="ui-menu-panel"><button class="ui-menu-item" type="button" data-dialog-open="fair-kit" aria-haspopup="dialog"><?= h(t('fair_kit.menu', 'Print labels')) ?><small><?= h(t('fair_kit.menu_note', 'Wall labels and a price list')) ?></small></button></div></details>
    <?php return (string) ob_get_clean() . fair_kit_sheet($user, $artworks, $tick > 0 ? [$tick] : [], $open) . '<script defer src="' . h(asset_url('assets/fair-kit.js')) . '"></script>';
}

/**
 * Wall label on an artwork's Paperwork tab, styled exactly like the Certificate
 * beside it (owner decision, 17 October 2026). It opens the print sheet with
 * this work ticked; the artist can tick more there.
 */
function fair_kit_record_document(): string
{
    return '<div class="record-document"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4v7.6a1 1 0 0 0 .3.7l9.4 9.4a1 1 0 0 0 1.4 0l7.6-7.6a1 1 0 0 0 0-1.4L12.3 3.3a1 1 0 0 0-.7-.3H4a1 1 0 0 0-1 1Z"></path><circle cx="7.5" cy="7.5" r="1.4"></circle></svg>'
        . '<div><strong>' . h(t('fair_kit.document', 'Wall label')) . '</strong><p>' . h(t('fair_kit.document_note', 'A label to hang beside the work at a fair, open studio or show, with a price list for your table. Tick more works to print them together.')) . '</p></div>'
        . '<div class="record-document-actions"><button class="button button--secondary" type="button" data-dialog-open="fair-kit" aria-haspopup="dialog">' . h(t('fair_kit.document_open', 'Open it')) . '</button></div></div>';
}

/**
 * The print sheet: tick works, choose the label size and paper, download one PDF.
 *
 * @param list<int> $ticked works ticked when the sheet opens
 */
function fair_kit_sheet(array $user, array $artworks, array $ticked = [], bool $open = false): string
{
    $studioId = (int) $user['studio_id'];
    $paper = studio_paper($studioId, (string) ($user['country_code'] ?? ''));
    $ticked = array_values(array_intersect(array_map('intval', array_column($artworks, 'id')), array_map('intval', $ticked)));
    $count = count($ticked);
    $countText = $count === 0 ? t('fair_kit.count_none', 'No works ticked yet.') : ($count === 1 ? t('fair_kit.count_one', '1 work ticked') : t('fair_kit.count_many', '{count} works ticked', ['count' => $count]));
    ob_start(); ?>
    <dialog class="sale-refund-dialog sales-form-dialog sale-small-dialog fair-kit-dialog" id="fair-kit" aria-labelledby="fair-kit-title"<?= $open ? ' data-fair-kit-open' : '' ?>><div class="sales-manual sales-form-body">
      <button class="sale-refund-close" type="button" aria-label="<?= h(t('fair_kit.close', 'Close')) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
      <h2 id="fair-kit-title"><?= h(t('fair_kit.title', 'Print labels and a price list')) ?></h2>
      <p class="sale-manual-note"><?= h(t('fair_kit.note', 'Tick the works you want labels for. Every label is printed from the artwork record, and a fact the record does not hold is left off.')) ?></p>
      <form class="module-form" method="get" action="./" data-fair-kit-form>
        <input type="hidden" name="page" value="fair-kit">
        <div class="rent-works-label" data-fair-kit-count data-none="<?= h(t('fair_kit.count_none', 'No works ticked yet.')) ?>" data-one="<?= h(t('fair_kit.count_one', '1 work ticked')) ?>" data-many="<?= h(t('fair_kit.count_many', '{count} works ticked')) ?>" role="status"><?= h($countText) ?></div>
        <div class="rent-works">
          <?php foreach ($artworks as $work): $src = !empty($work['primary_image']) ? public_versioned_image_url((string) $work['primary_image'], $work['updated_at'] ?? '') : ''; ?>
          <label class="rent-work"><input type="checkbox" name="works[]" value="<?= (int) $work['id'] ?>" data-fair-kit-work<?= in_array((int) $work['id'], $ticked, true) ? ' checked' : '' ?>><?php if ($src !== ''): ?><img src="<?= h($src) ?>" alt="" loading="lazy"><?php else: ?><span class="rent-work-blank"></span><?php endif ?><span><?= h($work['title']) ?><small><?= h((string) $work['inventory_id']) ?></small></span><span><?= h(fair_kit_price_text($work)) ?></span></label>
          <?php endforeach ?>
        </div>
        <div class="form-grid">
          <label><?= h(t('fair_kit.label_size', 'Label size')) ?><select name="label"><?php foreach (fair_kit_label_sizes() as $value => $name): ?><option value="<?= h($value) ?>"><?= h($name) ?></option><?php endforeach ?></select></label>
          <label><?= h(t('fair_kit.paper', 'Paper')) ?> <?= field_help(t('fair_kit.paper_help', 'The paper size the labels and the price list are made for, US Letter or A4. It starts as the paper saved in Settings, Selling.'), t('fair_kit.paper_help_label', 'Which paper should I choose?')) ?><select name="paper"<?= ''?>><?php foreach (studio_paper_sizes() as $size): ?><option value="<?= h($size) ?>"<?= $paper === $size ? ' selected' : '' ?>><?= h($size === 'A4' ? 'A4' : t('fair_kit.paper_letter', 'US Letter')) ?></option><?php endforeach ?></select></label>
        </div>
        <label class="rent-check"><input type="checkbox" name="price_list" value="1" checked><?= h(t('fair_kit.price_list_choice', 'Add a price list for the booth')) ?></label>
        <p class="sale-manual-note"><?= h(t('fair_kit.true_size', 'Print at 100% (Actual size) so the labels come out at their true size.')) ?></p>
        <div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close><?= h(t('fair_kit.cancel', 'Cancel')) ?></button><button class="button button--primary" type="submit" data-fair-kit-download<?= $count === 0 ? ' disabled' : '' ?>><?= h(t('fair_kit.download', 'Download PDF')) ?></button></div>
      </form>
    </div></dialog>
    <?php return (string) ob_get_clean();
}
