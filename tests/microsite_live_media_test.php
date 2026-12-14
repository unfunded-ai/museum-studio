<?php
declare(strict_types=1);define('STUDIO_OPS',true);
function db():PDO{return $GLOBALS['pdo'];}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE artworks(id INTEGER,studio_id INTEGER,slug TEXT,record_status TEXT,public_site_visible INTEGER,catalogue_status TEXT,availability_status TEXT,sort_order INTEGER,created_at TEXT,is_sample INTEGER NOT NULL DEFAULT 0,deleted_at TEXT NULL)');$pdo->exec('CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,sort_order INTEGER,is_public INTEGER)');
$pdo->exec("INSERT INTO artworks(id,studio_id,slug,record_status,public_site_visible,catalogue_status,availability_status,sort_order,created_at) VALUES(1,10,'public','published',1,'active','available',0,'2026-01-01'),(2,10,'archived','published',1,'archived','available',1,'2026-01-01')");$pdo->exec("INSERT INTO artwork_images VALUES(1,1,'uploads/10/hidden.jpg',0,0),(2,1,'uploads/10/public.jpg',1,1),(3,2,'uploads/10/archived.jpg',0,1)");
require __DIR__.'/../public/app/public_gallery.php';
$works=public_artworks(10);if(count($works)!==1||$works[0]['primary_image']!==null)throw new RuntimeException('Private image or archived artwork leaked into catalogue.');
$art=public_artwork(10,1);if(count($art['images'])!==1||$art['images'][0]['storage_path']!=='uploads/10/public.jpg')throw new RuntimeException('Detail includes private image.');
if(public_artwork(10,2)!==null||public_artwork_id_for_slug(10,'archived')!==0)throw new RuntimeException('Archived artwork is publicly addressable.');
if(public_artwork(20,1)!==null)throw new RuntimeException('Cross tenant detail leaked.');
echo "PASS: live catalogue/detail media obey private-image, archived-artwork and tenant changes.\n";
