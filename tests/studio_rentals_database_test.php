<?php
declare(strict_types=1);

// Rentals end to end with the real handler against a disposable local
// database: agree, change, go out, get paid, extend, come back, give the
// deposit back, cancel, and the guards around each step.
define('STUDIO_OPS', true);
const APP_VERSION = 'studio-rentals-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/modules.php';
require dirname(__DIR__).'/public/app/studio_time.php';
require dirname(__DIR__).'/public/app/studio_rentals.php';
final class RentalRedirected extends Exception {}
function db(): PDO { return $GLOBALS['rental_pdo']; }
function verify_csrf(): void { if (($_POST['_csrf']??'')!=='fixture') throw new InvalidArgumentException('Invalid token'); }
function flash(string $type,string $message): void { $GLOBALS['flashes'][]=[$type,$message]; }
function redirect(string $url): void { $GLOBALS['redirects'][]=$url; throw new RentalRedirected($url); }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function audit_event(mixed ...$args): void {}
function studio_setting(int $id,string $key,mixed $default=null): mixed { return $GLOBALS['settings'][$id][$key] ?? $default; }
function save_studio_setting(PDO $pdo,int $id,string $key,mixed $value): void { $GLOBALS['settings'][$id][$key]=$value; }
function studio_payment_plan_locked(int $studioId): bool { return !empty($GLOBALS['locked'][$studioId]); }
// Where it is reads the plan list (the locations row, owner decision 18 Oct 2026): a locked studio here is on Showcase, the others on Studio.
function studio_artist_plan_key(int $studioId): string { return !empty($GLOBALS['locked'][$studioId]) ? 'microsite' : 'artist'; }
function studio_payment_plan_message(): string { return 'Payment workflows and private prices are included in Studio ($29/month) and Studio Plus ($49/month).'; }
function record_history_add(array $user,int $artworkId,string $type,string $note): void { $GLOBALS['history'][]=[$artworkId,$type,$note]; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message.' '.json_encode(array_slice($GLOBALS['flashes']??[],-2))); echo "PASS: $message\n"; }
function post(array $user,array $fields): string
{
    $GLOBALS['flashes']=[];
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=['_csrf'=>'fixture']+$fields;
    try { handle_studio_rental_page($user); } catch (RentalRedirected) {}
    $last=end($GLOBALS['flashes']);
    return $last ? $last[0].': '.$last[1] : '';
}

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_rentals_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['rental_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db(); migrate($pdo); migrate($pdo);
    $tables=array_column($pdo->query("SHOW TABLES LIKE 'studio_rental%'")->fetchAll(PDO::FETCH_NUM),0);
    sort($tables);
    check($tables===['studio_rental_items','studio_rental_payments','studio_rentals'], 'The migration adds the three rental tables and is safe to run twice');

    create_initial_account($pdo,['email'=>'rentals-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist One','studio_name'=>'Rentals One']);
    create_initial_account($pdo,['email'=>'rentals-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist Two','studio_name'=>'Rentals Two']);
    $studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    $owner=['id'=>(int)$studios[0]['owner_user_id'],'studio_id'=>(int)$studios[0]['id'],'currency_code'=>'USD','studio_name'=>'Rentals One','email'=>'rentals-one@example.test'];
    $other=['id'=>(int)$studios[1]['owner_user_id'],'studio_id'=>(int)$studios[1]['id'],'currency_code'=>'USD','studio_name'=>'Rentals Two','email'=>'rentals-two@example.test'];
    $now=gmdate('Y-m-d H:i:s');
    $work=static function (array $who,string $title,string $ref,string $availability='available') use ($pdo,$now): int {
        $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,availability_status,catalogue_status,record_status,created_at,updated_at) VALUES (?,?,?,?,'Painting',2025,'Acrylic on canvas',48,36,'in',1200000,'USD',?,'active','published',?,?)")
            ->execute([$who['studio_id'],$who['id'],$ref,$title,$availability,$now,$now]);
        return (int)$pdo->lastInsertId();
    };
    $ivoryHour=$work($owner,'Ivory Hour','SO-000012');
    $nightSignal=$work($owner,'Night Signal','SO-000013');
    $saffron=$work($owner,'Saffron Weather','SO-000014');
    $sold=$work($owner,'Sold Work','SO-000015','sold');
    $held=$work($owner,'Held Work','SO-000016','reserved');
    $foreign=$work($other,'Other Studio Work','SO-000099');
    $rental=static fn (int $id): array => $pdo->query('SELECT * FROM studio_rentals WHERE id='.$id)->fetch();
    $lines=static fn (int $id): array => $pdo->query('SELECT kind,amount_minor,paid_minor,due_on,status FROM studio_rental_payments WHERE rental_id='.$id.' ORDER BY due_on,id')->fetchAll();
    $form=['rental_action'=>'save','rental_new_name'=>'Lantern Road Productions','rental_new_email'=>'Sets@LanternRoad.example','rental_production'=>'The Quiet Hours','rental_on_camera'=>'yes',
        'rental_works'=>[$ivoryHour,$nightSignal],'rental_start_on'=>'2026-10-01','rental_end_on'=>'2026-12-14','rental_fee'=>'4,800','rental_fee_basis'=>'whole','rental_upfront_percent'=>'50',
        'rental_rest_due'=>'return','rental_deposit'=>'1,000','rental_delivery'=>'350','rental_insurance_by'=>'renter','rental_payment_terms'=>'Balance due within 14 days of return'];


    // Checks on the form.
    check(post($owner,['rental_end_on'=>'2026-09-01']+$form)==='error: The works must come back on or after the day they go out.', 'The return date cannot come before the start');
    check(post($owner,['rental_works'=>[$sold]]+$form)==='error: Sold Work is sold, so it cannot be rented out.', 'A sold work cannot be rented');
    check(post($owner,['rental_works'=>[$held]]+$form)==='error: Held Work is being held for someone, so it cannot be rented out.', 'A held work cannot be rented');
    check(post($owner,['rental_works'=>[$foreign]]+$form)==='error: One of the works could not be found.', 'Another studio\'s work cannot be rented');
    check(post($owner,['rental_fee'=>'lots']+$form)==='error: Enter the fee as an amount, for example 1,000, or leave it blank.', 'The fee must be an amount');
    check(post($owner,['rental_upfront_percent'=>'120']+$form)==='error: Enter how much is paid up front as a percentage from 0 to 100.', 'Up front is a percentage');

    // Agree it.
    post($owner,$form);
    $first=(int)$pdo->query("SELECT id FROM studio_rentals WHERE rental_number='R-0001'")->fetchColumn();
    $r=$rental($first);
    check($first>0 && $r['status']==='agreed' && (int)$r['total_fee_minor']===480000 && (int)$r['on_camera']===1 && $r['currency_code']==='USD', 'A rental is agreed with its fee and number R-0001');
    $contact=$pdo->query('SELECT * FROM contacts WHERE id='.(int)$r['contact_id'])->fetch();
    check($contact['name']==='Lantern Road Productions' && $contact['email']==='sets@lanternroad.example' && (int)$contact['studio_id']===$owner['studio_id'], 'A new renter is added to People');
    check(array_map(static fn (array $l): string => $l['kind'].':'.$l['amount_minor'].':'.$l['due_on'], $lines($first))===['upfront:240000:2026-10-01','delivery:35000:2026-10-01','deposit:100000:2026-10-01','balance:240000:2026-12-14'], 'The money lines follow the terms');
    check(post($owner,['rental_works'=>[$ivoryHour,$saffron],'rental_new_name'=>'Someone Else']+$form)==='error: Ivory Hour is already in another rental. Finish or cancel that one first.', 'A work cannot be in two open rentals');
    check(post($other,['rental_action'=>'out','rental_id'=>$first])==='error: That rental could not be found.' && $rental($first)['status']==='agreed', 'Another studio cannot touch the rental');

    // Change it before it goes out.
    post($owner,['rental_id'=>$first,'rental_contact_id'=>$r['contact_id'],'rental_new_name'=>'','rental_fee'=>'600','rental_fee_basis'=>'month','rental_upfront_percent'=>'0','rental_rest_due'=>'monthly']+$form);
    $r=$rental($first);
    check((int)$r['total_fee_minor']===180000 && count(array_filter($lines($first), static fn (array $l): bool => $l['kind']==='installment'))===3 && (int)$pdo->query('SELECT COUNT(*) FROM studio_rental_items WHERE rental_id='.$first)->fetchColumn()===2, 'Changing an agreed rental works the money out again');
    post($owner,['rental_id'=>$first,'rental_contact_id'=>$r['contact_id'],'rental_new_name'=>'']+$form);
    check((int)$rental($first)['total_fee_minor']===480000 && (int)$pdo->query('SELECT COUNT(*) FROM contacts WHERE studio_id='.$owner['studio_id'])->fetchColumn()===1, 'Changing it back keeps the same renter');

    // It goes out.
    check(post($owner,['rental_action'=>'out','rental_id'=>$first,'condition_out'=>[$ivoryHour=>'Excellent.']])==='error: Write one line about the condition of Night Signal before it leaves.' && $rental($first)['status']==='agreed', 'Every work needs its condition before it goes out');
    post($owner,['rental_action'=>'out','rental_id'=>$first,'condition_out'=>[$ivoryHour=>'Excellent. Small rub, lower left.',$nightSignal=>'Excellent.'],'receipt_signed'=>'1','signed_on'=>'2026-10-01']);
    $r=$rental($first);
    check($r['status']==='out' && $r['out_signed_on']==='2026-10-01', 'Marked out on rental, with the signed receipt');
    $place=$pdo->query('SELECT l.name,l.location_type FROM artworks a JOIN locations l ON l.id=a.current_location_id WHERE a.id='.$ivoryHour)->fetch();
    check($place['name']==='Lantern Road Productions' && $place['location_type']==='rental_client' && (int)$pdo->query("SELECT COUNT(*) FROM artwork_movements WHERE movement_type='rental_out'")->fetchColumn()===2, 'Each work is recorded at the renter, with a movement');
    $GLOBALS['settings'][$owner['studio_id']]['date_style']='Sep 12, 2026';
    check(str_starts_with(studio_artwork_place_text(get_artwork($owner['studio_id'],$ivoryHour),$owner['studio_id']),'On rental to Lantern Road Productions, back '), 'Where it is says who has it and when it comes back');
    check(post($owner,['rental_id'=>$first,'rental_contact_id'=>$r['contact_id'],'rental_new_name'=>'']+$form)==='error: A rental can only be changed before the works go out.', 'A rental cannot be changed once it is out');
    studio_artwork_save_place($owner,$ivoryHour,['where_kind'=>'storage','where_name'=>'Unit 4']);
    check((string)$pdo->query('SELECT l.name FROM artworks a JOIN locations l ON l.id=a.current_location_id WHERE a.id='.$ivoryHour)->fetchColumn()==='Lantern Road Productions', 'The Price tab cannot move a work that is out on rental');

    // Money.
    $id=static fn (string $kind) => (int)$pdo->query("SELECT id FROM studio_rental_payments WHERE rental_id=$first AND kind='$kind' ORDER BY id LIMIT 1")->fetchColumn();
    check(post($owner,['rental_action'=>'payment','rental_id'=>$first,'payment_id'=>$id('upfront'),'amount'=>'3,000'])==='error: Enter an amount up to $2,400.00.', 'A payment cannot be more than what is due');
    post($owner,['rental_action'=>'payment','rental_id'=>$first,'payment_id'=>$id('upfront'),'amount'=>'1,000','paid_on'=>'2026-10-01','method'=>'bank_transfer']);
    post($owner,['rental_action'=>'payment','rental_id'=>$first,'payment_id'=>$id('upfront'),'paid_on'=>'2026-10-02','method'=>'zelle','reference'=>'ZL-1']);
    post($owner,['rental_action'=>'payment','rental_id'=>$first,'payment_id'=>$id('deposit'),'paid_on'=>'2026-10-01','method'=>'check']);
    $up=$pdo->query('SELECT * FROM studio_rental_payments WHERE id='.$id('upfront'))->fetch();
    check($up['status']==='paid' && (int)$up['paid_minor']===240000 && $up['method']==='zelle', 'A part payment and the rest add up to the up-front share');
    check(post($owner,['rental_action'=>'payment','rental_id'=>$first,'payment_id'=>$id('upfront')])==='error: That payment is already recorded or could not be found.', 'A paid line cannot be paid twice');
    $money=studio_rental_money(studio_rental_payments($owner['studio_id'],$first));
    check($money===['owed'=>515000,'received'=>240000,'due'=>275000], 'The money summary keeps the deposit apart');
    check(post($owner,['rental_action'=>'deposit-back','rental_id'=>$first,'payment_id'=>$id('deposit')])==='error: Give the deposit back after the works return.', 'The deposit is held while the works are out');

    // Today.
    $items=studio_rental_attention_items($owner['studio_id'],'2026-12-12');
    check(count($items)>=2 && str_contains($items[0]['title'],'comes back from Lantern Road Productions') && str_contains($items[1]['title'],'owes'), 'Today shows a work coming back soon and money that is due');

    // More time.
    check(post($owner,['rental_action'=>'extend','rental_id'=>$first,'new_end_on'=>'2026-12-01'])==='error: Choose a new return date after Dec 14, 2026.', 'An extension must be later');
    post($owner,['rental_action'=>'extend','rental_id'=>$first,'new_end_on'=>'2027-01-15','extra_fee'=>'1,000','extra_due'=>'return']);
    $kinds=array_column($lines($first),'due_on','kind');
    check($rental($first)['end_on']==='2027-01-15' && $kinds['balance']==='2027-01-15' && $kinds['extension']==='2027-01-15', 'Extending moves the balance and adds the extra fee');

    // Back.
    check(post($owner,['rental_action'=>'return','rental_id'=>$first,'condition_back'=>[$ivoryHour=>'Same.']])==='error: Write one line about the condition of Night Signal as it came back.', 'Every work needs its condition when it comes back');
    post($owner,['rental_action'=>'return','rental_id'=>$first,'condition_back'=>[$ivoryHour=>'Same as it left.',$nightSignal=>'Same.'],'return_kind'=>'gallery','return_name'=>'Reyes Gallery']);
    check($rental($first)['status']==='returned' && studio_artwork_place_text(get_artwork($owner['studio_id'],$nightSignal),$owner['studio_id'])==='At Reyes Gallery', 'Recording the return puts the works where the artist said');
    check(post($owner,['rental_action'=>'deposit-back','rental_id'=>$first,'payment_id'=>$id('deposit'),'returned_on'=>'2027-01-16'])==='success: The deposit is recorded as given back.' && $pdo->query('SELECT status FROM studio_rental_payments WHERE id='.$id('deposit'))->fetchColumn()==='returned', 'The deposit is given back after the return');
    post($owner,['rental_action'=>'signed','rental_id'=>$first,'side'=>'back','signed_on'=>'2027-01-16']);
    check($rental($first)['return_signed_on']==='2027-01-16', 'The signed return receipt is recorded');
    post($owner,['rental_action'=>'terms','rental_id'=>$first,'terms_text'=>'The renter keeps the works indoors.','terms_default'=>'1']);
    check($rental($first)['terms_text']==='The renter keeps the works indoors.' && ($GLOBALS['settings'][$owner['studio_id']]['rental_terms_text']??'')==='The renter keeps the works indoors.', 'Rental terms are saved and reused for new rentals');

    // Cancel.
    post($owner,['rental_works'=>[$saffron],'rental_new_name'=>'Harbor House Restaurant','rental_upfront_percent'=>'100']+$form);
    $second=(int)$pdo->query("SELECT id FROM studio_rentals WHERE rental_number='R-0002'")->fetchColumn();
    check($rental($second)['terms_text']==='The renter keeps the works indoors.', 'A new rental starts with the saved terms');
    check(post($owner,['rental_action'=>'cancel','rental_id'=>$second])==='error: Tick the box to confirm the cancellation. Nothing was changed.' && $rental($second)['status']==='agreed', 'Cancelling needs the confirmation');
    post($owner,['rental_action'=>'cancel','rental_id'=>$second,'cancel_confirmed'=>'yes']);
    check($rental($second)['status']==='cancelled' && (int)$pdo->query("SELECT COUNT(*) FROM studio_rental_payments WHERE rental_id=$second AND status<>'cancelled'")->fetchColumn()===0, 'A cancelled rental keeps its record and its money lines are cancelled');
    check(post($owner,['rental_action'=>'cancel','rental_id'=>$first,'cancel_confirmed'=>'yes'])==='error: Only a rental that has not gone out can be canceled. Record the return instead.', 'A rental that went out cannot be cancelled');
    post($owner,['rental_works'=>[$saffron],'rental_new_name'=>'Reyes Gallery']+$form);
    check((int)$pdo->query("SELECT COUNT(*) FROM studio_rentals WHERE rental_number='R-0003'")->fetchColumn()===1, 'A work from a cancelled rental can be rented again');

    // Removing a work that has been on a rental.
    try { delete_artwork_record($owner,get_artwork($owner['studio_id'],$ivoryHour)); $refused=false; } catch (InvalidArgumentException $e) { $refused=str_contains($e->getMessage(),'has been on a rental'); }
    check($refused && get_artwork($owner['studio_id'],$ivoryHour)!==null, 'A work that has been on a rental can be archived but not removed');

    // Where it is, set by hand.
    studio_artwork_save_place($owner,$nightSignal,['where_kind'=>'storage','where_name'=>'Unit 4']);
    check(studio_artwork_place_text(get_artwork($owner['studio_id'],$nightSignal),$owner['studio_id'])==='In storage, Unit 4', 'Where it is can be set to a storage unit');
    studio_artwork_save_place($owner,$nightSignal,['where_kind'=>'studio','where_name'=>'ignored']);
    check(studio_artwork_place_text(get_artwork($owner['studio_id'],$nightSignal),$owner['studio_id'])==='In my studio', 'And back to the studio');

    echo "Rentals database test passed.\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
