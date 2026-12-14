<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';

/**
 * The seller address lines on paperwork: the business address under Settings,
 * Selling when it is saved, otherwise the Studio address.
 *
 * @return list<string>
 */
function document_business_address_lines(int $studioId): array
{
    $profile = null;
    if (function_exists('studio_tax_load_profile') && function_exists('db')) {
        try {
            $profile = studio_tax_load_profile(db(), $studioId);
        } catch (Throwable) {
            $profile = null;
        }
    }
    if (is_array($profile) && trim((string) ($profile['address_line1'] ?? '')) !== '') {
        $country = strtoupper((string) ($profile['country_code'] ?? ''));
        $names = function_exists('studio_country_names') ? ['US' => 'United States'] + studio_country_names() : [];
        return array_values(array_filter([
            trim((string) $profile['address_line1']),
            trim((string) ($profile['address_line2'] ?? '')),
            trim(implode(', ', array_filter([trim((string) ($profile['city'] ?? '')), trim((string) ($profile['state_code'] ?? '')), trim((string) ($profile['postal_code'] ?? ''))]))),
            $names[$country] ?? $country,
        ], static fn (string $line): bool => $line !== ''));
    }
    return array_values(array_filter([
        trim((string) studio_setting($studioId, 'studio_address', '')),
        trim(implode(', ', array_filter([
            trim((string) studio_setting($studioId, 'studio_city', '')),
            trim((string) studio_setting($studioId, 'studio_region', '')),
            trim((string) studio_setting($studioId, 'studio_postal', '')),
        ]))),
    ], static fn (string $line): bool => $line !== ''));
}

function latest_artwork_sale(int $studioId, int $artworkId, int $saleId = 0): ?array
{
    $query = db()->prepare(
        'SELECT s.*,c.name contact_name,c.email contact_email,c.address_line1,c.address_line2,c.phone contact_phone,c.city,c.region,c.postal_code,c.country_code
         FROM sales s LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id
         WHERE s.studio_id=:studio_id AND s.artwork_id=:artwork_id' . ($saleId > 0 ? ' AND s.id=' . $saleId : '') . '
         ORDER BY s.created_at DESC LIMIT 1'
    );
    $query->execute(['studio_id' => $studioId, 'artwork_id' => $artworkId]);
    $row = $query->fetch();
    return $row ?: null;
}

function render_document_page(array $user): void
{
    $labels = [
        'certificate' => 'Certificate of Authenticity',
        'invoice' => 'Invoice',
        'receipt' => 'Receipt',
        'packing-slip' => 'Packing Slip',
        'shipping-label' => 'Shipping Label',
        'shipping-summary' => 'Shipping Summary',
    ] + COMMISSION_DOCUMENT_TYPES;
    $type = (string) ($_GET['type'] ?? '');
    if (!isset($labels[$type])) {
        http_response_code(404);
        render_not_found($user);
        return;
    }

    $studioId = (int) $user['studio_id'];
    $saleId = (int) ($_GET['sale_id'] ?? 0);
    $artworkId = (int) ($_GET['artwork_id'] ?? 0);
    $sale = null;
    if ($saleId > 0) {
        $query = db()->prepare(
            'SELECT s.*,c.name contact_name,c.email contact_email,c.address_line1,c.address_line2,c.phone contact_phone,c.city,c.region,c.postal_code,c.country_code
             FROM sales s LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id
             WHERE s.id=:id AND s.studio_id=:studio_id'
        );
        $query->execute(['id' => $saleId, 'studio_id' => $studioId]);
        $sale = $query->fetch() ?: null;
        if ($sale === null) {
            http_response_code(404);
            render_not_found($user);
            return;
        }
        $artworkId = (int) $sale['artwork_id'];
    }

    $art = get_artwork($studioId, $artworkId);
    if ($art === null) {
        http_response_code(404);
        render_not_found($user);
        return;
    }
    if (sample_artwork_is_sample($art)) {
        http_response_code(403);
        flash('error', 'Sample artworks cannot issue certificates, invoices, receipts or shipping documents. Add your own artwork first.');
        redirect(url('artwork', ['id' => $artworkId, 'tab' => 'paperwork']));
    }
    if ($sale === null) $sale = latest_artwork_sale($studioId, $artworkId);
    if($sale && $sale['status']==='refunded' && in_array($type,['receipt','certificate'],true)){http_response_code(409);flash('error','This sale was fully refunded. A new receipt or certificate cannot be issued for it.');redirect(url('artwork',['id'=>$artworkId,'tab'=>'paperwork']));}
    if ($type !== 'certificate' && $sale === null) {
        http_response_code(404);
        render_not_found($user);
        return;
    }
    if ($type === 'receipt' && !in_array((string) $sale['status'], ['paid', 'refunded'], true)) {
        http_response_code(409);
        flash('error', 'A receipt is proof of payment, so it is available only after this sale is marked paid.');
        redirect(url('artwork', ['id' => $artworkId, 'tab' => 'paperwork']));
    }

    $number = strtoupper(substr($type, 0, 3)) . '-' . $art['inventory_id'] . ($sale ? '-' . $sale['id'] : '');
    $studioEmail = trim((string) studio_setting($studioId, 'studio_email', (string) $user['email']));
    // Invoices and receipts print the business address saved under Settings,
    // Selling; the Studio address stays the return address for shipping. The
    // certificate prints the city and website, never an address (issue #807). A studio that has not filled in Selling keeps its Studio address
    // (owner decision, 14 October 2026).
    $studioAddress = trim(implode("\n", array_filter([
        ...document_business_address_lines($studioId),
        $studioEmail,
        trim((string) studio_setting($studioId, 'studio_phone', '')),
    ])));

    $recipientAddress = trim(implode("\n", array_filter([
        trim((string)($sale['address_line1']??'')),
        trim((string)($sale['address_line2']??'')),
        trim(implode(', ',array_filter([$sale['city']??'', $sale['region']??'', $sale['postal_code']??'']))),
        trim((string)($sale['country_code']??'')),
    ])));
    $snapshot = [
        'artwork' => $art['inventory_id'], 'title' => $art['title'],
        'sale_id' => $sale['id'] ?? null, 'document_type' => $type,
        'payment_status' => $sale['status'] ?? null, 'created_at' => gmdate('c'),
        'sender_name' => $user['studio_name'], 'sender_address' => $studioAddress,
        'recipient_name' => $sale['contact_name'] ?? null, 'recipient_address' => $recipientAddress,
    ];
    if (in_array($type, ['invoice', 'receipt'], true)) {
        require_once __DIR__.'/invoice_details.php';
        $invoiceSettings = [];
        foreach (['tax_label','tax_number','tax_jurisdiction','number_format','invoice_seller_name','invoice_payment_terms'] as $key) {
            $invoiceSettings[$key] = (string)studio_setting($studioId, $key, '');
        }
        // How this studio writes amounts and dates today, kept with the document.
        $invoiceSettings['number_format'] = studio_number_style($studioId);
        $snapshot['date_format'] = studio_date_style($studioId);
        $snapshot['paid_date_display'] = !empty($sale['paid_at']) ? studio_format_date('j M Y', (string)$sale['paid_at'], $studioId) : '';
        $snapshot['issue_date'] = studio_format_date('Y-m-d', $snapshot['created_at'], $studioId);
        $snapshot['sale_date'] = (string)($sale['sold_on'] ?? '');
        $snapshot['sender_country'] = (string)($user['country_code'] ?? '');
        if (trim($invoiceSettings['invoice_seller_name']) !== '') $snapshot['sender_name'] = $invoiceSettings['invoice_seller_name'];
        // A studio abroad whose price includes its tax shows it inside the price (issue #676).
        $vatIncluded = invoice_vat_included_terms(db(), $studioId, (int) ($sale['id'] ?? 0));
        if ($vatIncluded !== null) $sale['vat_included'] = $vatIncluded;
        $snapshot = invoice_document_snapshot($snapshot, $art, $sale, $invoiceSettings);
        require_once __DIR__.'/invoice_preparation.php';
        $issued = invoice_prepared_document(db(), $user, $art, $sale, $snapshot, $type, $number);
        if ($issued === null) return;
        render_invoice_document($user, $art, $sale, $issued);
        return;
    }
    $now = gmdate('Y-m-d H:i:s');
    db()->prepare(
        'INSERT INTO sale_documents (studio_id,artwork_id,sale_id,contact_id,document_type,document_number,snapshot_json,created_at,updated_at)
         VALUES (:studio_id,:artwork_id,:sale_id,:contact_id,:type,:number,:snapshot,:created_at,:updated_at)
         ON DUPLICATE KEY UPDATE document_number=VALUES(document_number),snapshot_json=VALUES(snapshot_json),updated_at=VALUES(updated_at)'
    )->execute([
        'studio_id' => $studioId, 'artwork_id' => $artworkId,
        'sale_id' => $sale['id'] ?? null, 'contact_id' => $sale['contact_id'] ?? null,
        'type' => $type, 'number' => $number,
        'snapshot' => json_encode($snapshot, JSON_UNESCAPED_SLASHES),
        'created_at' => $now, 'updated_at' => $now,
    ]);

    if (isset(COMMISSION_DOCUMENT_TYPES[$type])) {
        if ($sale === null || empty($sale['is_commission'])) {
            http_response_code(404);
            render_not_found($user);
            return;
        }
        render_commission_document($user, $type, $sale, $art, $number, $studioAddress, $recipientAddress);
        return;
    }
    if ($type === 'certificate') {
        require_once __DIR__ . '/certificate.php';
        render_artwork_certificate($user, $art);
        return;
    }
    if ($type === 'shipping-label') {
        require_once __DIR__ . '/shipping_label.php';
        render_shipping_label($user, $sale, $artworkId);
        return;
    }
    $partyLabel = $type === 'certificate' ? 'Artist' : 'Collector';
    $partyName = $type === 'certificate' ? (string) $user['display_name'] : (string) ($sale['contact_name'] ?? 'Not recorded');
    $partyEmail = $type === 'certificate' ? $studioEmail : (string) ($sale['contact_email'] ?? '');
    render_head($labels[$type], 'document-page');
    ?>
    <main class="document-sheet">
      <div class="document-tools"><button type="button" data-print>Print or save as PDF</button><a href="<?= h(url('artwork', ['id' => $artworkId, 'tab' => 'paperwork'])) ?>">Back to artwork</a></div>
      <header><p class="eyebrow"><?= h($user['studio_name']) ?></p><h1><?= h($labels[$type]) ?></h1><strong><?= h($number) ?></strong></header>
      <section class="document-grid document-parties">
        <div><span>From</span><strong><?=h($user['studio_name'])?></strong><p><?= $studioAddress!==''?nl2br(h($studioAddress)):'Studio address not recorded' ?></p></div>
        <div><span><?=in_array($type,['packing-slip','shipping-summary'],true)?'Ship to':($type==='invoice'?'Bill to':'Receipt for')?></span><strong><?=h($partyName)?></strong><p><?= $recipientAddress!==''?nl2br(h($recipientAddress)):'Recipient address not recorded' ?></p><?php if($partyEmail!==''):?><p><?=h($partyEmail)?></p><?php endif?><?php if(!empty($sale['contact_phone'])):?><p><?=h($sale['contact_phone'])?></p><?php endif?></div>
      </section>
      <section class="document-grid">
        <div><span>Artwork</span><strong><?= h($art['title']) ?></strong><p><?= h($art['inventory_id']) ?><br><?= h($art['year_created']) ?>, <?= h($art['medium_materials']) ?><br><?= h(decimal_display($art['height']) . ' × ' . decimal_display($art['width']) . ($art['depth'] ? ' × ' . decimal_display($art['depth']) : '') . ' ' . $art['dimension_unit']) ?></p></div>

      </section>
      <?php if ($type === 'certificate'): ?>
        <section class="document-copy"><p>I certify that the artwork described above is an original work created by me. This certificate belongs with the artwork as its permanent record.</p><div class="signature-line"><span>Artist signature</span><span>Date</span></div></section>
      <?php elseif ($type === 'shipping-summary'): ?>
        <?php require_once __DIR__.'/shipping_document.php'; render_shipping_document_details($sale,$art); ?>
      <?php else: ?>
        <section class="document-grid"><div><span>The parcel</span><p><?= h(ucfirst((string) ($art['packing_type'] ?? 'box'))) ?><?php if (!empty($art['weight'])): ?><br><?= h(decimal_display($art['weight']) . ' ' . ($art['weight_unit'] ?? 'lb')) ?><?php endif ?><?php if (!empty($art['panel_count']) && (int) $art['panel_count'] > 1): ?><br><?= (int) $art['panel_count'] ?> panels<?php endif ?><?php if (!empty($art['ready_to_hang'])): ?><br>Ready to hang<?php endif ?></p></div></section>
      <?php endif ?>
      <?php if ($type !== 'certificate' && trim((string) ($sale['shipping_terms_note'] ?? '')) !== ''): ?><p><?= nl2br(h((string) $sale['shipping_terms_note'])) ?></p><?php endif ?>
      <footer><?= h($user['studio_name']) ?></footer>
    </main>
    </body></html><?php
}
