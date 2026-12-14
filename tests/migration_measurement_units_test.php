<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { return $GLOBALS['pdo']; }
function audit_event(mixed ...$args): void {}
require dirname(__DIR__).'/public/app/migrations.php';
$pdo->exec('CREATE TABLE artworks (id INTEGER PRIMARY KEY,studio_id INTEGER,inventory_id TEXT,title TEXT,year_created INTEGER)');
$pdo->exec('CREATE TABLE migration_rows (id INTEGER PRIMARY KEY,studio_id INTEGER,batch_id INTEGER,source_row_number INTEGER,raw_json TEXT,normalized_json TEXT,validation_json TEXT,chosen_action TEXT,duplicate_artwork_id INTEGER,result_status TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE migration_batches (id INTEGER PRIMARY KEY,studio_id INTEGER,status TEXT,mapping_json TEXT,ready_rows INTEGER,duplicate_rows INTEGER,attention_rows INTEGER,updated_at TEXT)');
$pdo->exec('INSERT INTO migration_batches (id,studio_id) VALUES (1,1)');
$count=0;
function unit_check(bool $ok,string $message): void { $GLOBALS['count']++; if(!$ok)throw new RuntimeException($message); }
function analyze_measurements(array $cells,array $mapping): array {
    $cells=['Title'=>'Measurement fixture','Year'=>'2026','Type'=>'Painting']+$cells;
    $mapping=['title'=>'Title','year_created'=>'Year','category'=>'Type']+$mapping;
    db()->exec('DELETE FROM migration_rows');
    db()->prepare('INSERT INTO migration_rows (id,studio_id,batch_id,source_row_number,raw_json) VALUES (1,1,1,2,?)')->execute([json_encode($cells)]);
    migration_analyze_rows(['id'=>1,'studio_id'=>1,'currency_code'=>'USD'],['id'=>1,'headers_json'=>json_encode(array_keys($cells)),'staged_images_json'=>'{}'],$mapping);
    $row=db()->query('SELECT * FROM migration_rows WHERE id=1')->fetch();
    return ['values'=>json_decode($row['normalized_json'],true),'issues'=>json_decode($row['validation_json'],true),'action'=>$row['chosen_action']];
}
foreach(['cm','centimeter','centimeters','centimetre','centimetres'] as $unit){
    $row=analyze_measurements(['Height'=>'12.5','Width'=>'8','Unit'=>$unit],['height'=>'Height','width'=>'Width','dimension_unit'=>'Unit']);
    unit_check($row['values']['dimension_unit']==='cm','Explicit '.$unit.' must remain centimeters, actual '.json_encode($row));
    unit_check($row['values']['height']==='12.50'&&$row['values']['width']==='8.00'&&$row['action']==='create','Centimeter measurements remain unchanged');
}
foreach(['in','inch','inches'] as $unit){
    $row=analyze_measurements(['Height'=>'12.5','Unit'=>$unit],['height'=>'Height','dimension_unit'=>'Unit']);
    unit_check($row['values']['dimension_unit']==='in'&&$row['action']==='create','Explicit inches remain inches');
}
$row=analyze_measurements(['Height cm'=>'12.5','Width cm'=>'8'],['height'=>'Height cm','width'=>'Width cm']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['values']['height']==='12.50','Mapped centimeter headings supply the missing unit');
$row=analyze_measurements(['Height in cm'=>'12.5','Width in centimeters'=>'8'],['height'=>'Height in cm','width'=>'Width in centimeters']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['action']==='create','The preposition in before a centimeter header is not an inch unit');
$row=analyze_measurements(['Size'=>'12.5 x 8 in centimeters'],['dimensions'=>'Size']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['action']==='create','Natural combined unit wording remains centimeters');
$row=analyze_measurements(['Size'=>'12.5 x 8 x 2 centimeters'],['dimensions'=>'Size']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['values']['depth']==='2.00','Combined dimensions understand the full centimeter word');
$row=analyze_measurements(['Size'=>'12.5cm x 8cm x 2cm'],['dimensions'=>'Size']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['values']['depth']==='2.00'&&$row['action']==='create','Compact numeric centimeter suffixes remain centimeters');
$row=analyze_measurements(['Height'=>'12cm','Width'=>'8cm'],['height'=>'Height','width'=>'Width']);
unit_check($row['values']['dimension_unit']==='cm'&&$row['action']==='create','Separate numeric centimeter suffixes remain centimeters');
$row=analyze_measurements(['Height'=>'12.5','Width'=>'8'],['height'=>'Height','width'=>'Width']);
unit_check($row['values']['dimension_unit']==='in'&&$row['action']==='create','Existing unlabelled dimension default stays inches');
foreach([
    [['Height'=>'12','Unit'=>'mm'],['height'=>'Height','dimension_unit'=>'Unit']],
    [['Height cm'=>'12','Width in'=>'8'],['height'=>'Height cm','width'=>'Width in']],
    [['Height cm'=>'12','Unit'=>'in'],['height'=>'Height cm','dimension_unit'=>'Unit']],
    [['Size'=>'12 x 8 mm'],['dimensions'=>'Size']],
    [['Height'=>'12','Unit'=>'in / cm'],['height'=>'Height','dimension_unit'=>'Unit']],
    [['Height'=>'12cm','Width'=>'8in'],['height'=>'Height','width'=>'Width']],
    [['Size'=>'12mm x 8mm'],['dimensions'=>'Size']],
] as [$cells,$mapping]){
    $row=analyze_measurements($cells,$mapping);
    unit_check($row['action']==='error'&&$row['issues']!==[],'Unsupported or conflicting units require correction before import: '.json_encode($cells));
}
echo "PASS: $count measurement unit checks.\n";
