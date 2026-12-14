<?php
declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/studio_formats.php';
require_once __DIR__.'/tax/price_tax_area.php';

/** Display details only. Registration identifiers never set a tax rate. */
function invoice_tax_details(array $input): array
{
    $details = [];
    foreach (['tax_label'=>40, 'tax_number'=>120, 'tax_jurisdiction'=>120] as $key=>$limit) {
        $raw = $input[$key] ?? '';
        if (!is_string($raw) || preg_match('/[\x00-\x1F\x7F]/u', $raw) !== 0) {
            throw new InvalidArgumentException('Enter invoice tax details as a single line of text.');
        }
        $value = trim($raw);
        if (preg_match_all('/./us', $value) > $limit) {
            throw new InvalidArgumentException('Invoice tax '.str_replace('tax_', '', $key).' must be '.$limit.' characters or fewer.');
        }
        $details[$key] = $value;
    }
    return $details;
}

function invoice_identity_details(array $input): array
{
    $details = [];
    foreach (['invoice_seller_name'=>120, 'invoice_payment_terms'=>240] as $key=>$limit) {
        $raw = $input[$key] ?? '';
        if (!is_string($raw) || preg_match('/[\x00-\x1F\x7F]/u', $raw) !== 0 || preg_match_all('/./us', trim($raw)) > $limit) {
            throw new InvalidArgumentException('Use a single line for the invoice business name (up to 120 characters) and payment terms (up to 240 characters).');
        }
        $details[$key] = trim($raw);
    }
    return $details;
}

/** Keep the existing currency representation and money units. */
function invoice_format_money(int $minor, string $currency, string $numberFormat): string
{
    // The style saved on the document, never today's setting: issued paperwork keeps its look.
    return format_money($minor, $currency, in_array($numberFormat, ['4.500,00', '4 500,00'], true) ? $numberFormat : '4,500.00');
}

/** A Y-m-d date on issued paperwork, written in the style saved with that document. Older documents print as stored. */
function invoice_display_date(string $value, array $snapshot): string
{
    $style = (string)($snapshot['date_format'] ?? '');
    if ($style === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) return $value;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    return $date ? $date->format(studio_date_pattern('j M Y', $style)) : $value;
}

function invoice_format_rate(int $millionths,string $numberFormat): string
{
    $rate=rtrim(rtrim(number_format($millionths/1000000,6,'.',''),'0'),'.');
    return in_array($numberFormat,['4.500,00','4 500,00'],true) ? str_replace('.',',',$rate).'%' : $rate.'%';
}

/**
 * A sale paid at checkout by a studio abroad whose price includes its tax (owner
 * decision, 16 October 2026, issue #676). Null for every other sale, which keeps
 * the tax added after the subtotal.
 *
 * @return array{country:string,area:string,artwork_tax_minor:int,shipping_tax_minor:int,tax_minor:int,removed:bool,registered:bool}|null
 */
function invoice_vat_included_terms(PDO $pdo, int $studioId, int $saleId): ?array
{
    if ($saleId < 1) return null;
    $query = $pdo->prepare("SELECT artwork_tax_minor,shipping_tax_minor,tax_minor,tax_rule_version,tax_snapshot_json FROM payment_checkouts WHERE studio_id=? AND sale_id=? AND payment_state='confirmed' ORDER BY updated_at DESC LIMIT 1");
    $query->execute([$studioId, $saleId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !studio_vat_rule_is_included((string) $row['tax_rule_version'])) return null;
    $snapshot = json_decode((string) $row['tax_snapshot_json'], true);
    $country = strtoupper((string) ($snapshot['seller_country_code'] ?? ''));
    if (!is_array($snapshot) || preg_match('/^[A-Z]{2}$/', $country) !== 1) return null;
    // Rate 0 (not registered): no tax line and no tax on the invoice.
    return ['country' => $country, 'area' => studio_vat_home_area_name($country), 'artwork_tax_minor' => (int) $row['artwork_tax_minor'], 'shipping_tax_minor' => (int) $row['shipping_tax_minor'], 'tax_minor' => (int) $row['tax_minor'], 'removed' => (int) ($snapshot['tax_removed_minor'] ?? 0) > 0, 'registered' => (int) ($snapshot['declared_rate_millionths'] ?? 0) > 0];
}

function invoice_document_snapshot(array $base, array $art, array $sale, array $settings): array
{
    $numberFormat = (string)($settings['number_format'] ?? '4,500.00');
    $money = static fn(int $amount): string => invoice_format_money($amount, (string)$sale['currency_code'], $numberFormat);
    $subtotal = (int)$sale['artwork_minor'] + (int)$sale['shipping_minor'];
    return $base + [
        'invoice_details_version'=>2,
        'payment_terms'=>(string)($settings['invoice_payment_terms'] ?? ''),
        'tax_details'=>array_intersect_key($settings, array_flip(['tax_label','tax_number','tax_jurisdiction'])),
        'number_format'=>$numberFormat,
        'artwork_details'=>array_intersect_key($art, array_flip(['year_created','medium_materials','height','width','depth','dimension_unit'])),
        'sale_details'=>array_intersect_key($sale, array_flip(['artwork_minor','shipping_minor','tax_minor','currency_code','shipping_price_mode','shipping_terms_note','paid_at','contact_email','contact_phone'])),
        'amounts'=>[
            'artwork'=>$money((int)$sale['artwork_minor']),
            'shipping'=>$money((int)$sale['shipping_minor']),
            'subtotal'=>$money($subtotal),
            'tax'=>$money((int)$sale['tax_minor']),
            'total'=>$money($subtotal + (int)$sale['tax_minor']),
        ],
    ] + (is_array($sale['vat_included'] ?? null) ? ['vat_included' => invoice_vat_included_lines($sale['vat_included'], $sale, $money)] : []);
}

/** The price lines of an invoice whose price includes the tax: "Includes moms 2,000.00" or "No moms, delivered outside the EU". */
function invoice_vat_included_lines(array $terms, array $sale, callable $money): array
{
    $values = ['tax' => studio_price_tax_word_in_sentence((string) $terms['country']), 'Tax' => studio_price_tax_word((string) $terms['country']), 'area' => (string) $terms['area'], 'amount' => $money((int) $terms['tax_minor'])];
    return [
        'artwork' => $money((int) $sale['artwork_minor'] + (int) $terms['artwork_tax_minor']),
        'shipping' => $money((int) $sale['shipping_minor'] + (int) $terms['shipping_tax_minor']),
        'tax_line' => empty($terms['registered']) ? '' : (!empty($terms['removed']) || (int) $terms['tax_minor'] === 0
            ? t('invoice.tax.removed', 'No {tax}, delivered outside {area}', $values)
            : t('invoice.tax.included', 'Includes {tax} {amount}', $values)),
    ];
}

/** Issuance is called inside the preparation transaction, with the sale locked. */
function invoice_issue_document(PDO $pdo, int $studioId, int $artworkId, array $sale, string $type, string $number, array $snapshot): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Issuance requires a transaction.');
    $existing=invoice_read_document($pdo,$studioId,(int)$sale['id'],$type);
    if($existing!==null)return $existing;
    // Allocate under one row lock, avoiding a no-op upsert followed by a read.
    $pdo->prepare('INSERT INTO invoice_number_sequences(studio_id,document_type,`last_value`) VALUES(?,?,LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE `last_value`=LAST_INSERT_ID(`last_value`+1)')->execute([$studioId,$type]);
    $sequence=(int)$pdo->lastInsertId();
    $number=($type==='invoice'?'INV':'REC').'-'.str_pad((string)$sequence,8,'0',STR_PAD_LEFT);
    $now=gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO sale_documents(studio_id,artwork_id,sale_id,contact_id,document_type,document_number,snapshot_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([
        $studioId,$artworkId,$sale['id'],$sale['contact_id']??null,$type,$number,
        json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$now,$now,
    ]);
    return invoice_read_document($pdo,$studioId,(int)$sale['id'],$type) ?? throw new RuntimeException('The issued document could not be read.');
}

function invoice_read_document(PDO $pdo,int $studioId,int $saleId,string $type): ?array
{
    $query=$pdo->prepare('SELECT document_number,snapshot_json FROM sale_documents WHERE studio_id=? AND sale_id=? AND document_type=?');$query->execute([$studioId,$saleId,$type]);$row=$query->fetch();
    if(!$row)return null;
    $saved=json_decode((string)$row['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
    if(!is_array($saved))throw new RuntimeException('The issued document is not readable.');
    return ['number'=>(string)$row['document_number'],'snapshot'=>$saved];
}

function render_invoice_document(array $user, array $art, array $sale, array $issued): void
{
    $snapshot = $issued['snapshot'];
    $legacy = !isset($snapshot['invoice_details_version']);
    if ($legacy) {
        render_invoice_historical_record($art, $issued);
        return;
    }
    $type = (string)$snapshot['document_type'];
    $label = $type === 'receipt' ? 'Receipt' : 'Invoice';
    $details = $snapshot['tax_details'];
    $taxLabel = trim((string)($details['tax_label'] ?? '')) ?: 'Sales tax';
    $taxNumber = trim((string)($details['tax_number'] ?? ''));
    $taxJurisdiction = trim((string)($details['tax_jurisdiction'] ?? ''));
    $artDetails = $snapshot['artwork_details'];
    $saleDetails = $snapshot['sale_details'];
    $amounts = $snapshot['amounts'];
    $shippingMode = (string)($saleDetails['shipping_price_mode'] ?? '');
    render_head($label, 'document-page');
    ?>
    <main class="document-sheet invoice-document">
      <div class="document-tools"><button type="button" data-print>Print or save as PDF</button><a href="<?=h(url('artwork', ['id'=>(int)$art['id'], 'tab'=>'paperwork']))?>">Back to artwork</a></div>
      <header><p class="eyebrow"><?=h($snapshot['sender_name'])?></p><h1><?=h($label)?></h1><strong><?=h($issued['number'])?></strong>
        <?php if (!empty($snapshot['issue_date'])): ?><p>Issue date: <?=h(invoice_display_date((string)$snapshot['issue_date'], $snapshot))?><?php if (!empty($snapshot['sale_date'])): ?><br>Sale date: <?=h(invoice_display_date((string)$snapshot['sale_date'], $snapshot))?><?php endif ?><br>Currency: <?=h($saleDetails['currency_code'])?></p><?php endif ?>
      </header>
      <?php if (!empty($snapshot['supply_date'])): ?><p>Supply date: <?=h(invoice_display_date((string)$snapshot['supply_date'], $snapshot))?></p><?php endif ?>
      <section class="document-grid document-parties">
        <div><span>From</span><strong><?=h($snapshot['sender_name'])?></strong><p><?=($snapshot['sender_address'] ?? '') !== '' ? nl2br(h($snapshot['sender_address'])) : 'Studio address not recorded'?></p>
          <?php if (!empty($snapshot['sender_country'])): ?><p>Country: <?=h($snapshot['sender_country'])?></p><?php endif ?>
          <?php if ($taxNumber !== ''): ?><p><?=h($taxLabel)?> registration number: <?=h($taxNumber)?><?php if ($taxJurisdiction !== ''): ?><br>Registered in <?=h($taxJurisdiction)?><?php endif ?></p><?php endif ?>
        </div>
        <div><span><?=$type === 'invoice' ? 'Bill to' : 'Receipt for'?></span><strong><?=h($snapshot['recipient_name'] ?? 'Not recorded')?></strong><p><?=($snapshot['recipient_address'] ?? '') !== '' ? nl2br(h($snapshot['recipient_address'])) : 'Recipient address not recorded'?></p><?php foreach (['contact_email','contact_phone'] as $key): if (!empty($saleDetails[$key])): ?><p><?=h($saleDetails[$key])?></p><?php endif; endforeach ?></div>
      </section>
      <?php if (!empty($snapshot['buyer_tax_id'])): ?><p>Buyer tax registration number: <?=h($snapshot['buyer_tax_id'])?></p><?php endif ?>
      <section class="document-grid"><div><span>Artwork</span><strong><?=h($snapshot['title'])?></strong><p><?=h($snapshot['artwork'])?><br><?=h($artDetails['year_created'] ?? '')?>, <?=h($artDetails['medium_materials'] ?? '')?><br><?=h(decimal_display($artDetails['height'] ?? null).' × '.decimal_display($artDetails['width'] ?? null).(!empty($artDetails['depth']) ? ' × '.decimal_display($artDetails['depth']) : '').' '.($artDetails['dimension_unit'] ?? ''))?></p></div></section>
      <?php if ((int)($snapshot['invoice_details_version'] ?? 0) >= 2 && !$legacy): ?><p>Quantity: 1</p><?php endif ?>
      <?php if ($type === 'receipt'): ?><p><strong>Payment received<?=!empty($snapshot['paid_date_display']) ? ' '.h($snapshot['paid_date_display']) : ''?>.</strong></p><?php endif ?>
      <?php if (is_array($snapshot['vat_included'] ?? null)): $vat = $snapshot['vat_included']; ?>
      <table>
        <tr><th><?=h(t('invoice.artwork','Artwork'))?></th><td><?=h($vat['artwork'])?></td></tr>
        <tr><th><?=h(t('invoice.shipping','Shipping'))?></th><td><?=$shippingMode === 'included' ? h(t('invoice.shipping_included','Included')) : h($vat['shipping'])?></td></tr>
        <tr><th><?=h(t('invoice.total','Total'))?></th><td><strong><?=h($amounts['total'])?></strong></td></tr>
        <?php if ((string) $vat['tax_line'] !== ''): ?><tr class="invoice-tax-included"><th colspan="2"><?=h($vat['tax_line'])?></th></tr><?php endif ?>
      </table>
      <?php else: ?>
      <table>
        <tr><th>Artwork</th><td><?=h($amounts['artwork'])?></td></tr>
        <tr><th>Shipping</th><td><?=$shippingMode === 'included' ? 'Included' : ($shippingMode === 'not_set' ? 'Quoted separately' : h($amounts['shipping']))?></td></tr>
        <tr><th>Subtotal before tax</th><td><?=h($amounts['subtotal'])?></td></tr>
        <tr><th><?=h($taxLabel)?></th><td><?=h($amounts['tax'])?></td></tr>
        <tr><th><?=$shippingMode === 'not_set' ? 'Recorded subtotal' : 'Total'?></th><td><strong><?=h($amounts['total'])?></strong></td></tr>
      </table>
      <?php endif ?>
      <?php if (!empty($snapshot['tax_rows'])): $money=static fn(int $amount):string=>invoice_format_money($amount,(string)$saleDetails['currency_code'],(string)$snapshot['number_format']); ?>
      <table class="invoice-tax-breakdown"><caption>Tax breakdown (<?=h($saleDetails['currency_code'])?>)</caption><thead><tr><th>Tax / treatment</th><th>Base</th><th>Rate</th><th>Tax amount</th></tr></thead><tbody>
        <?php foreach($snapshot['tax_rows'] as $row): ?><tr><th><?=h($row['label'])?><?php if($row['treatment']!=='taxable'): ?><br><?=h(ucfirst(str_replace('-',' ',$row['treatment'])))?><?php endif ?></th><td><?=h($money((int)$row['base_minor']))?></td><td><?=isset($row['rate_millionths'])?h(invoice_format_rate((int)$row['rate_millionths'],(string)$snapshot['number_format'])):'—'?></td><td><?=h($money((int)$row['tax_minor']))?></td></tr><?php endforeach ?>
      </tbody></table><?php endif ?>
      <?php if (!empty($snapshot['invoice_note'])): ?><p><?=nl2br(h($snapshot['invoice_note']))?></p><?php endif ?>
      <?php if (trim((string)($snapshot['payment_terms'] ?? '')) !== ''): ?><p><strong>Payment terms:</strong> <?=h($snapshot['payment_terms'])?></p><?php endif ?>
      <?php if (trim((string)($saleDetails['shipping_terms_note'] ?? '')) !== ''): ?><p><?=nl2br(h($saleDetails['shipping_terms_note']))?></p><?php endif ?>
      <footer><?=h($snapshot['sender_name'])?></footer>
    </main>
    </body></html><?php
}

/** An incomplete historical record must never borrow present-day sale facts. */
function render_invoice_historical_record(array $art,array $issued): void
{
    $saved=$issued['snapshot'];
    $label=($saved['document_type']??'invoice')==='receipt'?'Receipt':'Invoice';
    render_head($label.' historical record','document-page');
    ?><main class="document-sheet invoice-document">
      <div class="document-tools"><button type="button" data-print>Print or save as PDF</button><a href="<?=h(url('artwork',['id'=>(int)$art['id'],'tab'=>'paperwork']))?>">Back to artwork</a></div>
      <header><p class="eyebrow">Historical document record</p><h1><?=h($label)?> record</h1><strong><?=h($issued['number'])?></strong></header>
      <p><strong>This historical record is incomplete.</strong> Original amounts, currency, tax details and payment date were not retained in this older record. Use your original saved invoice or receipt for those facts. Current sale details are not substituted here.</p>
      <section class="document-grid document-parties">
        <div><span>Recorded sender</span><strong><?=h($saved['sender_name']??'Not retained')?></strong><p><?=nl2br(h($saved['sender_address']??'Not retained'))?></p></div>
        <div><span>Recorded recipient</span><strong><?=h($saved['recipient_name']??'Not retained')?></strong><p><?=nl2br(h($saved['recipient_address']??'Not retained'))?></p></div>
      </section>
      <section><h2>Recorded artwork</h2><p><?=h($saved['title']??'Not retained')?><br><?=h($saved['artwork']??'Not retained')?></p></section>
      <footer>Historical record only. The original complete document cannot be reconstructed from this record.</footer>
    </main></body></html><?php
}
