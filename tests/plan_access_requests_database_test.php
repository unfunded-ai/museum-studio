<?php
declare(strict_types=1);


if (($argv[1]??'')==='request') {
    require dirname(__DIR__).'/public/app/bootstrap.php';
    $payload=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $_SESSION['csrf_token']='local-fixture'; $_SESSION['flash']=[];
    $_SERVER['REQUEST_METHOD']=$payload['method']??'POST'; $_POST=['csrf_token'=>'local-fixture']+$payload['post']; $_GET=$payload['get']??[];
    register_shutdown_function(static function():void {echo "\nRESULT:".json_encode(['flashes'=>$_SESSION['flash']??[],'status'=>http_response_code()]);});
    switch($payload['handler']) {
        case 'record': handle_artwork_record($payload['owner'],(int)$payload['artwork']); break;
        case 'settings': handle_approved_settings($payload['owner']); break;
        case 'public': render_public_price(); break;
        default: handle_module_page($payload['owner'],$payload['handler']);
    }
    exit;
}

// Shared fixture: a retained local database with one artist, works and a sale. Only the surrounding application shell is omitted.
ob_start();
$root = dirname(__DIR__);
$configPath = $root.'/public/app/config.local.php';
if (is_file($configPath)) throw new RuntimeException('A clean checkout is required.');
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_plan_requests_'.bin2hex(random_bytes(6));
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $dbUser, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$fixture = ['installed'=>true,'app_key'=>bin2hex(random_bytes(32)),'database'=>['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$dbUser,'password'=>$password]];
file_put_contents($configPath, '<?php return '.var_export($fixture, true).';');
register_shutdown_function(static function() use ($configPath,$database): void {
    if (is_file($configPath) && (require $configPath)['database']['name'] === $database) rename($configPath, sys_get_temp_dir().'/'.$database.'.config.php');
});
require $root.'/public/app/bootstrap.php';
function render_app_start(mixed ...$args): void {}
function render_app_end(): void {}
function asset_url(string $path): string { return './'.$path; }
function decimal_display(mixed $value): string { return $value === null ? '' : (string)$value; }
function icon(string $name): string { return ''; }
function render_flashes(): void {}
function drawer_current_url(array $extra=[]): string { return './?'.http_build_query($extra); }

function plan_art(array $owner, array $extra=[]): int {
    $row=array_replace(['studio_id'=>$owner['studio_id'],'created_by_user_id'=>$owner['id'],'inventory_id'=>'LIMIT-'.bin2hex(random_bytes(5)), 'title'=>'Capacity fixture '.bin2hex(random_bytes(5)),'category'=>'Painting','year_created'=>2026,'medium_materials'=>'Oil','price_minor'=>0,'currency_code'=>'USD','record_status'=>'draft','availability_status'=>'available','catalogue_status'=>'active','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')],$extra);
    db()->prepare('INSERT INTO artworks ('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
    return (int)db()->lastInsertId();
}

function request_check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function plan_request(array $payload):array {
    $p=proc_open([PHP_BINARY,__FILE__,'request'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__));
    fwrite($pipes[0],json_encode($payload));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($p);
    if($exit!==0 || !str_contains($out,'RESULT:'))throw new RuntimeException('Request failed: '.$err.' '.$out);
    $result=json_decode(substr($out,strrpos($out,'RESULT:')+7),true,512,JSON_THROW_ON_ERROR);$result['body']=substr($out,0,strrpos($out,'RESULT:'));return $result;
}
create_initial_account(db(),['email'=>'requests@example.test','password'=>'Local-fixture-only-2026!','display_name'=>'Request Artist','studio_name'=>'Request Studio']);
$s=db()->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();$owner=['id'=>(int)$s['owner_user_id'],'studio_id'=>(int)$s['id'],'studio_role'=>'owner','currency_code'=>'USD'];$sid=$owner['studio_id'];
save_studio_setting(db(),$sid,'payment_provider','PayPal');save_studio_setting(db(),$sid,'payments_enabled',true);
for($i=0;$i<9;$i++)$real=plan_art($owner);
$archived=plan_art($owner,['catalogue_status'=>'archived']);$sold=plan_art($owner,['availability_status'=>'sold']);
db()->prepare("INSERT INTO sales(studio_id,artwork_id,sale_uuid,artwork_minor,shipping_minor,tax_minor,currency_code,status,created_at,updated_at) VALUES(?,?,?,10000,0,0,'USD','paid',NOW(),NOW())")->execute([$sid,$sold,uuid_v4()]);$sale=(int)db()->lastInsertId();
db()->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Collector','collector@example.test',NOW(),NOW())")->execute([$sid]);$contact=(int)db()->lastInsertId();$token=bin2hex(random_bytes(24));
db()->prepare("INSERT INTO private_prices(studio_id,artwork_id,contact_id,public_token,price_minor,shipping_minor,currency_code,status,created_at,updated_at) VALUES(?,?,?,?,10000,0,'USD','active',NOW(),NOW())")->execute([$sid,$real,$contact,$token]);$offer=(int)db()->lastInsertId();
echo "Request fixture ready. Local fixtures retained: $database\n";ob_end_flush();
