<?php
declare(strict_types=1);

// A fresh, local-only database and real front controller. No authenticated
// user, provider calls, production data, or deployment-list changes.
define('STUDIO_OPS', true);
const APP_VERSION = 'public-price-confirmation-test';
require dirname(__DIR__) . '/public/app/schema.php';
$root = dirname(__DIR__);
$configPath = $root . '/public/app/config.local.php';
if (is_file($configPath)) throw new RuntimeException('Use a clean checkout without a local application config.');
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_offer_test_' . bin2hex(random_bytes(6));
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
migrate($pdo);
create_initial_account($pdo, ['email'=>'offer-fixture@example.test', 'password'=>'Local-fixture-only-2026!', 'display_name'=>'Offer Artist', 'studio_name'=>'Offer Studio']);
$studio = $pdo->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$sid = (int)$studio['id'];
$uid = (int)$studio['owner_user_id'];
$pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,catalogue_status,is_sample,created_at,updated_at) VALUES(?,?,'OFFER-TEST','Collector confirmation','Painting',2026,'Oil',210000,'USD','draft','available','active',0,NOW(),NOW())")->execute([$sid,$uid]);
$art = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Test Collector','collector@example.test',NOW(),NOW())")->execute([$sid]);
$contact = (int)$pdo->lastInsertId();
$token = bin2hex(random_bytes(24));
$pdo->prepare("INSERT INTO private_prices(studio_id,artwork_id,contact_id,public_token,price_minor,shipping_minor,currency_code,status,created_at,updated_at) VALUES(?,?,?, ?,210000,15000,'USD','active',NOW(),NOW())")->execute([$sid,$art,$contact,$token]);
$offer = (int)$pdo->lastInsertId();
$config = ['installed'=>true, 'app_key'=>bin2hex(random_bytes(32)), 'database'=>['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$user,'password'=>$password]];
file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export($config,true) . ";\n");
$webPort = random_int(26001,30000);
$log = tempnam(sys_get_temp_dir(),'offer-http-');
$process = proc_open([PHP_BINARY,'-S','127.0.0.1:'.$webPort,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,$root);
if (!is_resource($process)) throw new RuntimeException('PHP server could not start.');
$cookie = '';
$url = 'http://127.0.0.1:'.$webPort.'/studio/?page=public-price&token='.$token.'&step=confirm';
$request = static function(string $method, array $form=[]) use ($url,&$cookie): array {
    $headers = ['Connection: close'];
    if ($cookie !== '') $headers[] = 'Cookie: '.$cookie;
    if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $context = stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$method==='POST'?http_build_query($form):'','ignore_errors'=>true,'follow_location'=>0,'timeout'=>30]]);
    $body = @file_get_contents($url,false,$context);
    $response = $http_response_header ?? [];
    foreach ($response as $header) if (preg_match('/^Set-Cookie:\s*studio_ops_session=([^;]+)/i',$header,$m)) $cookie='studio_ops_session='.$m[1];
    preg_match('/\s(\d{3})\s/',$response[0]??'',$status);
    return [(int)($status[1]??0),(string)$body];
};
$check = static function(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; };
$state = static fn() => $pdo->query('SELECT status,accepted_at,viewed_at FROM private_prices WHERE id='.$offer)->fetch();
try {
    for ($i=0;$i<50;$i++) { $socket=@fsockopen('127.0.0.1',$webPort,$eno,$estr,0.1); if ($socket) {fclose($socket);break;} usleep(100000); }
    foreach ([[],['csrf_token'=>'wrong'],['csrf_token'=>['wrong']]] as $invalid) {
        [$code,$body]=$request('POST',['offer_action'=>'accept']+$invalid);
        $check($code===419 && str_contains($body,'This form expired.'),'Missing, invalid or malformed token gets a plain refusal');
        $row=$state();
        $check($row['status']==='active' && $row['accepted_at']===null && $row['viewed_at']===null,'Rejected request changes no offer state');
    }
    [$code,$body]=$request('GET');
    $check($code===200 && str_contains($body,'Yes, I accept this price') && preg_match('/name="csrf_token" value="([^"]+)"/',$body,$m)===1,'Anonymous confirmation renders its session token');
    $csrf=$m[1];
    $originalCookie=$cookie;
    $cookie='';
    [$code]=$request('POST',['offer_action'=>'accept','csrf_token'=>$csrf]);
    $check($code===419 && $state()['status']==='active','A token from another session cannot accept');
    $cookie=$originalCookie;
    [$code,$body]=$request('POST',['offer_action'=>'accept','csrf_token'=>$csrf]);
    $check($code===200 && $state()['status']==='accepted','Anonymous valid confirmation accepts the offer');
    $acceptedAt=$state()['accepted_at'];
    $cookie='';
    [$code,$body]=$request('GET');
    $check($code===200 && str_contains($body,'This offer was accepted on ') && !str_contains($body,'Yes, I accept this price'),'Reopening the confirm link in a fresh session shows the dated accepted sheet');
    $cookie=$originalCookie;
    [$code,$body]=$request('POST',['offer_action'=>'accept','csrf_token'=>$csrf]);
    $check($code===200 && $state()['accepted_at']===$acceptedAt,'Repeated confirmation preserves the original acceptance');
    $check($pdo->query('SELECT availability_status FROM artworks WHERE id='.$art)->fetchColumn()==='reserved','Accepted work is reserved');
    $check((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn()===0,'Acceptance does not create a sale or charge');
    echo "Public price HTTP confirmation passed. Local fixture retained: $database\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    // Preserve fixture records; remove only this test's generated config.
    if (is_file($configPath) && (require $configPath)['database']['name']===$database) rename($configPath,sys_get_temp_dir().'/'.$database.'.config.php');
}
