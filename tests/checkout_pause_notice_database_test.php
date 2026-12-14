<?php
declare(strict_types=1);

// Telling the artist when an address change pauses checkout (issue #736).
// Real functions against a disposable local database; mail is a stub.
// The tax rule itself (a changed address switches checkout off) is unchanged
// and is checked again here.
define('STUDIO_OPS', true);
const APP_VERSION = 'checkout-pause-test';
function client_ip(): string { return '127.0.0.1'; }
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/platform.php';
require dirname(__DIR__).'/public/app/ui_text.php';
require dirname(__DIR__).'/public/app/studio_tax_profile.php';
require dirname(__DIR__).'/public/app/checkout_pause.php';
function db(): PDO { return $GLOBALS['pause_pdo']; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function absolute_url(string $path): string { return 'https://studio.example.test'.$path; }
function studio_notification_recipient(int $studioId): array { return ['artist'.$studioId.'@example.test','Alex Rowan']; }
function send_email(int $studioId,string $to,string $toName,string $subject,string $body,string $reference='',string $replyTo='',string $html='',string $fromName='',array $attachments=[]): string
{
    $GLOBALS['mails'][]=compact('studioId','to','toName','subject','body','reference','replyTo','html','fromName');
    return 'not_configured';
}
// The payment company chosen under Payments, per studio: none unless a case says otherwise (a US studio then types no rate).
function studio_setting(int $studioId,string $key,mixed $default=null): mixed { return $key==='payment_provider'?($GLOBALS['provider'][$studioId]??''):$default; }
function payment_provider_key_from_label(string $label): string { return strtolower($label); }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }

$root=dirname(__DIR__).'/public/app/';
$read=static fn(string $file): string => (string) file_get_contents($root.$file);

// --- Wiring: the notices sit where checkout's state is shown, using the existing Studio notice.
check(str_contains($read('bootstrap.php'),"require_once app_path('checkout_pause.php');"),'The pause notice is loaded with the app');
check(str_contains($read('settings_approved.php'),"checkout_pause_profile_notice(db(),\$id,drawer_current_url(['settings'=>1,'section'=>'selling']))"),'You shows the notice with the way to Selling');
check(str_contains($read('settings_approved.php'),"if(in_array(\$section,['profile','selling'],true))checkout_pause_send_email(\$pdo,\$studioId);"),'The email is sent after the address save is kept');
check(strpos($read('settings_approved.php'),'checkout_pause_send_email(')>strpos($read('settings_approved.php'),'studio_tax_service_sync($pdo,$studioId'),'The email waits for the automatic tax check, so it names the real next step');
check(strpos($read('settings_approved.php'),'checkout_pause_send_email(')>strpos($read('settings_approved.php'),'if($pdo->inTransaction())$pdo->commit();if($profileCleanupQueued)'),'The email waits until the save has committed');
check(str_contains($read('selling_settings.php'),"checkout_pause_selling_notice(\$pdo, \$id)"),'Selling shows the same reason with the next step');
check(str_contains($read('modules.php'),"if (!empty(\$preference['checkout_enabled'])) checkout_pause_clear(\$pdo, \$studioId,"),'Turning checkout on clears the reason');
$source=$read('checkout_pause.php');
check(!str_contains($source,"\u{2014}") && !preg_match('/colour|behaviour|organis/i',$source),'No em dashes, US spelling');
check(substr_count($source,"t('checkout_pause.")>=12,'Every visible word goes through the text helper');

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host,['127.0.0.1','localhost'],true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_pause_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['pause_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db();
    $GLOBALS['mails']=[];

    // --- Database: additive and safe to run twice.
    migrate($pdo); migrate($pdo); apply_checkout_pause_migration($pdo);
    check(count($pdo->query("SHOW TABLES LIKE 'studio_checkout_pauses'")->fetchAll())===1,'The migration adds one table and is safe to run twice');
    check((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0070_checkout_pause_reason'")->fetchColumn()===1,'The migration is recorded once');

    create_initial_account($pdo,['email'=>'pause-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Alex Rowan','studio_name'=>'Alex Rowan Studio']);
    create_initial_account($pdo,['email'=>'pause-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Other Artist','studio_name'=>'Other Studio']);
    $studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    [$on,$off]=[(int)$studios[0]['id'],(int)$studios[1]['id']];
    [$onUser,$offUser]=[(int)$studios[0]['owner_user_id'],(int)$studios[1]['owner_user_id']];
    $refused=false;
    try { $pdo->prepare("INSERT INTO studio_checkout_pauses (studio_id,reason_code,paused_at) VALUES (?,?,?)")->execute([$on,'Address changed','2026-10-17 10:00:00']); } catch (PDOException) { $refused=true; }
    check($refused,'The reason is stored as a code: English words are refused by the database');

    $address=static fn(string $street): array => ['legal_name'=>'Rowan Studio LLC','address_line1'=>$street,'address_line2'=>'','city'=>'Los Angeles','state_code'=>'CA','postal_code'=>'90012','country_code'=>'US'];
    $time=new DateTimeImmutable('2026-10-17 10:00:00',new DateTimeZone('UTC'));
    foreach ([[$on,$onUser],[$off,$offUser]] as [$sid,$uid]) {
        studio_tax_save_profile($pdo,$sid,$address('1 First Street'),$uid,$time);
        $pdo->prepare("INSERT INTO studio_payment_preferences (studio_id,selected_provider,active_connection_id,checkout_enabled,currency_code,row_version,created_at,updated_at) VALUES (?,'paypal',NULL,?,'USD',1,?,?)")
            ->execute([$sid,$sid===$on?1:0,'2026-10-17 10:00:00','2026-10-17 10:00:00']);
    }
    $checkout=static function(int $sid) use ($pdo): int { $s=$pdo->prepare('SELECT checkout_enabled FROM studio_payment_preferences WHERE studio_id=?'); $s->execute([$sid]); return (int)$s->fetchColumn(); };
    $pauseRow=static function(int $sid) use ($pdo): ?array { $s=$pdo->prepare('SELECT * FROM studio_checkout_pauses WHERE studio_id=?'); $s->execute([$sid]); $r=$s->fetch(); return is_array($r)?$r:null; };
    // The settings save: the address inside its transaction, then the email.
    $save=static function(int $sid,int $uid,string $street,string $at) use ($pdo,$address): void {
        $pdo->beginTransaction();
        studio_tax_save_profile($pdo,$sid,$address($street),$uid,new DateTimeImmutable($at,new DateTimeZone('UTC')));
        $pdo->commit();
        checkout_pause_send_email($pdo,$sid);
    };
    $youNotice=static fn(int $sid): string => checkout_pause_profile_notice($pdo,$sid,'/?page=dashboard&settings=1&section=selling');
    $sellingNotice=static fn(int $sid): string => checkout_pause_selling_notice($pdo,$sid);
    check($checkout($on)===1 && $pauseRow($on)===null && $youNotice($on)==='','Before any change: checkout on, nothing recorded, no notice');

    // --- Address change with checkout on.
    $save($on,$onUser,'22 New Street','2026-10-17 11:00:00');
    check($checkout($on)===0,'The tax rule is unchanged: a new address still pauses checkout');
    $row=$pauseRow($on);
    check(is_array($row) && $row['reason_code']==='address_changed' && $row['paused_at']==='2026-10-17 11:00:00' && $row['cleared_at']===null,'Why checkout paused is recorded: address_changed, and when');
    // US without a typed rate: the tax check has not passed yet in this test (it runs on the Selling save).
    $you=$youNotice($on);
    check(str_contains($you,'Your new address switched checkout off, and the automatic sales tax check for it did not finish. Save Selling again to retry') && str_contains($you,'Go to Selling') && str_contains($you,'section=selling') && str_contains($you,'data-checkout-pause-step="check"') && str_contains($you,'class="set-trial"'),'US without a typed rate, check not finished: You says so and goes to Selling');
    $selling=$sellingNotice($on);
    check(str_contains($selling,'Save this page again to retry, then turn the Buy button back on under Payments') && !str_contains($selling,'set-btn'),'On Selling the fix is on the page: save again, no button');
    check(!str_contains($you.$selling,'while we check'),'Nothing tells the artist to wait');
    check(count($GLOBALS['mails'])===1,'One email is queued');
    $mail=$GLOBALS['mails'][0];
    check($mail['to']==='artist'.$on.'@example.test' && $mail['fromName']==='' && $mail['reference']==='checkout-pause:'.$on,'It goes to the artist from the usual Studio sender');
    check($mail['subject']==='Your new address switched checkout off','The email leads with what happened');
    check(str_contains($mail['html'],'background:#f4f2ef') && str_contains($mail['html'],'Alex Rowan Studio') && str_contains($mail['html'],'Go to Selling') && str_contains($mail['html'],'https://studio.example.test/?page=getting-paid&amp;settings=1&amp;section=selling'),'The email uses the light Messages card; the check is still needed, so it links to Selling');
    check(str_contains($mail['body'],'Save Selling again to retry') && str_contains($mail['body'],'Collectors can still write to you') && !str_contains($mail['body'].$mail['subject'],"\u{2014}"),'The email says the same thing in plain words');
    check($pauseRow($on)['email_state']==='not_configured' && $pauseRow($on)['emailed_at']!==null,'The email attempt is kept with the reason');
    checkout_pause_send_email($pdo,$on); checkout_pause_send_email($pdo,$on);
    check(count($GLOBALS['mails'])===1,'Never more than one email per address change, however often it is asked');

    // US without a typed rate, the check passed: the one step is the Buy button.
    $pdo->prepare("UPDATE studio_tax_profiles SET verification_state='verified',verified_at='2026-10-17 11:00:00',verified_source='official-ca',verified_source_version='acct_TEST' WHERE studio_id=?")->execute([$on]);
    $you=$youNotice($on);
    check(str_contains($you,'Your new address switched checkout off. Your works show Inquire until you turn the Buy button back on under Payments.') && str_contains($you,'Open Payments') && str_contains($you,'href="/?page=getting-paid"') && !str_contains($you,'section=selling'),'US without a typed rate, check passed: You links straight to Payments');
    $selling=$sellingNotice($on);
    check(str_contains($selling,'turn the Buy button back on under Payments') && str_contains($selling,'Open Payments') && str_contains($selling,'page=getting-paid'),'Selling says the same, with Open Payments');

    // --- Same address saved again: nothing.
    $save($on,$onUser,'22 New Street','2026-10-17 12:00:00');
    check(count($GLOBALS['mails'])===1 && $pauseRow($on)['paused_at']==='2026-10-17 11:00:00','The same address saved again changes nothing and sends nothing');

    // --- Address change with checkout already off: no notice, no email.
    $save($off,$offUser,'99 Other Street','2026-10-17 11:00:00');
    check($pauseRow($off)===null && $youNotice($off)==='' && $sellingNotice($off)==='' && count($GLOBALS['mails'])===1,'Checkout already off: no notice and no email');
    // Nor a second email for the paused studio when its address changes again while checkout is still off.
    $save($on,$onUser,'33 Third Street','2026-10-17 13:00:00');
    check(count($GLOBALS['mails'])===1 && $pauseRow($on)['paused_at']==='2026-10-17 11:00:00','A further change while checkout is still off sends nothing new');

    // --- Checkout back on: the notice is gone.
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=1 WHERE studio_id=?')->execute([$on]);
    check($youNotice($on)==='' && $sellingNotice($on)==='','Checkout on again by any route: the notice is gone');
    checkout_pause_clear($pdo,$on,new DateTimeImmutable('2026-10-17 14:00:00',new DateTimeZone('UTC')));
    check($pauseRow($on)['cleared_at']==='2026-10-17 14:00:00','Turning checkout on clears the reason');
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=0 WHERE studio_id=?')->execute([$on]);
    check($youNotice($on)==='','Switching checkout off by hand later does not bring back an old reason');
    checkout_pause_send_email($pdo,$on);
    check(count($GLOBALS['mails'])===1,'A cleared pause never emails');

    // --- A later address change with checkout on owes one new email.
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=1 WHERE studio_id=?')->execute([$on]);
    $save($on,$onUser,'44 Fourth Street','2026-10-17 15:00:00');
    check($checkout($on)===0 && $youNotice($on)!=='' && count($GLOBALS['mails'])===2,'The next address change with checkout on is recorded and emailed once');

    // --- The other cases: one studio each, checkout on, then a new street.
    $studioWith=static function(string $email,string $name,array $first,?int $rate) use ($pdo,$time): array {
        create_initial_account($pdo,['email'=>$email,'password'=>'Fixture-only-2026!','display_name'=>$name,'studio_name'=>$name.' Studio']);
        $row=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id DESC LIMIT 1')->fetch();
        [$sid,$uid]=[(int)$row['id'],(int)$row['owner_user_id']];
        studio_tax_save_profile($pdo,$sid,$first,$uid,$time);
        if ($rate!==null) studio_tax_save_international_rate($pdo,$sid,$rate,$uid,$time);
        $pdo->prepare("INSERT INTO studio_payment_preferences (studio_id,selected_provider,active_connection_id,checkout_enabled,currency_code,row_version,created_at,updated_at) VALUES (?,'paypal',NULL,1,'USD',1,?,?)")->execute([$sid,'2026-10-17 10:00:00','2026-10-17 10:00:00']);
        return [$sid,$uid];
    };
    $saveAddress=static function(int $sid,int $uid,array $next) use ($pdo): void {
        $pdo->beginTransaction();
        studio_tax_save_profile($pdo,$sid,$next,$uid,new DateTimeImmutable('2026-10-17 16:00:00',new DateTimeZone('UTC')));
        $pdo->commit();
        checkout_pause_send_email($pdo,$sid);
    };
    $lastMail=static fn(): array => $GLOBALS['mails'][count($GLOBALS['mails'])-1];

    // US with PayPal: the typed rate stays, so the one step is the Buy button.
    [$pp,$ppUser]=$studioWith('pause-paypal@example.test','Pat Paypal',$address('1 First Street'),95000);
    $GLOBALS['provider'][$pp]='PayPal';
    $saveAddress($pp,$ppUser,$address('2 Second Street'));
    check(studio_tax_international_rate($pdo,$pp)['rate']===95000,'US with PayPal: the typed rate is kept');
    check(str_contains($youNotice($pp),'data-checkout-pause-step="turn_on"') && str_contains($youNotice($pp),'Open Payments') && str_contains($youNotice($pp),'href="/?page=getting-paid"'),'US with PayPal: You links straight to Payments');
    check(count($GLOBALS['mails'])===3 && str_contains($lastMail()['body'],'until you turn the Buy button back on under Payments') && str_contains($lastMail()['html'],'Open Payments') && str_contains($lastMail()['body'],'Open Payments: https://studio.example.test/?page=getting-paid') && !str_contains($lastMail()['body'],'section=selling'),'US with PayPal: one email, Open Payments goes to Payments');

    // Outside the US, same country: the rate stays.
    $dk=static fn(string $street,string $country='DK'): array => ['legal_name'=>'Nordic Studio ApS','address_line1'=>$street,'address_line2'=>'','city'=>'Copenhagen','state_code'=>'','postal_code'=>'1000','country_code'=>$country];
    [$abroad,$abroadUser]=$studioWith('pause-abroad@example.test','Dana Dane',$dk('1 Strøget'),250000);
    $saveAddress($abroad,$abroadUser,$dk('2 Nyhavn'));
    check(studio_tax_international_rate($pdo,$abroad)['rate']===250000 && str_contains($youNotice($abroad),'data-checkout-pause-step="turn_on"') && str_contains($sellingNotice($abroad),'Open Payments'),'Abroad, same country: the rate is kept, the one step is the Buy button');
    check(count($GLOBALS['mails'])===4 && str_contains($lastMail()['html'],'Open Payments'),'Abroad, same country: one email to Payments');

    // Outside the US, a new country with no rate saved: the rate is the missing step.
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=1 WHERE studio_id=?')->execute([$abroad]);
    $saveAddress($abroad,$abroadUser,$dk('3 Drottninggatan','SE'));
    check(studio_tax_international_rate($pdo,$abroad)['rate']===null,'A new country clears the old rate');
    $you=$youNotice($abroad); $selling=$sellingNotice($abroad);
    check(str_contains($you,'Your new address switched checkout off, and it has no tax rate yet. Enter your rate under Selling') && str_contains($you,'Go to Selling') && str_contains($you,'section=selling'),'New country, no rate: You says the rate is missing and goes to Selling');
    check(str_contains($selling,'Enter your rate below and save') && !str_contains($selling,'set-btn'),'New country, no rate: Selling points to the rate box on the page');
    check(count($GLOBALS['mails'])===5 && str_contains($lastMail()['body'],'no tax rate yet') && str_contains($lastMail()['html'],'section=selling'),'New country, no rate: one email, to Selling');
    // The rate saved: the one step left is the Buy button.
    studio_tax_save_international_rate($pdo,$abroad,250000,$abroadUser,$time);
    check(str_contains($youNotice($abroad),'data-checkout-pause-step="turn_on"'),'Once the rate is saved, the notice moves on to the Buy button');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
echo "Checkout pause notice test passed.\n";
