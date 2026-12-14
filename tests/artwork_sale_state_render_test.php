<?php
declare(strict_types=1);

// Render the real artwork editor and collector sheet against a retained local
// database. Only the surrounding application shell is omitted.
ob_start();
$root = dirname(__DIR__);
$configPath = $root.'/public/app/config.local.php';
if (is_file($configPath)) throw new RuntimeException('A clean checkout is required.');
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_sale_render_'.bin2hex(random_bytes(6));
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
function sale_render_check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
create_initial_account(db(), ['email'=>'sale-render@example.test','password'=>'Local-fixture-only-2026!','display_name'=>'Render Artist','studio_name'=>'Render Studio']);
$studio = db()->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$owner = ['id'=>(int)$studio['owner_user_id'],'studio_id'=>(int)$studio['id'],'currency_code'=>'USD'];
db()->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,public_site_visible,is_sample,created_at,updated_at) VALUES(?,?,'RENDER-SOLD','Sold test work','Painting',2026,'Oil',10000,'USD','published','sold',1,0,NOW(),NOW())")->execute([$owner['studio_id'],$owner['id']]);
$art = (int)db()->lastInsertId();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['tab'=>'facts'];
ob_start(); render_artwork_record($owner, $art); $html = ob_get_clean();
sale_render_check(str_contains($html, '<i></i>Sold</span>'), 'Sold replaces the publication badge in the actual editor');
foreach (['Published on your site','If this sells, you keep','Offer someone a price','I sold it myself'] as $label) sale_render_check(!str_contains($html, $label), 'Sold editor omits '.$label);
sale_render_check(str_contains($html, 'Open the sale') && str_contains($html, 'Print paperwork') && str_contains($html, 'record-tabs'), 'Sold editor retains sale actions, paperwork and editing tabs');
db()->prepare("UPDATE artworks SET record_status='draft',availability_status='reserved' WHERE id=?")->execute([$art]);
ob_start(); render_artwork_record($owner, $art); $held = ob_get_clean();
sale_render_check(str_contains($held, '<i></i>Being held</span>'), 'A held draft has a Being held badge');
db()->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Fixture collector','collector@example.test',NOW(),NOW())")->execute([$owner['studio_id']]);
$collector = (int)db()->lastInsertId();
$token = bin2hex(random_bytes(24));
db()->prepare("INSERT INTO private_prices(studio_id,artwork_id,contact_id,public_token,price_minor,shipping_minor,currency_code,status,created_at,updated_at) VALUES(?,?,?,?,10000,0,'USD','active',NOW(),NOW())")->execute([$owner['studio_id'],$art,$collector,$token]);
db()->prepare("UPDATE artworks SET availability_status='sold' WHERE id=?")->execute([$art]);
$_GET = ['token'=>$token,'step'=>'confirm'];
ob_start(); render_public_price(); $sheet = ob_get_clean();
sale_render_check(str_contains($sheet, 'This offer no longer stands.') && !str_contains($sheet, 'Yes, I accept this price'), 'An old open offer for a sold work no longer invites acceptance');
echo "Sale-state renders passed. Local fixtures retained: $database\n";
ob_end_flush();
