<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/public_gallery.php';
function db():PDO {return $GLOBALS['orderTestDb'];}
function same(array $actual,array $expected,string $label):void {if($actual!==$expected)throw new RuntimeException($label.': got '.json_encode($actual).', expected '.json_encode($expected));echo "PASS: $label\n";}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$GLOBALS['orderTestDb']=$pdo;
$pdo->exec("CREATE TABLE artworks(id INTEGER PRIMARY KEY,studio_id INTEGER,inventory_id TEXT,title TEXT,category TEXT,year_created INTEGER,height REAL,width REAL,depth REAL,dimension_unit TEXT,medium_materials TEXT,price_minor INTEGER,shipping_cost_minor INTEGER,currency_code TEXT,record_status TEXT,availability_status TEXT,public_site_visible INTEGER,sort_order INTEGER,created_at TEXT,catalogue_status TEXT,is_sample INTEGER NOT NULL DEFAULT 0,deleted_at TEXT NULL)");
$pdo->exec("CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,sort_order INTEGER,is_public INTEGER)");
$insert=$pdo->prepare("INSERT INTO artworks(id,studio_id,inventory_id,title,category,year_created,height,width,depth,dimension_unit,medium_materials,price_minor,shipping_cost_minor,currency_code,record_status,availability_status,public_site_visible,sort_order,created_at,catalogue_status) VALUES(?,?,?,'Sample','Sculpture',2026,30,12,8,'in','Mixed media',420000,0,'USD',?,?,?,?,'2026-01-01','active')");
foreach([[1,1,'published','sold',1,1],[2,1,'published','available',1,2],[3,1,'published','reserved',1,3],[4,1,'published','available',1,4],[5,1,'draft','available',1,5],[6,1,'published','available',0,6],[7,2,'published','available',1,1]] as [$id,$studio,$state,$availability,$visible,$order])$insert->execute([$id,$studio,'TEST-'.$id,$state,$availability,$visible,$order]);
same(array_column(list_artworks(1),'id'),[1,2,3,4,5,6],'Saved catalogue order');
same(array_column(public_artworks(1),'id'),[1,2,3,4],'Public order preserves mixed availability and excludes private works');
$pdo->exec("UPDATE artworks SET sort_order=CASE id WHEN 4 THEN 1 WHEN 1 THEN 2 WHEN 3 THEN 3 WHEN 2 THEN 4 ELSE sort_order END WHERE studio_id=1");
same(array_column(public_artworks(1),'id'),[4,1,3,2],'Rearranged public works follow the saved sequence');
$pdo->exec("UPDATE artworks SET sort_order=0 WHERE studio_id=1");
same(array_column(public_artworks(1),'id'),[4,3,2,1],'Unarranged works use the same newest-first tie break as Your works');
same(array_column(public_artworks(2),'id'),[7],'Other studio stays isolated');
