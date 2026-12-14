<?php
declare(strict_types=1);
require __DIR__.'/plan_access_requests_database_test.php';
require_once $root.'/public/app/migrations.php';
if(!is_dir($root.'/var'))mkdir($root.'/var',0777,true);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$socket)throw new RuntimeException($error);
$address=stream_socket_get_name($socket,false);fclose($socket);
$router=tempnam(sys_get_temp_dir(),'studio-import-router-').'.php';
file_put_contents($router,'<?php require '.var_export($root.'/public/app/bootstrap.php',true).'; $owner='.var_export($owner,true).'; require_capability($owner,"artworks.manage"); echo json_encode(["token"=>migration_begin($owner)]);');
$process=proc_open([PHP_BINARY,'-S',$address,$router],[['pipe','r'],['file',$root.'/var/studio-import-http.log','a'],['file',$root.'/var/studio-import-http.log','a']],$pipes,$root);
if(!is_resource($process))throw new RuntimeException('Local import server did not start.');fclose($pipes[0]);
$csv=tempnam(sys_get_temp_dir(),'studio-import-fixture-').'.csv';
try{
    $ready=false;for($i=0;$i<100;$i++){if($probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1)){fclose($probe);$ready=true;break;}usleep(20000);}request_check($ready,'Isolated actual upload handler starts');
    file_put_contents($csv,"Handle,Title,Variant SKU,Variant Price,Body (HTML),Image Src,Status\nunsold,Unsold fixture,REG-UNSOLD,123.45,Private source note,,Unsold\nsold,Sold fixture,REG-SOLD,99.00,Other source note,,Sold\n");
    $curl=curl_init('http://'.$address.'/');curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_POSTFIELDS=>['matrix_row_id'=>'SH-CSV-2026-09-PRODUCT','migration_sheet'=>new CURLFile($csv,'text/csv','works.csv')]]);
    $result=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
    request_check($status===200,'Real multipart upload stages Shopify file');
    $token=json_decode($result,true,512,JSON_THROW_ON_ERROR)['token'];$batch=migration_batch($owner,$token);$mapping=json_decode($batch['mapping_json'],true,512,JSON_THROW_ON_ERROR);
    request_check($mapping['price']==='Variant Price'&&$mapping['description']==='Body (HTML)'&&$mapping['images']==='Image Src','Uploaded batch persists selected provider suggestions');
    migration_analyze($owner,$batch,$mapping);$batch=migration_batch($owner,$token);
    migration_commit($owner,migration_batch($owner,$token));
    $q=db()->prepare("SELECT inventory_id,availability_status,price_minor,concept_note,public_description,record_status,public_site_visible FROM artworks WHERE studio_id=? AND inventory_id IN ('REG-UNSOLD','REG-SOLD') ORDER BY inventory_id");$q->execute([$sid]);$rows=$q->fetchAll();
    request_check(count($rows)===2&&$rows[0]['availability_status']==='sold'&&$rows[1]['availability_status']==='not_set','Actual committed Unsold remains not set while literal Sold stays sold');
    request_check((int)$rows[1]['price_minor']===12345&&$rows[1]['concept_note']==='Private source note'&&$rows[1]['public_description']===null&&$rows[1]['record_status']==='draft'&&(int)$rows[1]['public_site_visible']===0,'Provider price and description arrive as private draft facts');
    request_check(count(studio_import_regression_sales())===1,'Status import creates no additional sale record');
}finally{proc_terminate($process);proc_close($process);unlink($router);unlink($csv);}
function studio_import_regression_sales():array{return db()->query('SELECT id FROM sales')->fetchAll();}
echo "PASS: multipart upload, mapping, preview and private commit verified.\n";
