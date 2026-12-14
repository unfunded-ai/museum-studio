<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

class InvoicePreparationConflict extends InvalidArgumentException {}

function invoice_preparation_schema(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS invoice_preparations (
            studio_id BIGINT UNSIGNED NOT NULL, sale_id BIGINT UNSIGNED NOT NULL,
            document_type VARCHAR(40) NOT NULL, revision INT UNSIGNED NOT NULL DEFAULT 1,
            details_json LONGTEXT NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(studio_id,sale_id,document_type),
            CONSTRAINT fk_invoice_prep_sale FOREIGN KEY(studio_id,sale_id) REFERENCES sales(studio_id,id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS invoice_number_sequences (
            studio_id BIGINT UNSIGNED NOT NULL, document_type VARCHAR(40) NOT NULL,
            `last_value` BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY(studio_id,document_type),
            CONSTRAINT fk_invoice_sequence_studio FOREIGN KEY(studio_id) REFERENCES studios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

function invoice_text(mixed $raw, int $limit, bool $multiline=false): string
{
    if (!is_string($raw) || preg_match($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', $raw) !== 0 || preg_match_all('/./us', $raw) > $limit) {
        throw new InvalidArgumentException('Check the invoice text: use plain text within the field length.');
    }
    return trim($raw);
}

function invoice_decimal_units(mixed $raw, int $places, string $label): int
{
    if (!is_string($raw) || !preg_match('/^\d{1,8}(?:[.,]\d{1,'.$places.'})?$/D', trim($raw))) {
        throw new InvalidArgumentException($label.': use a non-negative number without thousands separators.');
    }
    $parts=explode('.',str_replace(',','.',trim($raw)));
    return (int)$parts[0]*(10**$places)+(int)str_pad($parts[1]??'',$places,'0');
}

function invoice_preparation_details(array $input, array $sale): array
{
    $details=[];
    foreach (['sender_name'=>120,'sender_address'=>1000,'sender_country'=>2,'recipient_name'=>255,'recipient_address'=>1000,'buyer_tax_id'=>120,'payment_terms'=>240,'invoice_note'=>2000] as $key=>$limit) {
        $details[$key]=invoice_text($input[$key]??'', $limit, in_array($key,['sender_address','recipient_address','invoice_note'],true));
    }
    if ($details['sender_country']!=='' && !preg_match('/^[A-Z]{2}$/D',$details['sender_country'])) throw new InvalidArgumentException('Use the two-letter country code for the seller.');
    $details['tax_details']=invoice_tax_details($input);
    $date=invoice_text($input['supply_date']??'',10);
    if ($date!=='' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1]))) throw new InvalidArgumentException('Enter a real supply date.');
    $details['supply_date']=$date;
    $rows=$input['tax_rows']??[];
    if (!is_array($rows) || count($rows)>8) throw new InvalidArgumentException('Use no more than eight tax rows.');
    $details['tax_rows']=[];$taxTotal=0;$subtotal=(int)$sale['artwork_minor']+(int)$sale['shipping_minor'];
    foreach($rows as $row) {
        if(!is_array($row))throw new InvalidArgumentException('Check the tax rows.');
        $label=invoice_text($row['label']??'',80);
        if($label==='' && ($row['base']??'')==='' && ($row['rate']??'')==='' && ($row['amount']??'')==='') continue;
        $kind=invoice_text($row['treatment']??'taxable',20);
        if($label===''||!in_array($kind,['taxable','zero-rated','exempt','reverse-charge'],true))throw new InvalidArgumentException('Give each tax row a label and tax treatment.');
        $base=invoice_decimal_units($row['base']??'',2,'Taxable base');
        $amount=invoice_decimal_units($row['amount']??'',2,'Tax amount');
        if($base>$subtotal)throw new InvalidArgumentException('A tax row base cannot exceed the recorded subtotal.');
        $rate=null;
        if(in_array($kind,['taxable','zero-rated'],true)) {
            $rate=invoice_decimal_units($row['rate']??'',6,'Tax rate');
            if($rate>100000000 || ($kind==='zero-rated' && $rate!==0))throw new InvalidArgumentException('Check the recorded tax rate.');
            // Integer arithmetic verifies the supplied amount; it never changes it.
            $expected=intdiv($base*$rate+50000000,100000000);
            if($amount!==$expected)throw new InvalidArgumentException('The tax row amount must match its base and rate, rounded to the nearest cent. Split differently rated amounts into separate rows.');
        } elseif ($amount!==0 || invoice_text($row['rate']??'',20)!=='' || $details['invoice_note']==='') {
            throw new InvalidArgumentException('Exempt or reverse-charge rows need zero tax, no rate, and the applicable wording in Invoice note.');
        }
        $taxTotal+=$amount;
        $details['tax_rows'][]=['label'=>$label,'treatment'=>$kind,'base_minor'=>$base,'rate_millionths'=>$rate,'tax_minor'=>$amount];
    }
    if($details['tax_rows']!==[] && $taxTotal!==(int)$sale['tax_minor'])throw new InvalidArgumentException('The tax rows must add up exactly to the sale’s recorded tax amount. This form cannot change the sale total.');
    return $details;
}

function invoice_preparation_load(PDO $pdo,int $studioId,int $saleId,string $type): array
{
    $q=$pdo->prepare('SELECT revision,details_json FROM invoice_preparations WHERE studio_id=? AND sale_id=? AND document_type=?');$q->execute([$studioId,$saleId,$type]);$row=$q->fetch();
    return $row ? ['revision'=>(int)$row['revision'],'details'=>json_decode($row['details_json'],true,512,JSON_THROW_ON_ERROR)] : ['revision'=>0,'details'=>[]];
}

/**
 * The tax rate saved under Settings, Selling as the first tax row, for the artist
 * to review before issuing (issue #796). Only on a plan with Tax on invoices, only
 * when the sale's recorded tax is exactly that rate, and never for a price that
 * already includes the tax.
 */
function invoice_saved_rate_rows(PDO $pdo,int $studioId,array $sale,array $details): array
{
    if(isset($details['vat_included'])||!function_exists('studio_tax_international_rate'))return [];
    $rate=studio_tax_international_rate($pdo,$studioId)['rate'];$tax=(int)$sale['tax_minor'];
    if($rate===null||$rate<1||$tax<1)return [];
    // The rate on artwork and shipping, or (US sales tax) on the artwork alone.
    foreach([(int)$sale['artwork_minor']+(int)$sale['shipping_minor'],(int)$sale['artwork_minor']] as $base) {
        if(intdiv($base*$rate+500000,1000000)!==$tax)continue;
        $label=trim((string)($details['tax_details']['tax_label']??''))?:'Sales tax';
        return [['label'=>$label,'treatment'=>'taxable','base'=>number_format($base/100,2,'.',''),'rate'=>rtrim(rtrim(number_format($rate/10000,4,'.',''),'0'),'.'),'amount'=>number_format($tax/100,2,'.','')]];
    }
    return [];
}

function invoice_preparation_form(array $user,array $art,array $sale,array $snapshot,array $draft,string $type,string $error=''): void
{
    $details=$draft['details']+$snapshot;
    $details['tax_details']=$draft['details']['tax_details']??$snapshot['tax_details'];
    if(!array_key_exists('tax_rows',$draft['details']))$details['tax_rows']=invoice_saved_rate_rows(db(),(int)$user['studio_id'],$sale,$details);
    $value=static fn(string $key):string=>(string)($details[$key]??'');
    // The gray "?" beside the boxes people most often ask about. Each line says what the app does with the value today.
    $help=[
        'payment_terms'=>field_help(t('invoice.prepare.help.payment_terms','Printed near the bottom of this document, in your words. It starts as the Payment terms saved in Settings, Selling, and changing it here changes only this document. It does not schedule or collect a payment.'),t('invoice.prepare.help.payment_terms_label','Do these terms charge the buyer?')),
        'tax_number'=>field_help(t('invoice.prepare.help.tax_number','Your official sales tax, VAT or GST registration number, only if a tax office gave you one. It is printed under your address and does not change the tax or the total. Never a Social Security number.'),t('invoice.prepare.help.tax_number_label','What number belongs here?')),
        'tax_jurisdiction'=>field_help(t('invoice.prepare.help.tax_jurisdiction','The state or country that gave you the tax number. It is printed as "Registered in" under the number, and only when a tax number is entered.'),t('invoice.prepare.help.tax_jurisdiction_label','What belongs here?')),
        'buyer_tax_id'=>field_help(t('invoice.prepare.help.buyer_tax_id','Only if the buyer is a business and gave you its tax or VAT number. It is printed below the seller and buyer details and does not change the tax or the total.'),t('invoice.prepare.help.buyer_tax_id_label','When do I fill this in?')),
    ];
    render_head('Prepare '.ucfirst($type),'document-page');
    ?><main class="document-sheet invoice-preparation"><div class="document-tools"><a href="<?=h(url('artwork',['id'=>(int)$art['id'],'tab'=>'paperwork']))?>">Back to artwork</a></div>
    <h1>Prepare <?=h($type)?></h1><p>Review the details before issuing. Issued documents keep their original contents.</p>
    <p><strong><?=h($snapshot['title'])?></strong><br>Currency: <?=h($sale['currency_code'])?> · Recorded tax: <?=h($snapshot['amounts']['tax'])?> · Total: <?=h($snapshot['amounts']['total'])?></p>
    <?php if($error!==''):?><p role="alert"><?=h($error)?></p><?php endif?>
    <form method="post" action="<?=h(url('document',['type'=>$type,'sale_id'=>(int)$sale['id']]))?>"><?=csrf_field()?>
      <input type="hidden" name="invoice_sale_version" value="<?=h(invoice_sale_fingerprint($sale))?>"><input type="hidden" name="invoice_revision" value="<?=(int)$draft['revision']?>">
      <div class="form-grid"><label>Business name on invoice<input name="sender_name" maxlength="120" value="<?=h($value('sender_name'))?>" required></label><label>Seller country code<input name="sender_country" maxlength="2" value="<?=h($value('sender_country'))?>" placeholder="US, CA, DE, FR"></label></div>
      <label>Seller address<textarea name="sender_address" maxlength="1000" rows="3"><?=h($value('sender_address'))?></textarea></label>
      <div class="form-grid"><label>Buyer name<input name="recipient_name" maxlength="255" value="<?=h($value('recipient_name'))?>"></label><label>Buyer address<textarea name="recipient_address" maxlength="1000" rows="3"><?=h($value('recipient_address'))?></textarea></label></div>
      <label>Payment terms <?=$help['payment_terms']?><input name="payment_terms" maxlength="240" value="<?=h($value('payment_terms'))?>"></label>
      <details<?=!empty($details['tax_rows'])||$value('buyer_tax_id')!==''||$value('invoice_note')!==''?' open':''?>><summary>Tax details and additional invoice information</summary>
        <p>Use your recorded tax details. Adding rows does not calculate checkout tax or change the amount owed. Enter numbers without thousands separators; a period or comma can separate decimals.</p>
        <div class="form-grid"><?php foreach(['tax_label'=>'Tax label','tax_number'=>'Seller tax registration number','tax_jurisdiction'=>'Where you are registered'] as $key=>$label):?><label><?=h($label)?><?=isset($help[$key])?' '.$help[$key]:''?><input name="<?=h($key)?>" maxlength="<?=$key==='tax_label'?40:120?>" value="<?=h($details['tax_details'][$key]??'')?>"></label><?php endforeach?>
        <label>Buyer tax registration number <?=$help['buyer_tax_id']?><input name="buyer_tax_id" maxlength="120" value="<?=h($value('buyer_tax_id'))?>"></label><label>Supply date, if different<input type="date" name="supply_date" value="<?=h($value('supply_date'))?>"></label></div>
        <p>Optional breakdown: leave all rows empty to show the recorded total tax only. Use one row per tax or treatment. Base is the amount that tax applies to. Exempt and reverse-charge rows need the applicable wording below.</p>
        <?php for($i=0;$i<max(4,count($details['tax_rows']??[]));$i++):$row=$details['tax_rows'][$i]??[];?><details class="invoice-tax-row"<?=$i===0||$row!==[]?' open':''?>><summary>Tax row <?=$i+1?></summary><div class="form-grid">
          <label>Tax label<input name="tax_rows[<?=$i?>][label]" maxlength="80" value="<?=h($row['label']??'')?>" placeholder="GST, HST, VAT"></label>
          <label>Treatment<select name="tax_rows[<?=$i?>][treatment]"><?php foreach(['taxable'=>'Taxable','zero-rated'=>'Zero-rated','exempt'=>'Exempt','reverse-charge'=>'Reverse charge'] as $key=>$label):?><option value="<?=$key?>"<?=($row['treatment']??'taxable')===$key?' selected':''?>><?=$label?></option><?php endforeach?></select></label>
          <label>Base (<?=h($sale['currency_code'])?>)<input inputmode="decimal" name="tax_rows[<?=$i?>][base]" value="<?=h($row['base']??(isset($row['base_minor'])?number_format($row['base_minor']/100,2,'.',''):''))?>"></label>
          <label>Rate (%)<input inputmode="decimal" name="tax_rows[<?=$i?>][rate]" value="<?=h($row['rate']??(isset($row['rate_millionths'])?rtrim(rtrim(number_format($row['rate_millionths']/1000000,6,'.',''),'0'),'.'):''))?>"></label>
          <label>Tax amount (<?=h($sale['currency_code'])?>)<input inputmode="decimal" name="tax_rows[<?=$i?>][amount]" value="<?=h($row['amount']??(isset($row['tax_minor'])?number_format($row['tax_minor']/100,2,'.',''):''))?>"></label>
        </div></details><?php endfor?>
        <label>Invoice note<textarea name="invoice_note" maxlength="2000" rows="3" placeholder="Applicable exemption, reverse-charge wording or other agreed invoice details"><?=h($value('invoice_note'))?></textarea></label>
      </details>
      <p>This creates a printable document. It does not submit an electronic invoice to a tax authority or approved platform.</p>
      <div class="document-tools"><button name="invoice_action" value="save">Save draft</button><button name="invoice_action" value="issue">Issue <?=h($type)?></button></div>
    </form></main><script src="<?=h(function_exists('asset_url')?asset_url('assets/app-core.js'):'assets/app-core.js')?>" defer></script></body></html><?php
}

function invoice_sale_fingerprint(array $sale): string
{
    return hash('sha256',json_encode(array_map(static fn($key)=>(string)($sale[$key]??''),['id','status','artwork_minor','shipping_minor','tax_minor','currency_code','shipping_price_mode']),JSON_THROW_ON_ERROR));
}

function invoice_prepared_document(PDO $pdo,array $user,array $art,array $sale,array $snapshot,string $type,string $number): ?array
{
    $studioId=(int)$user['studio_id'];$saleId=(int)$sale['id'];
    $existing=invoice_read_document($pdo,$studioId,$saleId,$type);
    if($existing!==null)return $existing;
    $draft=invoice_preparation_load($pdo,$studioId,$saleId,$type);
    $error='';
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        verify_csrf();require_capability($user,'sales.manage');
        for($attempt=0;$attempt<3;$attempt++) {
        try {
            $pdo->beginTransaction();
            $lock=$pdo->prepare('SELECT * FROM sales WHERE studio_id=? AND id=? FOR UPDATE');$lock->execute([$studioId,$saleId]);$current=$lock->fetch();
            if(!$current || !hash_equals(invoice_sale_fingerprint($current),(string)($_POST['invoice_sale_version']??'')))throw new InvalidArgumentException('The sale changed while this form was open. Review its current amounts before issuing.');
            $existing=invoice_read_document($pdo,$studioId,$saleId,$type);
            if($existing!==null){$pdo->commit();return $existing;}
            $draft=invoice_preparation_load($pdo,$studioId,$saleId,$type);
            if((string)$draft['revision']!==(string)($_POST['invoice_revision']??''))throw new InvoicePreparationConflict('This draft changed in another window. The latest saved draft is shown below. Review it before saving or issuing.');
            $details=invoice_preparation_details($_POST,$current);
            $action=(string)($_POST['invoice_action']??'');
            if(!in_array($action,['save','issue'],true))throw new InvalidArgumentException('Choose Save draft or Issue.');
            if($action==='issue' && ($details['sender_name']===''||$details['sender_address']===''||$details['sender_country']===''))throw new InvalidArgumentException('Add the seller’s business name, address and country before issuing.');
            $json=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $pdo->prepare('INSERT INTO invoice_preparations(studio_id,sale_id,document_type,revision,details_json,updated_at) VALUES(?,?,?,1,?,?) ON DUPLICATE KEY UPDATE revision=revision+1,details_json=VALUES(details_json),updated_at=VALUES(updated_at)')->execute([$studioId,$saleId,$type,$json,gmdate('Y-m-d H:i:s')]);
            if($action==='issue') {
                $snapshot=array_replace($snapshot,$details);
                $issued=invoice_issue_document($pdo,$studioId,(int)$art['id'],$current,$type,$number,$snapshot);
                $pdo->commit();return $issued;
            }
            $pdo->commit();$draft=invoice_preparation_load($pdo,$studioId,$saleId,$type);$error='Draft saved. It has not been issued.';
        }catch(InvoicePreparationConflict $e) {
            if($pdo->inTransaction())$pdo->rollBack();
            $draft=invoice_preparation_load($pdo,$studioId,$saleId,$type);
            $error=$e->getMessage();
        }catch(InvalidArgumentException $e) {
            if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();
            // Retain entered text for correction; malformed non-text values never render.
            $posted=array_filter($_POST,'is_string');
            $posted['tax_details']=array_intersect_key($posted,array_flip(['tax_label','tax_number','tax_jurisdiction']));
            $posted['tax_rows']=array_slice(array_map(static fn($row)=>is_array($row)?array_filter($row,'is_string'):[],is_array($_POST['tax_rows']??null)?$_POST['tax_rows']:[]),0,8);
            $draft['details']=$posted;
        }catch(PDOException $e) {
            if($pdo->inTransaction())$pdo->rollBack();
            // Retry the whole locked transaction, never only the failed write.
            $retryable=$e->getCode()==='40001'||in_array((int)($e->errorInfo[1]??0),[1020,1213],true);
            if($retryable&&$attempt<2){usleep(random_int(1000,10000));continue;}
            throw $e;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        break;
        }
    }
    invoice_preparation_form($user,$art,$sale,$snapshot,$draft,$type,$error);
    return null;
}
