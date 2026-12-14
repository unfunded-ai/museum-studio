<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
const APP_VERSION='shipping-pricing-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/record.php';
require dirname(__DIR__).'/public/app/modules.php';
require dirname(__DIR__).'/public/app/studio_time.php';
function db(): PDO { return $GLOBALS['shipping_test_pdo']; }
function verify_csrf(): void { if(($_POST['_csrf']??'')!=='test-token')throw new InvalidArgumentException('CSRF rejected'); }
function flash(string $type,string $message): void { $GLOBALS['shipping_test_flashes'][]=[$type,$message]; }
function redirect(string $url): void { $GLOBALS['shipping_test_redirect']=$url; }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function audit_event(mixed ...$args): void {}
function notify_sale_recorded(mixed ...$args): void {}
function studio_setting(int $id,string $key,mixed $default=null): mixed { return $default; }
function h(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function shipping_db_assert(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3306);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';$password=getenv('STUDIO_TEST_DB_PASSWORD');if($password===false)$password='root';
$name='studio_shipping_test_'.bin2hex(random_bytes(6));
if(!preg_match('/^studio_shipping_test_[a-f0-9]{12}$/',$name))throw new RuntimeException('Unsafe test database name');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $GLOBALS['shipping_test_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",$user,$password,$options);
    $pdo=db();migrate($pdo);migrate($pdo);
    shipping_db_assert((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0017_subscriber_shipping_pricing'")->fetchColumn()===1,'Migration replay safety');
    create_initial_account($pdo,['email'=>'shipping-one@example.test','password'=>'test-password','display_name'=>'Artist One','studio_name'=>'Shipping Test One']);
    create_initial_account($pdo,['email'=>'shipping-two@example.test','password'=>'test-password','display_name'=>'Artist Two','studio_name'=>'Shipping Test Two']);
    $studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    $owner=['id'=>(int)$studios[0]['owner_user_id'],'studio_id'=>(int)$studios[0]['id']];$other=['id'=>(int)$studios[1]['owner_user_id'],'studio_id'=>(int)$studios[1]['id']];
    $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,shipping_cost_minor,currency_code,created_at,updated_at) VALUES(?,?,'SHIP-1','Shipping fixture','Painting',2026,'Oil',100000,7300,'USD',NOW(),NOW())")->execute([$owner['studio_id'],$owner['id']]);
    $id=(int)$pdo->lastInsertId();$initial=get_artwork($owner['studio_id'],$id);
    // Private prices require a published work; preserve that production prerequisite.
    $pdo->prepare("UPDATE artworks SET record_status='published' WHERE id=?")->execute([$id]);
    shipping_db_assert($initial['shipping_price_mode']==='studio'&&$initial['shipping_charge_minor']===null,'No invented charge on existing/new work');
    $_SERVER['REQUEST_METHOD']='POST';
    $post=['_csrf'=>'test-token','record_section'=>'price','return_tab'=>'price','price'=>'1000','shipping_cost'=>'73','shipping_price_mode'=>'included','shipping_terms_note'=>'Within my own delivery area','availability_status'=>'available'];
    $_POST=$post;handle_artwork_record($owner,$id);$saved=get_artwork($owner['studio_id'],$id);
    shipping_db_assert($saved['shipping_price_mode']==='included'&&(int)$saved['price_minor']===100000&&(int)$saved['shipping_cost_minor']===7300,'Included save must not alter asking/private prices');
    $_POST=array_replace($post,['shipping_price_mode'=>'separate','shipping_charge'=>'125']);handle_artwork_record($owner,$id);
    $saved=get_artwork($owner['studio_id'],$id);shipping_db_assert((int)$saved['shipping_charge_minor']===12500,'Separate amount persisted by real handler');
    $_POST=array_replace($post,['shipping_price_mode'=>'separate','shipping_charge'=>'-10']);handle_artwork_record($owner,$id);
    shipping_db_assert((int)get_artwork($owner['studio_id'],$id)['shipping_charge_minor']===12500,'Invalid post must not partially save');
    $_POST=$post;handle_artwork_record($other,$id);shipping_db_assert(get_artwork($owner['studio_id'],$id)['shipping_price_mode']==='separate','Cross-tenant write blocked');
    $pdo->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Collector','collector@example.test',NOW(),NOW())")->execute([$owner['studio_id']]);$contact=(int)$pdo->lastInsertId();
    $_POST=['_csrf'=>'test-token','artwork_id'=>$id,'contact_id'=>$contact,'pricing_mode'=>'list','shipping_amount'=>''];handle_module_page($owner,'private-prices');
    $offer=$pdo->query('SELECT * FROM private_prices ORDER BY id DESC LIMIT 1')->fetch();shipping_db_assert($offer!==false&&(int)$offer['shipping_minor']===12500&&$offer['shipping_terms_note']==='Within my own delivery area','Offer freezes chosen buyer shipping and public note');
    $_POST=$post;handle_artwork_record($owner,$id);
    shipping_db_assert((int)$pdo->query('SELECT shipping_minor FROM private_prices LIMIT 1')->fetchColumn()===12500,'Artwork edit must not rewrite existing offer');
    $_POST=['_csrf'=>'test-token','artwork_id'=>$id,'contact_id'=>$contact,'payment_status'=>'paid','shipping_amount'=>'','sold_on'=>gmdate('Y-m-d')];handle_module_page($owner,'sales');
    $sale=$pdo->query('SELECT * FROM sales ORDER BY id DESC LIMIT 1')->fetch();shipping_db_assert($sale!==false&&(int)$sale['shipping_minor']===0&&(int)$sale['shipping_cost_minor']===7300&&$sale['shipping_price_mode']==='included','Included sale does not charge private shipping estimate twice');
    $before=$sale;$_POST=array_replace($post,['shipping_price_mode'=>'separate','shipping_charge'=>'999']);handle_artwork_record($owner,$id);
    shipping_db_assert($pdo->query('SELECT * FROM sales ORDER BY id DESC LIMIT 1')->fetch()===$before,'Existing sale snapshot stays unchanged');
    $revision=(int)$pdo->query('SELECT id FROM artwork_revisions ORDER BY id DESC LIMIT 1')->fetchColumn();record_restore_revision($owner,$id,$revision);
    shipping_db_assert(get_artwork($owner['studio_id'],$id)['shipping_price_mode']==='included','Restore includes original shipping choice');
    migrate($pdo);shipping_db_assert($pdo->query('SELECT * FROM sales ORDER BY id DESC LIMIT 1')->fetch()===$before,'Migration replay preserves sale agreements');
    echo "Shipping pricing database handlers, snapshots, tenant isolation and migration replay passed.\n";
}finally{$GLOBALS['shipping_test_pdo']=null;$server->exec("DROP DATABASE `$name`");}
