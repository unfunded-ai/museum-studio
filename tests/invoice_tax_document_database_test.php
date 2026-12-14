<?php
declare(strict_types=1);
ob_start();
define('STUDIO_OPS', true);
const APP_VERSION = 'invoice-tax-test';
const COMMISSION_DOCUMENT_TYPES = [];
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/settings.php';
require dirname(__DIR__).'/public/app/settings_approved.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/studio_time.php';
require dirname(__DIR__).'/public/app/documents.php';
function db(): PDO { return $GLOBALS['invoice_pdo']; }
function config(string $key, mixed $default=null): mixed { return $default; }
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function decimal_display(mixed $value): string { return $value === null || $value === '' ? '' : rtrim(rtrim(number_format((float)$value,2,'.',''), '0'), '.'); }
function render_head(string $title, string $class): void { echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).'</title><link rel="stylesheet" href="/public/assets/app.css"></head><body class="'.h($class).'">'; }
function url(string $route, array $params=[]): string { return '/?'.http_build_query(['page'=>$route]+$params); }
function render_not_found(array $user): void { echo 'Not found'; }
function verify_csrf(): void { if (($_POST['_csrf']??'') !== 'fixture') throw new RuntimeException('CSRF'); }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="fixture">'; }
// The gray "?" helper, as bootstrap.php defines it (Prepare invoice shows one beside four boxes).
function field_help(string $text, string $label = 'What this means'): string { return '<span class="help-dot" title="' . h($text) . '" data-help-label="' . h($label) . '">?</span>'; }
function require_capability(array $user,string $capability): void { if(($user['deny_manage']??false))throw new RuntimeException('Forbidden'); }
function flash(string $kind, string $message): void { $GLOBALS['invoice_flashes'][] = [$kind,$message]; }
class InvoiceTestRedirect extends RuntimeException {}
function redirect(string $url): never { throw new InvoiceTestRedirect($url); }
function audit_event(mixed ...$args): void {}
function check_invoice(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$dbUser=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_invoice_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$dbUser,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function() use ($server,$database): void { $server->exec("DROP DATABASE `$database`"); });
$GLOBALS['invoice_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$dbUser,$password,$options);
$pdo=db(); migrate($pdo);
create_initial_account($pdo,['email'=>'invoice@example.test','password'=>'Fixture-only-2026!','display_name'=>'Invoice Artist','studio_name'=>'Invoice Studio']);
$studio=$pdo->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$owner=['id'=>(int)$studio['owner_user_id'],'studio_id'=>(int)$studio['id'],'studio_name'=>'Invoice Studio','email'=>'invoice@example.test','country_code'=>'US'];
$sid=$owner['studio_id'];
save_studio_setting($pdo,$sid,'studio_address','456 Example Studio Street');
$pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,created_at,updated_at) VALUES(?,?,'INV-TEST','An original painting','Painting',2026,'Oil',24,18,'in',999999,'EUR',NOW(),NOW())")->execute([$sid,$owner['id']]);
$artId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO contacts(studio_id,name,email,address_line1,created_at,updated_at) VALUES(?,'Original Collector','collector@example.test','123 Collector Street',NOW(),NOW())")->execute([$sid]);
$contactId=(int)$pdo->lastInsertId();
$newSale=static function(string $mode='separate', string $status='paid') use($pdo,$sid,$artId,$contactId): int {
    $pdo->prepare("INSERT INTO sales(studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,shipping_minor,tax_minor,currency_code,shipping_price_mode,shipping_terms_note,paid_at,created_at,updated_at) VALUES(?,?,?,?,?,123456,10000,24691,'EUR',?,'Agreed shipping', '2026-10-12 12:00:00',NOW(),NOW())")->execute([$sid,$artId,$contactId,bin2hex(random_bytes(16)),$status,$mode]);
    return (int)$pdo->lastInsertId();
};
$formPost=static function(string $html): array {
    $doc=new DOMDocument();@$doc->loadHTML($html);$xp=new DOMXPath($doc);$pairs=[];
    foreach($xp->query('//form//input[@name] | //form//textarea[@name] | //form//select[@name]') as $field) {
        $value=$field->tagName==='textarea'?$field->textContent:$field->getAttribute('value');
        if($field->tagName==='select'){$opts=$xp->query('.//option[@selected]',$field);$value=($opts->length?$opts->item(0):$xp->query('.//option',$field)->item(0))->getAttribute('value');}
        $pairs[]=urlencode($field->getAttribute('name')).'='.urlencode($value);
    }
    parse_str(implode('&',$pairs),$result);return $result;
};
$render=static function(int $id, string $type='invoice', ?array $viewer=null, array $extra=[]) use($owner,$formPost): string {
    $_SERVER['REQUEST_METHOD']='GET';$_GET=['type'=>$type,'sale_id'=>$id]; ob_start();
    try { render_document_page($viewer??$owner); } catch (InvoiceTestRedirect $expected) {}
    $html=(string)ob_get_clean();
    if(str_contains($html,'name="invoice_revision"')) {
        $_POST=array_replace($formPost($html),$extra)+['invoice_action'=>'issue'];$_SERVER['REQUEST_METHOD']='POST';ob_start();
        render_document_page($viewer??$owner);$html=(string)ob_get_clean();
    }
    return $html;
};
$row=static function(int $id, string $type='invoice') use($pdo): array {
    $q=$pdo->prepare('SELECT document_number,snapshot_json,updated_at FROM sale_documents WHERE sale_id=? AND document_type=?'); $q->execute([$id,$type]); return $q->fetch();
};
$save=static function(array $details) use($owner): void {
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=$details+['_csrf'=>'fixture','section'=>'regional','country_code'=>'DK','currency_code'=>'EUR','number_format'=>'4.500,00','measurement_unit'=>'cm','date_format'=>'12 Sep 2026','time_zone'=>'UTC'];
    try { handle_approved_settings($owner); } catch (InvoiceTestRedirect $expected) {}
};
$save(['tax_label'=>'VAT','tax_number'=>'DK 12345678','tax_jurisdiction'=>'Denmark']);
check_invoice(studio_setting($sid,'tax_number')==='DK 12345678' && studio_setting($sid,'tax_label')==='VAT', 'Real Regional handler saves separate label and registration');
$saleId=$newSale(); $html=$render($saleId); $saved=$row($saleId);
check_invoice(str_contains($html,'Issue date') && str_contains($html,invoice_display_date(studio_format_date('Y-m-d',gmdate('c'),$sid),['date_format'=>studio_date_style($sid)])) && str_contains($html,'Quantity: 1') && str_contains($html,'Currency: EUR'), 'Invoice identifies its actual issue date, quantity and currency');
check_invoice(str_contains($html,'VAT registration number: DK 12345678') && str_contains($html,'Registered in Denmark'), 'Actual invoice prints saved tax identity');
check_invoice(str_contains($html,'EUR 1.234,56') && str_contains($html,'EUR 1.334,56') && str_contains($html,'EUR 246,91') && str_contains($html,'EUR 1.581,47'), 'Invoice displays sale artwork, subtotal, tax and total with selected separators');
check_invoice(!str_contains($html,'9.999,99'), 'Invoice uses the agreed sale price, never the current public artwork price');
check_invoice(!str_contains($html,'%'), 'Registration and recorded tax amount never invent a tax rate');
$snapshot=json_decode($saved['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
check_invoice($snapshot['sale_details']['tax_minor']===24691 && $snapshot['sale_details']['currency_code']==='EUR', 'Snapshot retains exact recorded amount and currency');
$receipt=$render($saleId,'receipt'); $savedReceipt=$row($saleId,'receipt');
check_invoice(str_contains($receipt,'Payment received 12 Oct 2026.') && str_contains($receipt,'VAT registration number'), 'Receipt retains payment date and tax identity');

$save(['tax_label'=>'GST','tax_number'=>'NEW-123','tax_jurisdiction'=>'Elsewhere','number_format'=>'4,500.00','currency_code'=>'CAD']);
save_studio_setting($pdo,$sid,'studio_address','Changed sender address');
$pdo->prepare("UPDATE contacts SET name='Changed Collector',email='new@example.test',address_line1='Changed Address' WHERE id=?")->execute([$contactId]);
$pdo->prepare("UPDATE artworks SET title='Changed Painting',inventory_id='NEW-ID',price_minor=1 WHERE id=?")->execute([$artId]);
$pdo->prepare('UPDATE sales SET tax_minor=1,artwork_minor=1,currency_code=\'USD\' WHERE id=?')->execute([$saleId]);
$changedOwner=array_replace($owner,['studio_name'=>'Changed Studio']);
check_invoice($render($saleId,'invoice',$changedOwner)===$html && $row($saleId)===$saved, 'Settings, contact, artwork, sale and studio changes cannot rewrite issued invoice or number');
check_invoice($render($saleId,'receipt',$changedOwner)===$receipt && $row($saleId,'receipt')===$savedReceipt, 'Issued receipt also remains unchanged');
$next=$newSale(); $nextHtml=$render($next);
check_invoice(str_contains($nextHtml,'GST registration number: NEW-123') && str_contains($nextHtml,'EUR 1,234.56'), 'New documents use new defaults while retaining sale currency');
$save(['tax_label'=>'','tax_number'=>'','tax_jurisdiction'=>'']);
$blank=$render($newSale('not_set'));
check_invoice(!str_contains($blank,'registration number') && str_contains($blank,'<th>Sales tax</th>') && str_contains($blank,'Quoted separately') && str_contains($blank,'Recorded subtotal'), 'Blank identity stays optional and quoted shipping wording survives');
$included=$render($newSale('included'));
check_invoice(str_contains($included,'Included'), 'Included shipping wording survives');
$save(['tax_label'=>'VAT <script>','tax_number'=>'<b>123</b>','tax_jurisdiction'=>'A & B']);
$escaped=$render($newSale());
check_invoice(!str_contains($escaped,'<script>') && str_contains($escaped,'VAT &lt;script&gt;') && str_contains($escaped,'&lt;b&gt;123&lt;/b&gt;'), 'Artist tax text is escaped on the document');
$save(['tax_label'=>str_repeat('x',41),'tax_number'=>'invalid']);
check_invoice(studio_setting($sid,'tax_number')==='<b>123</b>' && !db()->inTransaction(), 'Invalid Settings save rolls back without changing defaults');

$legacySale=$newSale();
$legacy=['artwork'=>'OLD-REF','title'=>'Old painting','sale_id'=>$legacySale,'document_type'=>'invoice','payment_status'=>'paid','created_at'=>'2026-01-01T00:00:00+00:00','sender_name'=>'Historic Studio','sender_address'=>'Historic address','recipient_name'=>'Historic Collector','recipient_address'=>'Historic collector address'];
$legacyBytes=json_encode($legacy,JSON_PRETTY_PRINT);
$pdo->prepare("INSERT INTO sale_documents(studio_id,artwork_id,sale_id,contact_id,document_type,document_number,snapshot_json,created_at,updated_at) VALUES(?,?,?,?,'invoice','OLD-INV',?,'2026-01-01','2026-01-01')")->execute([$sid,$artId,$legacySale,$contactId,$legacyBytes]);
$old=$render($legacySale);
$legacyReceipt=$legacy;$legacyReceipt['document_type']='receipt';$legacyReceiptBytes=json_encode($legacyReceipt,JSON_PRETTY_PRINT);
$pdo->prepare("INSERT INTO sale_documents(studio_id,artwork_id,sale_id,contact_id,document_type,document_number,snapshot_json,created_at,updated_at) VALUES(?,?,?,?,'receipt','OLD-REC',?,'2026-01-01','2026-01-01')")->execute([$sid,$artId,$legacySale,$contactId,$legacyReceiptBytes]);
$oldReceipt=$render($legacySale,'receipt');
check_invoice(str_contains($old,'Historic Studio') && str_contains($old,'Historic Collector') && str_contains($old,'Old painting') && str_contains($old,'OLD-INV') && !str_contains($old,'registration number'), 'Legacy identity is preserved and current tax defaults are never backfilled');
check_invoice($row($legacySale)['snapshot_json']===$legacyBytes, 'Legacy snapshot bytes remain untouched');
$pdo->prepare("UPDATE sales SET artwork_minor=777777,tax_minor=0,currency_code='CAD',paid_at='2026-10-13 15:00:00' WHERE id=?")->execute([$legacySale]);
$pdo->prepare("UPDATE contacts SET email='later-contact@example.test',phone='555-LATER' WHERE id=?")->execute([$contactId]);
$pdo->prepare("UPDATE artworks SET medium_materials='Later medium',height=99 WHERE id=?")->execute([$artId]);
$legacyAfter=$render($legacySale);
check_invoice($legacyAfter===$old && $row($legacySale)['snapshot_json']===$legacyBytes && !str_contains($legacyAfter,'7,777.77') && !str_contains($legacyAfter,'later-contact@example.test') && !str_contains($legacyAfter,'Later medium'), 'Legacy rendered record stays unchanged when current money, contact and artwork facts change');
check_invoice(str_contains($old,'Historical document record') && str_contains($old,'not retained') && str_contains($old,'original saved invoice or receipt'), 'Legacy document visibly explains unavailable history without presenting current facts as original');
check_invoice($render($legacySale,'receipt')===$oldReceipt && $row($legacySale,'receipt')['snapshot_json']===$legacyReceiptBytes && !str_contains($oldReceipt,'Payment received'), 'Legacy receipt never borrows a present-day payment date or amount');
$other=array_replace($owner,['studio_id'=>$sid+999]);
$otherHtml=$render($saleId,'invoice',$other);
check_invoice($otherHtml==='Not found', 'Another studio cannot retrieve the invoice: '.$otherHtml);
$before=(int)$pdo->query('SELECT COUNT(*) FROM sale_documents')->fetchColumn();
$render($newSale('separate','unpaid'),'receipt');
check_invoice((int)$pdo->query('SELECT COUNT(*) FROM sale_documents')->fetchColumn()===$before, 'Unpaid sale cannot issue a receipt');
$pdo->prepare("UPDATE sales SET status='refunded' WHERE id=?")->execute([$saleId]);
$render($saleId,'receipt');
check_invoice($row($saleId,'receipt')===$savedReceipt && end($GLOBALS['invoice_flashes'])[0]==='error', 'Refund receipt guard and saved receipt survive');
$regionalFixtures = [
    'us-usd'=>['US','USD','Sales tax','US-FIXTURE','4,500.00',8250,'$1,082.50'],
    'canada-gst'=>['CA','CAD','GST','123456789RT0001','4,500.00',5000,'CAD 1,050.00'],
    'canada-hst'=>['CA','CAD','HST','123456789RT0001','4 500,00',13000,'CAD 1 130,00'],
    'germany-vat'=>['DE','EUR','VAT','DE123456789','4.500,00',19000,'EUR 1.190,00'],
    'france-vat'=>['FR','EUR','VAT','FR12345678901','4 500,00',20000,'EUR 1 200,00'],
];
foreach ($regionalFixtures as $fixture=>$values) {
    [$country,$currency,$label,$taxId,$numberStyle,$taxMinor,$totalDisplay]=$values;
    $pdo->prepare('UPDATE contacts SET name=?,address_line1=?,city=?,country_code=? WHERE id=?')->execute(['Fixture Collector '.$country,'123 Example Street','Example City',$country,$contactId]);
    save_studio_setting($pdo,$sid,'studio_address','456 Example Studio Street');
    $save(['country_code'=>$country,'currency_code'=>$currency,'number_format'=>$numberStyle,'tax_label'=>$label,'tax_number'=>$taxId,'tax_jurisdiction'=>$country,'invoice_seller_name'=>'Registered Artist '.$country,'invoice_payment_terms'=>'Due within 30 days']);
    $regionalSale=$newSale();
    $pdo->prepare('UPDATE sales SET artwork_minor=100000,shipping_minor=0,tax_minor=?,currency_code=?,sold_on=? WHERE id=?')->execute([$taxMinor,$currency,'2026-10-10',$regionalSale]);
    $regionalHtml=$render($regionalSale,'invoice',array_replace($owner,['country_code'=>$country]),['buyer_tax_id'=>'BUYER-'.$country,'supply_date'=>'2026-10-11','tax_rows'=>[['label'=>$label,'base'=>'1000.00','rate'=>(string)($taxMinor/1000),'amount'=>number_format($taxMinor/100,2,'.','')]]]);
    check_invoice(str_contains($regionalHtml,'Tax breakdown ('.$currency.')') && str_contains($regionalHtml,'Buyer tax registration number: BUYER-'.$country) && str_contains($regionalHtml,'Supply date: 11 Oct 2026') && str_contains($regionalHtml,($taxMinor/1000).'%'), $fixture.' prints confirmed tax base, rate, amount, buyer ID and supply date');
    check_invoice(str_contains($regionalHtml,$totalDisplay) && str_contains($regionalHtml,$label.' registration number: '.$taxId) && str_contains($regionalHtml,'Registered Artist '.$country) && str_contains($regionalHtml,'Due within 30 days') && str_contains($regionalHtml,'Sale date: 10 Oct 2026') && str_contains($regionalHtml,'Country: '.$country), $fixture.' renders recorded tax, exact total, seller identity, country, payment terms and distinct sale date');
    $regionalBefore=$row($regionalSale);
    $save(['invoice_seller_name'=>'Later artist name','invoice_payment_terms'=>'Different terms','tax_number'=>'LATER']);
    check_invoice($render($regionalSale)===$regionalHtml && $row($regionalSale)===$regionalBefore, $fixture.' remains unchanged after defaults change');
    $moneyCheck=$pdo->prepare('SELECT artwork_minor,shipping_minor,tax_minor,currency_code FROM sales WHERE id=?');$moneyCheck->execute([$regionalSale]);
    check_invoice($moneyCheck->fetch()===['artwork_minor'=>100000,'shipping_minor'=>0,'tax_minor'=>$taxMinor,'currency_code'=>$currency],$fixture.' preparation does not change authoritative sale money');
    if (($evidence=getenv('INVOICE_TAX_EVIDENCE_DIR')) !== false && $evidence !== '') {
        if (!is_dir($evidence)) mkdir($evidence,0777,true);
        file_put_contents($evidence.'/'.$fixture.'.html',$regionalHtml);
    }
}
$pending=$newSale();$_GET=['type'=>'invoice','sale_id'=>$pending];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$prepareHtml=(string)ob_get_clean();
check_invoice(str_contains($prepareHtml,'Prepare invoice') && invoice_read_document($pdo,$sid,$pending,'invoice')===null,'Opening a new invoice prepares it without issuance');
$post=$formPost($prepareHtml);$post['invoice_action']='save';$post['invoice_note']='Explicit note <script>not markup</script>';
$submit=static function(array $post,array $viewer) :string {$_SERVER['REQUEST_METHOD']='POST';$_POST=$post;ob_start();try{render_document_page($viewer);}catch(Throwable $e){ob_end_clean();throw $e;}return (string)ob_get_clean();};
$draftHtml=$submit($post,$owner);
check_invoice(str_contains($draftHtml,'Draft saved') && invoice_read_document($pdo,$sid,$pending,'invoice')===null,'Saving preparation persists a draft without issuing');
$stale=$submit($post,$owner);check_invoice(str_contains($stale,'another window') && invoice_preparation_load($pdo,$sid,$pending,'invoice')['revision']===1,'Stale draft cannot overwrite a newer preparation');
$valid=$formPost($draftHtml);$bad=$valid+['invoice_action'=>'issue'];$bad['tax_rows']=[['label'=>'VAT','base'=>'1000','rate'=>'20','amount'=>'200']];
$validationHtml=$submit($bad,$owner);check_invoice(str_contains($validationHtml,'add up exactly') && str_contains($validationHtml,'value="200"') && invoice_read_document($pdo,$sid,$pending,'invoice')===null,'Mismatch blocks issuance and preserves entered fields');
$beforeSequence=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
$pdo->prepare('UPDATE sales SET tax_minor=0 WHERE id=?')->execute([$pending]);
$changed=$submit($valid+['invoice_action'=>'issue'],$owner);check_invoice(str_contains($changed,'sale changed') && invoice_read_document($pdo,$sid,$pending,'invoice')===null,'Changed authoritative sale blocks stale issuance');
$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$fresh=(string)ob_get_clean();$issue=$formPost($fresh);$issue['invoice_action']='issue';$issue['buyer_tax_id']='BUYER-EU';$issue['invoice_note']='Reverse charge';$issue['tax_rows']=[['label'=>'VAT','treatment'=>'reverse-charge','base'=>'1000','rate'=>'','amount'=>'0']];
$reverseHtml=$submit($issue,$owner);$reverseRow=$row($pending);
check_invoice(str_contains($reverseHtml,'Reverse charge') && str_contains($reverseHtml,'Buyer tax registration number: BUYER-EU') && !str_contains($reverseHtml,'0%'),'Reverse-charge invoice prints explicit wording without a fabricated rate');
$nextSequence=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
check_invoice($nextSequence===$beforeSequence+1 && $reverseRow['document_number']==='INV-'.str_pad((string)$nextSequence,8,'0',STR_PAD_LEFT),'Only successful issuance advances the unique studio invoice sequence');
check_invoice($submit($issue,$owner)===$reverseHtml && $row($pending)===$reverseRow,'Repeated issue request returns the saved invoice without rewriting it');
$csrfSale=$newSale();$_GET=['type'=>'invoice','sale_id'=>$csrfSale];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$csrfHtml=(string)ob_get_clean();$csrfPost=$formPost($csrfHtml)+['invoice_action'=>'issue'];$csrfPost['_csrf']='wrong';
try{$submit($csrfPost,$owner);throw new RuntimeException('CSRF accepted');}catch(RuntimeException $e){check_invoice($e->getMessage()==='CSRF' && invoice_read_document($pdo,$sid,$csrfSale,'invoice')===null,'Issuance requires CSRF verification');}
$csrfPost['_csrf']='fixture';try{$submit($csrfPost,$owner+['deny_manage'=>true]);throw new RuntimeException('Capability accepted');}catch(RuntimeException $e){check_invoice($e->getMessage()==='Forbidden' && invoice_read_document($pdo,$sid,$csrfSale,'invoice')===null,'Issuance requires sales management capability');}
$concurrentA=$formPost($csrfHtml)+['invoice_action'=>'save'];$concurrentA['invoice_note']='New agreed payment wording';
$concurrentB=$formPost($csrfHtml)+['invoice_action'=>'save'];$concurrentB['invoice_note']='Obsolete old wording';
$submit($concurrentA,$owner);$conflictHtml=$submit($concurrentB,$owner);
check_invoice(str_contains($conflictHtml,'New agreed payment wording') && !str_contains($conflictHtml,'Obsolete old wording') && str_contains($conflictHtml,'latest saved draft'), 'A stale draft conflict displays the latest saved values instead of blessing stale text');
$afterConflict=$formPost($conflictHtml)+['invoice_action'=>'issue'];$conflictIssued=$submit($afterConflict,$owner);
check_invoice(str_contains($conflictIssued,'New agreed payment wording') && !str_contains($conflictIssued,'Obsolete old wording'), 'Issuing after a conflict preserves the latest wording that was actually displayed');
// Separate PHP/PDO workers reproduce concurrent issuance across different sales.
for($round=0;$round<=5;$round++) {
    $raceOwner=$owner;$raceStudioId=$sid;$raceArtId=$artId;
    if($round===0) {
        create_initial_account($pdo,['email'=>'first-sequence@example.test','password'=>'Fixture-only-2026!','display_name'=>'Sequence Artist','studio_name'=>'Sequence Studio']);
        $raceOwner=$pdo->query("SELECT s.id studio_id,s.owner_user_id id,s.name studio_name,u.email,s.country_code FROM studios s JOIN users u ON u.id=s.owner_user_id WHERE u.email='first-sequence@example.test'")->fetch();$raceStudioId=(int)$raceOwner['studio_id'];
        save_studio_setting($pdo,$raceStudioId,'studio_address','123 Sequence Street');
        $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,created_at,updated_at) VALUES(?,?,'SEQ-1','Sequence artwork','Painting',2026,'Oil',24,18,'in',10000,'USD',NOW(),NOW())")->execute([$raceStudioId,$raceOwner['id']]);$raceArtId=(int)$pdo->lastInsertId();$raceSales=[];
        for($n=0;$n<2;$n++){$pdo->prepare("INSERT INTO sales(studio_id,artwork_id,sale_uuid,status,artwork_minor,currency_code,created_at,updated_at) VALUES(?,?,?,'unpaid',10000,'USD',NOW(),NOW())")->execute([$raceStudioId,$raceArtId,bin2hex(random_bytes(16))]);$raceSales[]=(int)$pdo->lastInsertId();}
    } else $raceSales=[$newSale(),$newSale()];
    $raceInputs=[];$sequenceBefore=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$raceStudioId AND document_type='invoice'")->fetchColumn();
    try {
        foreach($raceSales as $raceId) {
            $_GET=['type'=>'invoice','sale_id'=>$raceId];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($raceOwner);$raceForm=(string)ob_get_clean();
            $q=$pdo->prepare('SELECT * FROM sales WHERE id=?');$q->execute([$raceId]);$raceSale=$q->fetch();
            $file=tempnam(sys_get_temp_dir(),'invoice-race-');$raceInputs[]=$file;
            file_put_contents($file,json_encode(['database'=>$database,'post'=>$formPost($raceForm)+['invoice_action'=>'issue'],'user'=>$raceOwner,'art'=>['id'=>$raceArtId],'sale'=>$raceSale,'snapshot'=>['document_type'=>'invoice']],JSON_THROW_ON_ERROR));
        }
        $children=[];foreach([$raceInputs[0],$raceInputs[0],$raceInputs[1],$raceInputs[1]] as $file) {
            $pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/invoice_issuance_worker_fixture.php',$file],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$children[]=[$process,$pipes];
        }
        $numbers=[];$failures=[];foreach($children as [$process,$pipes]) {
            $number=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);$numbers[]=$number;if($exit!==0)$failures[]=$error;
        }
        $sequenceAfter=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$raceStudioId AND document_type='invoice'")->fetchColumn();
        check_invoice($failures===[] && $numbers[0]===$numbers[1] && $numbers[2]===$numbers[3] && $numbers[0]!==$numbers[2] && $sequenceAfter===$sequenceBefore+2,'Four-worker issuance '.($round===0?'first-sequence creation':'round '.$round).' succeeds with one document per sale and no consumed extra numbers: '.implode(' ', $failures));
    } finally {foreach($raceInputs as $file)if(is_file($file))unlink($file);}
}
$failureSale=$newSale();$_GET=['type'=>'invoice','sale_id'=>$failureSale];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$failureForm=(string)ob_get_clean();$failurePost=$formPost($failureForm)+['invoice_action'=>'issue'];
$sequenceBefore=$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
$pdo->exec("CREATE TRIGGER invoice_fixture_fail BEFORE INSERT ON sale_documents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic invoice insertion failure'");
$failed=false;try{$submit($failurePost,$owner);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'Synthetic invoice insertion failure');}finally{$pdo->exec('DROP TRIGGER invoice_fixture_fail');}
$sequenceAfter=$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
check_invoice($failed && $sequenceBefore===$sequenceAfter && invoice_read_document($pdo,$sid,$failureSale,'invoice')===null && invoice_preparation_load($pdo,$sid,$failureSale,'invoice')['revision']===0,'An issuance insert failure rolls back number, draft and document together');
$submit($failurePost,$owner);check_invoice(invoice_read_document($pdo,$sid,$failureSale,'invoice')!==null,'Retry after a rolled-back insertion failure issues successfully');
$retrySale=$newSale();$_GET=['type'=>'invoice','sale_id'=>$retrySale];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$retryForm=(string)ob_get_clean();$retryPost=$formPost($retryForm)+['invoice_action'=>'issue'];
$sequenceBefore=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
$pdo->exec('SET @invoice_retry_once=0');
$pdo->exec("CREATE TRIGGER invoice_fixture_retry BEFORE INSERT ON sale_documents FOR EACH ROW BEGIN IF @invoice_retry_once=0 THEN SET @invoice_retry_once=1; SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213,MESSAGE_TEXT='Synthetic retryable conflict'; END IF; END");
try{$submit($retryPost,$owner);}finally{$pdo->exec('DROP TRIGGER invoice_fixture_retry');}
$sequenceAfter=(int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn();
check_invoice($sequenceAfter===$sequenceBefore+1 && invoice_preparation_load($pdo,$sid,$retrySale,'invoice')['revision']===1 && invoice_read_document($pdo,$sid,$retrySale,'invoice')!==null,'Retryable transaction failure is retried once without extra draft revisions or numbers');
$boundedSale=$newSale();$_GET=['type'=>'invoice','sale_id'=>$boundedSale];$_SERVER['REQUEST_METHOD']='GET';ob_start();render_document_page($owner);$boundedForm=(string)ob_get_clean();$boundedPost=$formPost($boundedForm)+['invoice_action'=>'issue'];
$pdo->exec('SET @invoice_retry_count=0');$pdo->exec("CREATE TRIGGER invoice_fixture_bounded BEFORE INSERT ON sale_documents FOR EACH ROW BEGIN SET @invoice_retry_count=@invoice_retry_count+1; SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213,MESSAGE_TEXT='Persistent retryable conflict'; END");
$retryFailed=false;try{$submit($boundedPost,$owner);}catch(PDOException $e){$retryFailed=str_contains($e->getMessage(),'Persistent retryable conflict');}finally{$pdo->exec('DROP TRIGGER invoice_fixture_bounded');}
check_invoice($retryFailed && (int)$pdo->query('SELECT @invoice_retry_count')->fetchColumn()===3 && (int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=$sid AND document_type='invoice'")->fetchColumn()===$sequenceAfter && invoice_preparation_load($pdo,$sid,$boundedSale,'invoice')['revision']===0 && invoice_read_document($pdo,$sid,$boundedSale,'invoice')===null,'Persistent retryable failures stop after three full rollbacks and remain visible');
if (($evidence=getenv('INVOICE_TAX_EVIDENCE_DIR')) !== false && $evidence !== '') {
    if (!is_dir($evidence)) mkdir($evidence,0777,true);
    file_put_contents($evidence.'/invoice.html',$html);
    file_put_contents($evidence.'/receipt.html',$receipt);
    file_put_contents($evidence.'/legacy-invoice.html',$old);
    file_put_contents($evidence.'/prepare-invoice.html',$prepareHtml);
    file_put_contents($evidence.'/invoice-validation.html',$validationHtml);
    file_put_contents($evidence.'/reverse-charge.html',$reverseHtml);
}
migrate($pdo);check_invoice($row($pending)===$reverseRow,'Reapplying migrations preserves issued snapshots and sequences');
echo "Invoice tax document database checks passed. Task database removed on exit.\n";
