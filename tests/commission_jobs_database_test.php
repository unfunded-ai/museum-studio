<?php
declare(strict_types=1);

// Commissions the artist has landed: add one, record the deposit, record the
// balance. Real handlers against a disposable local database.
define('STUDIO_OPS', true);
const APP_VERSION = 'commission-jobs-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/modules.php';
require dirname(__DIR__).'/public/app/studio_time.php';
require dirname(__DIR__).'/public/app/commission_jobs.php';
function db(): PDO { return $GLOBALS['commission_pdo']; }
function verify_csrf(): void { if (($_POST['_csrf']??'')!=='fixture') throw new InvalidArgumentException('Invalid token'); }
function flash(string $type,string $message): void { $GLOBALS['flashes'][]=[$type,$message]; }
function redirect(string $url): void { $GLOBALS['redirects'][]=$url; }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function audit_event(mixed ...$args): void {}
function notify_sale_recorded(mixed ...$args): void {}
function studio_setting(int $id,string $key,mixed $default=null): mixed { return $GLOBALS['settings'][$id][$key] ?? $default; }
function save_studio_setting(PDO $pdo,int $id,string $key,mixed $value): void { $GLOBALS['settings'][$id][$key]=$value; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function csrf_field(): string { return ''; }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message.' '.json_encode($GLOBALS['flashes']??[])); echo "PASS: $message\n"; }

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_commission_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['commission_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db(); migrate($pdo); migrate($pdo);
    create_initial_account($pdo,['email'=>'commission-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist One','studio_name'=>'Commission One']);
    create_initial_account($pdo,['email'=>'commission-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist Two','studio_name'=>'Commission Two']);
    $studios=$pdo->query('SELECT id,owner_user_id,currency_code FROM studios ORDER BY id')->fetchAll();
    $owner=['id'=>(int)$studios[0]['owner_user_id'],'studio_id'=>(int)$studios[0]['id'],'currency_code'=>'USD','studio_name'=>'Commission One'];
    $other=['id'=>(int)$studios[1]['owner_user_id'],'studio_id'=>(int)$studios[1]['id'],'currency_code'=>'USD','studio_name'=>'Commission Two'];
    $_SERVER['REQUEST_METHOD']='POST';

    $columns = array_column($pdo->query('SHOW COLUMNS FROM sales')->fetchAll(), 'Field');
    check(in_array('is_commission',$columns,true) && in_array('commission_deposit_percent',$columns,true), 'Migration adds the commission columns and is safe to run twice');

    $_POST=['_csrf'=>'fixture','module_action'=>'commission-create','commission_title'=>'Signal Register, No. 4','commission_price'=>'12000','commission_deposit_percent'=>'50','commission_new_name'=>'Morgan Hale','commission_new_email'=>'Morgan@Example.test','commission_zelle_to'=>'studio@example.test','commission_check_payable_to'=>'Commission One'];
    handle_module_page($owner,'sales');
    $sale=$pdo->query('SELECT * FROM sales WHERE is_commission=1')->fetch();
    check($sale && $sale['status']==='unpaid' && (int)$sale['artwork_minor']===1200000, 'Adding a commission records an unpaid sale at the agreed price');
    $art=get_artwork($owner['studio_id'],(int)$sale['artwork_id']);
    check($art['record_status']==='draft' && $art['availability_status']==='reserved', 'The commissioned work is a private draft, reserved for the collector');
    $contact=$pdo->query('SELECT * FROM contacts WHERE id='.(int)$sale['contact_id'])->fetch();
    check($contact['name']==='Morgan Hale' && $contact['email']==='morgan@example.test', 'A new collector is added to People');
    check(($GLOBALS['settings'][$owner['studio_id']]['commission_zelle_to']??'')==='studio@example.test', 'Zelle details are saved for future invoices');
    $state=commission_state($sale);
    check($state['key']==='deposit' && $state['deposit']===600000 && $state['balance']===600000, 'The deposit is 50% and the balance the rest');

    $_POST=['_csrf'=>'fixture','module_action'=>'mark-paid','sale_id'=>$sale['id']];
    handle_module_page($owner,'sales');
    check($pdo->query('SELECT status FROM sales WHERE id='.(int)$sale['id'])->fetchColumn()==='unpaid', 'The ordinary Payment received button cannot skip the deposit');

    $_POST=['_csrf'=>'fixture','module_action'=>'commission-payment','sale_id'=>$sale['id'],'commission_part'=>'deposit','commission_method'=>'Zelle'];
    handle_module_page($other,'sales');
    check(commission_paid_minor($owner['studio_id'],(int)$sale['id'])===0, 'Another studio cannot record a payment on this commission');
    handle_module_page($owner,'sales');
    $sale=$pdo->query('SELECT * FROM sales WHERE id='.(int)$sale['id'])->fetch();
    check(commission_paid_minor($owner['studio_id'],(int)$sale['id'])===600000 && $sale['status']==='unpaid' && commission_state($sale)['key']==='balance', 'Deposit received records exactly the deposit and the work stays reserved');
    handle_module_page($owner,'sales');
    check(commission_paid_minor($owner['studio_id'],(int)$sale['id'])===600000, 'Repeating the deposit does not record it twice');

    $_POST=['_csrf'=>'fixture','module_action'=>'cancel','sale_id'=>$sale['id'],'cancel_confirmed'=>'yes'];
    handle_module_page($owner,'sales');
    check($pdo->query('SELECT status FROM sales WHERE id='.(int)$sale['id'])->fetchColumn()==='unpaid', 'A commission with a deposit cannot be cancelled as unpaid');

    $_POST=['_csrf'=>'fixture','module_action'=>'commission-payment','sale_id'=>$sale['id'],'commission_part'=>'balance','commission_method'=>'Check','commission_reference'=>'1042'];
    handle_module_page($owner,'sales');
    $sale=$pdo->query('SELECT * FROM sales WHERE id='.(int)$sale['id'])->fetch();
    check($sale['status']==='paid' && commission_paid_minor($owner['studio_id'],(int)$sale['id'])===1200000, 'Balance received completes the payment');
    check(get_artwork($owner['studio_id'],(int)$sale['artwork_id'])['availability_status']==='sold', 'The finished commission is a sold work, ready to ship');
    check(commission_state($sale)['key']==='paid' && !db()->inTransaction(), 'Commission reads as paid in full and no transaction is left open');

    $_POST=['_csrf'=>'fixture','module_action'=>'commission-create','commission_title'=>'Bad','commission_price'=>'100','commission_deposit_percent'=>'150','commission_new_name'=>'X'];
    $before=(int)$pdo->query('SELECT COUNT(*) FROM artworks')->fetchColumn();
    handle_module_page($owner,'sales');
    check((int)$pdo->query('SELECT COUNT(*) FROM artworks')->fetchColumn()===$before, 'An impossible deposit is refused and nothing is created');
    echo "Commission jobs database checks passed.\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
