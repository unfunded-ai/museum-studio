<?php
declare(strict_types=1);
// Owner rule 24 Oct 2026: a newly added work appears FIRST in Your works, in Arrange works
// and on the public Work page. The artist's saved arrangement of the other works never changes.
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/public_gallery.php';
function db():PDO {return $GLOBALS['newFirstDb'];}
function same(array $actual,array $expected,string $label):void {if($actual!==$expected)throw new RuntimeException($label.': got '.json_encode($actual).', expected '.json_encode($expected));echo "PASS: $label\n";}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$GLOBALS['newFirstDb']=$pdo;
$pdo->exec("CREATE TABLE artworks(id INTEGER PRIMARY KEY,studio_id INTEGER,inventory_id TEXT,title TEXT,category TEXT,year_created INTEGER,height REAL,width REAL,depth REAL,dimension_unit TEXT,medium_materials TEXT,price_minor INTEGER,shipping_cost_minor INTEGER,currency_code TEXT,record_status TEXT,availability_status TEXT,public_site_visible INTEGER,sort_order INTEGER NOT NULL DEFAULT 0,created_at TEXT,catalogue_status TEXT,is_sample INTEGER NOT NULL DEFAULT 0,deleted_at TEXT NULL)");
$pdo->exec("CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,sort_order INTEGER,is_public INTEGER)");
$insert=$pdo->prepare("INSERT INTO artworks(id,studio_id,inventory_id,title,category,year_created,height,width,depth,dimension_unit,medium_materials,price_minor,shipping_cost_minor,currency_code,record_status,availability_status,public_site_visible,sort_order,created_at,catalogue_status) VALUES(?,?,?,'Work','Painting',2026,30,12,8,'in','Oil',420000,0,'USD','published','available',1,?,?,'active')");
// Artist arranged these four by hand: 3, 1, 4, 2 (positions 1..4). Another studio has its own work.
foreach([[1,1,2,'2026-01-01'],[2,1,4,'2026-01-02'],[3,1,1,'2026-01-03'],[4,1,3,'2026-01-04'],[9,2,1,'2026-01-05']] as [$id,$studio,$pos,$date])$insert->execute([$id,$studio,'T-'.$id,$pos,$date]);
same(array_column(list_artworks(1),'id'),[3,1,4,2],'Your works keeps the artist arrangement');
same(array_column(public_artworks(1),'id'),[3,1,4,2],'Work page keeps the artist arrangement');
// A new work is created the way the app creates it: no sort_order given, so it has no position yet.
$pdo->exec("INSERT INTO artworks(id,studio_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,public_site_visible,created_at,catalogue_status) VALUES(5,1,'T-5','New work','Painting',2026,'Oil',0,'USD','published','available',1,'2026-02-01','active')");
same(array_column(list_artworks(1),'id'),[5,3,1,4,2],'New work is first in Your works, others unchanged');
same(array_column(public_artworks(1),'id'),[5,3,1,4,2],'New work is first on the public Work page, others unchanged');
// Arrange works screen saves from the same list, so it shows the new work first and accepts it.
same((int)list_artworks(1)[0]['id']===5?[1]:[0],[1],'Arrange works lists the new work at the top');
$pdo->exec("INSERT INTO artworks(id,studio_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,public_site_visible,created_at,catalogue_status) VALUES(6,1,'T-6','Newer work','Painting',2026,'Oil',0,'USD','published','available',1,'2026-03-01','active')");
same(array_column(list_artworks(1),'id'),[6,5,3,1,4,2],'Several new works: newest first, then the arrangement');
same(array_column(public_artworks(1),'id'),[6,5,3,1,4,2],'Public page: newest new work first, then the arrangement');
// Saved positions were never rewritten.
same(array_map('intval',$pdo->query('SELECT sort_order FROM artworks WHERE studio_id=1 AND id IN(3,1,4,2) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)),[2,4,1,3],'Saved positions untouched');
same(array_column(public_artworks(2),'id'),[9],'Other studio isolated');
echo "new_works_first_test OK\n";
