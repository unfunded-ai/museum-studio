<?php
declare(strict_types=1);

// Owner decision, 15 October 2026: a work out on rental stays for sale by
// inquiry only. Online checkout is refused while it is out, and comes back on
// its own when the return is recorded. Real rental handler, real checkout
// eligibility, against a disposable local database.
define('STUDIO_OPS', true);
const APP_VERSION = 'studio-rentals-checkout-test';
require dirname(__DIR__).'/public/app/payment_providers/provider.php';
require dirname(__DIR__).'/public/app/payment_department.php';
require dirname(__DIR__).'/public/app/payment_checkout.php';
require_once dirname(__DIR__).'/public/app/schema.php';
require_once dirname(__DIR__).'/public/app/artworks.php';
require_once dirname(__DIR__).'/public/app/modules.php';
require_once dirname(__DIR__).'/public/app/studio_time.php';
require_once dirname(__DIR__).'/public/app/studio_rentals.php';
final class RentalCheckoutRedirected extends Exception {}
if (!function_exists('db')) { function db(): PDO { return $GLOBALS['rental_checkout_pdo']; } }
if (!function_exists('verify_csrf')) { function verify_csrf(): void {} }
if (!function_exists('flash')) { function flash(string $type,string $message): void { $GLOBALS['flashes'][]=[$type,$message]; } }
if (!function_exists('redirect')) { function redirect(string $url): void { throw new RentalCheckoutRedirected($url); } }
if (!function_exists('url')) { function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); } }
if (!function_exists('audit_event')) { function audit_event(mixed ...$args): void {} }
if (!function_exists('studio_setting')) { function studio_setting(int $id,string $key,mixed $default=null): mixed { return $GLOBALS['settings'][$id][$key] ?? $default; } }
if (!function_exists('save_studio_setting')) { function save_studio_setting(PDO $pdo,int $id,string $key,mixed $value): void { $GLOBALS['settings'][$id][$key]=$value; } }
if (!function_exists('h')) { function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); } }
function rental_checkout_check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message.' '.json_encode(array_slice($GLOBALS['flashes']??[],-2))); echo "PASS: $message\n"; }
function rental_checkout_post(array $user,array $fields): void
{
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=$fields;
    try { handle_studio_rental_page($user); } catch (RentalCheckoutRedirected) {}
}

final class RentalCheckoutStore implements PaymentDepartmentStore
{
    public function __construct(private array $preference, private array $connection) {}
    public function loadPreference(int $studioId): ?array { return $this->preference; }
    public function loadConnections(int $studioId,string $environment): array { return $environment==='live'?['paypal'=>$this->connection]:[]; }
    public function savePreference(array $preference,int $expectedVersion): void {}
    public function appendEvent(array $event): void {}
}

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",getenv('STUDIO_TEST_DB_USER')?:'root',getenv('STUDIO_TEST_DB_PASSWORD')?:'root',$options);
$database='studio_rental_checkout_'.bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['rental_checkout_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",getenv('STUDIO_TEST_DB_USER')?:'root',getenv('STUDIO_TEST_DB_PASSWORD')?:'root',$options);
    $pdo=db(); migrate($pdo);
    create_initial_account($pdo,['email'=>'rental-checkout@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist','studio_name'=>'Rental Checkout']);
    $studio=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id LIMIT 1')->fetch();
    $sid=(int)$studio['id'];
    $owner=['id'=>(int)$studio['owner_user_id'],'studio_id'=>$sid,'currency_code'=>'USD','studio_name'=>'Rental Checkout'];
    $now=gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,availability_status,catalogue_status,record_status,public_site_visible,purchase_mode,shipping_price_mode,created_at,updated_at) VALUES (?,?,'SO-000012','Ivory Hour','Painting',2025,'Acrylic on canvas',48,36,'in',1200000,'USD','available','active','published',1,'site','included',?,?)")
        ->execute([$sid,$owner['id'],$now,$now]);
    $artworkId=(int)$pdo->lastInsertId();
    $artwork=static fn (): array => $pdo->query('SELECT * FROM artworks WHERE id='.$artworkId)->fetch();

    // A studio whose website checkout works in PayPal test mode.
    $checkNow=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $preference=['studio_id'=>$sid,'selected_provider'=>'paypal','environment'=>'live','active_connection_id'=>21,'checkout_enabled'=>true,'currency_code'=>'USD'];
    $connection=['id'=>21,'studio_id'=>$sid,'provider'=>'paypal','environment'=>'live','capabilities'=>['production_authorized'=>true],'lifecycle_state'=>'enabled','restriction_code'=>null,'evidence_expires_at'=>$checkNow->modify('+1 day')->format('Y-m-d H:i:s'),'evidence_hash'=>str_repeat('a',64)];
    $taxReady=['ready'=>true,'reason_code'=>'ready','seller_state'=>'CA','verified_at'=>$checkNow->format('Y-m-d H:i:s'),'source_version'=>'2026-Q3'];
    $GLOBALS['settings'][$sid][payment_provider_choice_setting_key()]=true;
    putenv('STUDIO_PAYMENT_PUBLIC_CHECKOUT_ENABLED=1');
    $buyable=static fn (): bool => payment_checkout_public_is_enabled(new RentalCheckoutStore($preference,$connection),$sid,$artwork(),false,$checkNow,$taxReady);
    $refusal=static function () use ($artwork,$preference,$connection,$checkNow,$taxReady): string {
        try { payment_checkout_quote($artwork(),$preference+['environment'=>'live'],$connection,false,$checkNow,$taxReady); return ''; }
        catch (InvalidArgumentException $error) { return $error->getMessage(); }
    };
    rental_checkout_check($buyable() && $refusal()==='', 'Before the rental the work can be bought online');

    $today=studio_today($sid);
    rental_checkout_post($owner,['rental_action'=>'save','rental_new_name'=>'Test Productions','rental_works'=>[$artworkId],'rental_start_on'=>$today,
        'rental_end_on'=>(new DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d'),'rental_fee'=>'1000','rental_fee_basis'=>'whole','rental_upfront_percent'=>'50','rental_rest_due'=>'return']);
    $rentalId=(int)$pdo->query("SELECT id FROM studio_rentals WHERE studio_id=$sid ORDER BY id DESC LIMIT 1")->fetchColumn();
    rental_checkout_check($rentalId>0 && $buyable(), 'An agreed rental that has not gone out leaves the work for sale');

    rental_checkout_post($owner,['rental_action'=>'out','rental_id'=>$rentalId,'condition_out'=>[$artworkId=>'Excellent.']]);
    rental_checkout_check((string)$pdo->query("SELECT status FROM studio_rentals WHERE id=$rentalId")->fetchColumn()==='out', 'The work goes out on rental');
    rental_checkout_check(!$buyable(), 'While it is out, the website does not offer online checkout, so it shows Inquire about this work');
    rental_checkout_check($refusal()==='This artwork is on loan until it returns. Ask the artist about it instead.', 'A direct checkout attempt is refused while it is out');
    rental_checkout_check((string)$artwork()['availability_status']==='available', 'The rental never changes the work\'s For sale status');

    rental_checkout_post($owner,['rental_action'=>'return','rental_id'=>$rentalId,'condition_back'=>[$artworkId=>'Same as it left.'],'return_kind'=>'studio']);
    rental_checkout_check((string)$pdo->query("SELECT status FROM studio_rentals WHERE id=$rentalId")->fetchColumn()==='returned', 'The return is recorded');
    rental_checkout_check($buyable() && $refusal()==='', 'After the return the work can be bought online again');
    rental_checkout_check((string)$artwork()['availability_status']==='available', 'After the return the work is still For sale');
    echo "Rentals checkout test passed.\n";
} finally {
    putenv('STUDIO_PAYMENT_PUBLIC_CHECKOUT_ENABLED');
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
