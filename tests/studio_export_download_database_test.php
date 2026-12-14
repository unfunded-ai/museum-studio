<?php
declare(strict_types=1);
// Real download handler, local fictional database only. Existing fixture creates
// an owner, eleven works, a collector, a sale and an offer on the Free plan.
require __DIR__.'/studio_record_exports_database_test.php';
require_once $root.'/public/app/portable_export_contract.php';

$privatePath='private/'.$sid.'/artworks/'.$real.'/'.str_repeat('b',40).'.png';
$privateFile=media_absolute_path($privatePath);
if(!is_dir(dirname($privateFile)))mkdir(dirname($privateFile),0777,true);
$canvas=imagecreatetruecolor(23,17);imagepng($canvas,$privateFile);imagedestroy($canvas);
$privateBytes=file_get_contents($privateFile);
$insertImage=db()->prepare("INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,created_at) VALUES (?,'additional',?,?,?,'image/png',?,UTC_TIMESTAMP())");
$insertImage->execute([$real,1,$privatePath,'private-detail.png',strlen($privateBytes)]);
$insertImage->execute([$real,2,'uploads/'.$sid.'/'.$real.'/missing.png','missing.png',100]);
db()->prepare("UPDATE artworks SET concept_note='Private artist note',public_description='Collector description',edition_text='2/10',series_text='Fixture series',currency_code='EUR' WHERE id=?")->execute([$real]);
db()->prepare("UPDATE contacts SET phone='001234',notes='Private collector note',newsletter_consent=1 WHERE id=?")->execute([$contact]);
db()->prepare("UPDATE sales SET contact_id=?,private_price_id=?,provider_reference='fixture-provider-ref',private_note='Private sale note',shipping_minor=1250,tax_minor=875,refunded_minor=1500 WHERE id=?")->execute([$contact,$offer,$sale]);
db()->prepare("UPDATE private_prices SET private_note='Private offer note' WHERE id=?")->execute([$offer]);
$before=studio_export_tables(db(),$sid);

// Bind a temporary server to loopback, with a fixed fictional owner. This calls
// the real authorization + download handler; it does not bypass capabilities.
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$socket)throw new RuntimeException($error);
$address=stream_socket_get_name($socket,false);fclose($socket);
$router=tempnam(sys_get_temp_dir(),'studio-export-router-').'.php';
file_put_contents($router,'<?php require '.var_export($root.'/public/app/bootstrap.php',true).'; require '.var_export($root.'/public/app/record_exports.php',true).'; $owner='.var_export($owner,true).'; if(($_GET["role"]??"")==="viewer")$owner["studio_role"]="viewer"; studio_export_download($owner);');
$log=$root.'/var/studio-export-http.log';
$process=proc_open([PHP_BINARY,'-S',$address,$router],[['pipe','r'],['file',$log,'a'],['file',$log,'a']],$pipes,$root);
if(!is_resource($process))throw new RuntimeException('Local export server did not start.');
fclose($pipes[0]);
try{
    $ready=false;for($i=0;$i<100;$i++){if($probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1)){fclose($probe);$ready=true;break;}usleep(20000);}
    request_check($ready,'Isolated local download server starts');
    $observations=[];
    foreach(['records','images'] as $kind){
        $bytes=file_get_contents('http://'.$address.'/?kind='.$kind);
        $headers=$http_response_header;
        request_check(str_contains($headers[0],'200'),'Actual '.$kind.' handler returns 200');
        request_check(in_array('Cache-Control: private, no-store',$headers,true)&&in_array('X-Content-Type-Options: nosniff',$headers,true),'Actual '.$kind.' download has private/no-store and nosniff headers');
        request_check((bool)array_filter($headers,fn($h)=>str_starts_with($h,'Content-Disposition: attachment; filename="Museum.Studio-'.$kind.'-')),'Actual '.$kind.' response is a named attachment');
        $path=$root.'/var/studio-export-handler-'.($kind==='records'?'records.xlsx':'images.zip');file_put_contents($path,$bytes);
        $archive=new ZipArchive();request_check($archive->open($path)===true,'Actual '.$kind.' download archive opens');
        if($kind==='records'){
            $sheets=[];for($n=1;$n<=4;$n++)$sheets[$n]=portable_xlsx_sheet_rows($archive->getFromName('xl/worksheets/sheet'.$n.'.xml'),[]);
            request_check(count($sheets[1])===12 && count($sheets[2])===2 && count($sheets[3])===2 && count($sheets[4])===2,'Downloaded workbook includes eleven works, collector, sale and offer');
            $works=array_map(fn($row)=>array_combine($sheets[1][0],$row),array_slice($sheets[1],1));
            $work=array_values(array_filter($works,fn($row)=>(int)$row['Id']===$real))[0];
            request_check($work['Price Amount']==='123.45' && $work['Currency Code']==='EUR' && $work['Edition Text']==='2/10' && $work['Series Text']==='Fixture series','Artwork money, currency and edition facts survive actual download');
            request_check($work['Concept Note']==='Private artist note'&&$work['Public Description']==='Collector description','Both private artist note and collector description are exported');
            $person=array_combine($sheets[2][0],$sheets[2][1]);$saleOut=array_combine($sheets[3][0],$sheets[3][1]);$offerOut=array_combine($sheets[4][0],$sheets[4][1]);
            request_check($person['Email']==='collector@example.test'&&$person['Phone']==='001234'&&$person['Notes']==='Private collector note'&&$person['Newsletter Consent']==='1','Collector contact details, leading zeroes, private note and consent survive');
            request_check((int)$saleOut['Contact Id']===$contact&&(int)$saleOut['Private Price Id']===$offer&&$saleOut['Shipping Amount']==='12.50'&&$saleOut['Tax Amount']==='8.75'&&$saleOut['Refunded Amount']==='15.00'&&$saleOut['Provider Reference']==='fixture-provider-ref','Sale relationships, shipping, tax, refund and provider reference survive');
            request_check((int)$offerOut['Artwork Id']===$real&&(int)$offerOut['Contact Id']===$contact&&$offerOut['Private Note']==='Private offer note'&&!in_array('Public Token',$sheets[4][0],true),'Offer relationships and note survive without private offer bearer token');
            $observations['records']=['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'sheets'=>['Works'=>11,'People'=>1,'Sales'=>1,'Offers'=>1]];
        }else{
            $readme=$archive->getFromName('Read me.txt');
            request_check($archive->numFiles===3&&str_contains($readme,'Images included: 2')&&str_contains($readme,'missing.png'),'Image download includes both stored images and reports the unavailable third');
            $foundPrivate=false;$foundUpload=false;
            for($n=0;$n<$archive->numFiles;$n++){if($archive->getNameIndex($n)==='Read me.txt')continue;$image=$archive->getFromIndex($n);$foundPrivate=$foundPrivate||$image===$privateBytes;$foundUpload=$foundUpload||$image===$png;}
            request_check($foundPrivate&&$foundUpload,'Private and upload image bytes survive without export resizing or re-encoding');
            $observations['images']=['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'included'=>2,'unavailable'=>1,'private_image_dimensions'=>[23,17]];
        }$archive->close();
    }
    foreach(['?kind=records&role=viewer'=>403,'?kind=invalid'=>400] as $query=>$status){
        $body=file_get_contents('http://'.$address.'/'.$query,false,stream_context_create(['http'=>['ignore_errors'=>true]]));
        request_check(str_contains($http_response_header[0],(string)$status)&&!str_starts_with($body,'PK'),'Actual handler denies '.$query.' with '.$status.' and no archive');
    }
    request_check(studio_export_tables(db(),$sid)===$before,'Downloads leave every exported record unchanged');
    file_put_contents($root.'/var/studio-export-handler-observations.json',json_encode($observations,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
}finally{proc_terminate($process);proc_close($process);unlink($router);}
echo "PASS: actual local export download handlers and archive facts verified.\n";
