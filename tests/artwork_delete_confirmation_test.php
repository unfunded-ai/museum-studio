<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/record.php';
function get_artwork(int $studio,int $id):array{return ['id'=>$id,'studio_id'=>$studio];}
function verify_csrf():void{}
function delete_artwork_record(array $user,array $artwork):void{throw new LogicException('Deletion must not run without explicit confirmation.');}
function flash(string $kind,string $text):void{$GLOBALS['result']=[$kind,$text];}
function url(string $page,array $params=[]):string{return $page;}
function redirect(string $url):never{throw new RuntimeException('redirect');}
$_SERVER['REQUEST_METHOD']='POST';
foreach([null,'','0','yes'] as $confirmation){
    $_POST=['record_section'=>'delete','confirm_artwork_delete'=>$confirmation];
    try{handle_artwork_record(['id'=>1,'studio_id'=>1],1);}catch(RuntimeException $e){if($e->getMessage()!=='redirect')throw $e;}
    if(($GLOBALS['result'][0]??'')!=='error'||!str_contains($GLOBALS['result'][1],'Tick the confirmation box'))throw new RuntimeException('Unconfirmed deletion was not rejected.');
}
echo "PASS server rejects artwork deletion without explicit checkbox confirmation\n";
