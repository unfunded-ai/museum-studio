<?php
declare(strict_types=1);

// Render the real Lookbook editor and collector sheet against a retained local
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
$database = 'studio_lookbook_render_'.bin2hex(random_bytes(6));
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
function lookbook_render_check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
create_initial_account(db(), ['email'=>'lookbook-render@example.test','password'=>'Local-fixture-only-2026!','display_name'=>'Lookbook Artist','studio_name'=>'Lookbook Studio']);
$studio = db()->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$owner = ['id'=>(int)$studio['owner_user_id'],'studio_id'=>(int)$studio['id'],'currency_code'=>'USD','studio_name'=>'Lookbook Studio'];
db()->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Named Collector','collector@example.test',NOW(),NOW()),(?,'No Email',NULL,NOW(),NOW())")->execute([$owner['studio_id'],$owner['studio_id']]);
$token = bin2hex(random_bytes(24));
db()->prepare("INSERT INTO lookbooks(studio_id,name,public_token,status,cover_enabled,cover_names,created_at,updated_at) VALUES(?,'Autumn & spring selection',?,'draft',1,'Lookbook Artist',NOW(),NOW())")->execute([$owner['studio_id'],$token]);
$book = (int)db()->lastInsertId();
$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='localhost';$_SERVER['SCRIPT_NAME']='/index.php';
$_GET=['id'=>$book,'tab'=>'share'];
ob_start();render_lookbooks_page($owner);$off=ob_get_clean();
lookbook_render_check(str_contains($off,'data-copy-link disabled') && str_contains($off,'data-copy-message disabled'), 'Off Lookbook disables both copy actions');
lookbook_render_check(str_contains($off,'data-lb-send data-live="0"') && (bool) preg_match('/id="lb-send"[^>]* disabled>/',$off), 'Off Lookbook cannot be sent (issue #710)');
lookbook_render_check(!str_contains($off,'mailto:') && !str_contains($off,'mail program') && !str_contains($off,'does not send email itself'), 'Send it has no mail-program link or note (issue #710)');
lookbook_render_check(str_contains($off,'name="return_tab" value="share"'), 'Sharing form retains Send it after saving');
$_POST=['lookbook_id'=>$book,'return_tab'=>'share'];
lookbook_render_check(str_contains(module_return_url('lookbooks'),'tab=share'), 'Real return handler selects Send it');
lookbook_render_check(str_contains($off,'id="lb-person"') && str_contains($off,'value="collector@example.test">Named Collector'), 'People chooser names the stored collector and email');
lookbook_render_check(str_contains($off,'value="" disabled>No Email'), 'People without an email cannot be selected as mail recipients');
db()->prepare("UPDATE lookbooks SET status='published' WHERE id=?")->execute([$book]);
ob_start();render_lookbooks_page($owner);$empty=ob_get_clean();
lookbook_render_check(str_contains($empty,'Add your own works before sending this lookbook.') && str_contains($empty,'data-copy-link disabled'), 'Legacy live empty Lookbook cannot be sent');
try {lookbook_require_collector_works($owner['studio_id'],$book);throw new RuntimeException('Empty selection was accepted');} catch (InvalidArgumentException $error) {lookbook_render_check($error->getMessage()==='Add your own works before sending this lookbook.', 'Publishing an empty selection is refused with the owner-approved message');}
foreach (['Own draft'=>0,'Supplied sample'=>1] as $title=>$sample) {
    db()->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,is_sample,created_at,updated_at) VALUES(?,?,?,?,'Painting',2026,'Oil',10000,'USD','draft',?,NOW(),NOW())")->execute([$owner['studio_id'],$owner['id'],'BOOK-'.$sample,$title,$sample]);
    db()->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,?,NOW())')->execute([$book,(int)db()->lastInsertId(),$sample]);
}
lookbook_require_collector_works($owner['studio_id'],$book);
$selection=lookbook_selected_works($owner['studio_id'],$book);
lookbook_render_check(count($selection)===2 && array_column(lookbook_collector_works($selection),'title')===['Own draft'], 'Shared selection keeps genuine drafts and excludes samples');
lookbook_render_check(lookbook_selected_works($owner['studio_id']+999,$book)===[], 'Another Studio cannot read the selection');
ob_start();render_lookbooks_page($owner);$live=ob_get_clean();
lookbook_render_check(str_contains($live,'data-lb-send data-live="1"') && (bool) preg_match('/id="lb-send"[^>]*>Send<\/button>/',$live) && !preg_match('/id="lb-send"[^>]* disabled/',$live) && !str_contains($live,'data-copy-link disabled'), 'Saved live state enables sharing and Send');
$_GET=['token'=>$token,'studio_id'=>$owner['studio_id']];
ob_start();render_public_lookbook();$public=ob_get_clean();
lookbook_render_check(str_contains($public,'<h1 class="lookbook-cover-title">Autumn &amp; spring selection</h1>'), 'Collector cover renders escaped Lookbook title');
lookbook_render_check(str_contains($public,'Own draft') && !str_contains($public,'Supplied sample'), 'Actual anonymous Lookbook shows own draft and no sample');
$_GET['print']=1;
ob_start();render_public_lookbook();$print=ob_get_clean();
lookbook_render_check(str_contains($print,'<h1 class="lookbook-cover-title">Autumn &amp; spring selection</h1>'), 'Print/PDF uses the same cover title');
echo "Lookbook renders passed. Local fixtures retained: $database\n";
ob_end_flush();
