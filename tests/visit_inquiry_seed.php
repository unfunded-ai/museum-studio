<?php
declare(strict_types=1);
// Isolated real-application fixture; never points at a subscriber database.
define('STUDIO_OPS', true);
const APP_VERSION = 'visit-inquiry-test';
require dirname(__DIR__) . '/public/app/schema.php';
require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/payment_checkout.php';
require dirname(__DIR__) . '/public/app/payment_store.php';
require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
$root = dirname(__DIR__);
$metadata = __DIR__ . '/.visit-runtime.json';
$configPath = $root . '/public/app/config.local.php';
$action = $argv[1] ?? 'seed';
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
if ($action !== 'seed') {
    $data = json_decode((string) file_get_contents($metadata), true, 512, JSON_THROW_ON_ERROR);
    $database = $data['database'];
    if (!preg_match('/^studio_visit_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Unsafe fixture database');
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
    if ($action === 'inspect') {
        echo json_encode(['inquiries'=>$pdo->query('SELECT studio_id,artwork_id,name,email,message FROM gallery_inquiries ORDER BY id')->fetchAll(), 'contacts'=>$pdo->query('SELECT studio_id,name,email FROM contacts ORDER BY id')->fetchAll(), 'interests'=>$pdo->query('SELECT studio_id,artwork_id,contact_id FROM artwork_interests')->fetchAll(), 'emails'=>$pdo->query('SELECT to_address,status,reference FROM email_log ORDER BY id')->fetchAll(), 'wall_count'=>(int)$pdo->query('SELECT COUNT(*) FROM artwork_wall_views')->fetchColumn()], JSON_THROW_ON_ERROR);
    } elseif ($action === 'cleanup') {
        $config = require $configPath;
        if (($config['database']['name'] ?? '') !== $database) throw new RuntimeException('Fixture config changed; refusing cleanup');
        $pdo = null;
        $server->exec("DROP DATABASE `$database`");
        unlink($configPath);
        unlink($metadata);
    } else throw new RuntimeException('Unknown fixture command');
    exit;
}
if (is_file($configPath) || is_file($metadata)) throw new RuntimeException('Existing config/fixture must not be overwritten');
$database = 'studio_visit_test_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
if (!function_exists('studio_setting')) {
    function studio_setting(int $studioId, string $key, mixed $default = ''): mixed
    {
        global $pdo;
        if (!$pdo instanceof PDO) return $default;
        $query = $pdo->prepare('SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key=? LIMIT 1');
        $query->execute([$studioId, $key]);
        $value = $query->fetchColumn();
        if ($value === false) return $default;
        try {
            return json_decode((string)$value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $value;
        }
    }
}
migrate($pdo);
foreach ([1,2] as $number) create_initial_account($pdo,['email'=>"visits-owner-$number@example.test",'password'=>'Visit-fixture-only-2026!','display_name'=>"Visit Artist $number",'studio_name'=>"Visit Studio $number"]);
$studios = $pdo->query('SELECT * FROM studios ORDER BY id')->fetchAll();
$ids = [];
foreach ($studios as $index=>$studio) {
    $sid = (int)$studio['id']; $uid = (int)$studio['owner_user_id'];
    $setting = $pdo->prepare('INSERT INTO studio_settings(studio_id,setting_key,setting_value,updated_at) VALUES(?,?,?,NOW())');
    foreach (['sample_data_enabled'=>false, 'email_inquiry'=>true, 'payment_connected'=>$index===1, 'payments_enabled'=>$index===1, payment_provider_choice_setting_key()=>$index===1, 'studio_address'=>'PRIVATE ADDRESS NEVER PUBLISHED'] as $key=>$value) $setting->execute([$sid,$key,json_encode($value)]);
    $insert = $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,shipping_price_mode,height,width,created_at,updated_at) VALUES(?,?,?,?,'Painting',2026,'Oil',267000,'USD',?,'available','active',1,'included',24,36,NOW(),NOW())");
    $insert->execute([$sid,$uid,'VISIT-'.$index,'Quiet <Light> & Blue','published']); $ids[]=(int)$pdo->lastInsertId();
    $insert->execute([$sid,$uid,'DRAFT-'.$index,'Private draft','draft']);
    if ($index === 1) {
        $now = gmdate('Y-m-d H:i:s');
        $nowMoment = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Checkout requires a verified Business & tax location. Establish it
        // before the payment preference so the enabled checkout below is the
        // last word on this studio.
        $taxAddress = studio_tax_normalize_address_input([
            'legal_name'=>"Visit Studio $index LLC",
            'address_line1'=>'123 Main Street',
            'address_line2'=>'Suite 4',
            'city'=>'Los Angeles',
            'state_code'=>'CA',
            'postal_code'=>'90012',
            'country_code'=>'US',
        ]);
        // Written directly rather than through studio_tax_save_profile(),
        // which records an activity event and would drag the web bootstrap
        // into this command-line fixture. The row still uses the real
        // normaliser and fingerprint so it matches what the app would store.
        $pdo->prepare('INSERT INTO studio_tax_profiles(studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,address_fingerprint,verification_state,verified_at,verified_source,verified_source_version,created_at,updated_at)
            VALUES(:studio,:legal_name,:line1,:line2,:city,:state,:postal,:country,:fingerprint,\'verified\',:verified,\'visit-fixture\',\'2026-Q3\',:created,:updated)')
            ->execute([
                'studio'=>$sid,
                'legal_name'=>$taxAddress['legal_name'],
                'line1'=>$taxAddress['address_line1'],
                'line2'=>$taxAddress['address_line2'],
                'city'=>$taxAddress['city'],
                'state'=>$taxAddress['state_code'],
                'postal'=>$taxAddress['postal_code'],
                'country'=>$taxAddress['country_code'],
                'fingerprint'=>studio_tax_address_fingerprint($taxAddress),
                'verified'=>$now,
                'created'=>$now,
                'updated'=>$now,
            ]);
        $paymentStore = new PdoPaymentDepartmentStore($pdo);
        $paymentStore->initializePreference($sid, 'USD', 'stripe', $now);
        $connection = $paymentStore->initializeLegacyConnection($sid, 'stripe', 'test', 'enabled', 'acct_VISIT_FIXTURE', $now);
        if (!is_array($connection)) throw new RuntimeException('Visit fixture checkout connection was not created.');
        $connectionId = (int) $connection['id'];
        $pdo->prepare('UPDATE payment_connections SET evidence_hash=:hash,evidence_expires_at=:expires WHERE id=:id')->execute([
            'hash'=>str_repeat('a',64),
            'expires'=>gmdate('Y-m-d H:i:s', time()+3600),
            'id'=>$connectionId,
        ]);
        $pdo->prepare('UPDATE studio_payment_preferences SET active_connection_id=:connection,checkout_enabled=1 WHERE studio_id=:studio')->execute([
            'connection'=>$connectionId,
            'studio'=>$sid,
        ]);
        $checkoutArtwork = $pdo->query('SELECT * FROM artworks WHERE id='.(int)$ids[$index])->fetch(PDO::FETCH_ASSOC);
        $taxReadiness = studio_tax_readiness($pdo, $sid, $nowMoment);
        $checkoutEligible = is_array($checkoutArtwork)
            && payment_checkout_public_is_enabled($paymentStore,$sid,$checkoutArtwork,false,$nowMoment,$taxReadiness);
        if (!$checkoutEligible) {
            throw new RuntimeException('Visit fixture authoritative checkout variant is not eligible: '.json_encode([
                'choice'=>studio_setting($sid,payment_provider_choice_setting_key(),false),
                'environment'=>payment_environment_for_studio($sid),
                'tax'=>$taxReadiness,
                'preference'=>$paymentStore->loadPreference($sid),
                'connections'=>$paymentStore->loadConnections($sid,payment_environment_for_studio($sid)),
                'artwork'=>$checkoutArtwork,
            ], JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        }
    }
}
$token = str_repeat('a',48);
$pdo->prepare("INSERT INTO artwork_wall_views(studio_id,primary_artwork_id,public_token,room_image_path,room_image_mime,room_image_name,saved_at,created_at,updated_at) VALUES(?,?,?,'storage/retained-room.png','image/png','Retained room',NOW(),NOW(),NOW())")->execute([$studios[0]['id'],$ids[0],str_repeat('b',48)]);
$pdo->prepare("INSERT INTO lookbooks(studio_id,name,public_token,status,created_at,updated_at) VALUES(?,'Visit fixture lookbook',?,'published',NOW(),NOW())")->execute([$studios[0]['id'],$token]);
$bookId=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,0,NOW())')->execute([$bookId,$ids[0]]);
$config=['installed'=>true,'app_key'=>bin2hex(random_bytes(32)),'database'=>['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$user,'password'=>$password]];
file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn ".var_export($config,true).";\n");
file_put_contents($metadata,json_encode(['database'=>$database,'studios'=>$studios,'ids'=>$ids,'lookbook'=>$token,'lookbook_id'=>$bookId],JSON_THROW_ON_ERROR));
echo "Isolated visit inquiry fixture created. Mail provider deliberately unconfigured.\n";
