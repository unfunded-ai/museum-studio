<?php

declare(strict_types=1);

define('STUDIO_OPS',true);const MEDIA_BROWSER_ROOT='/tmp/museum-media-browser';
function config(string $key,mixed $default=null):mixed{return $key==='app_key'?str_repeat('media-browser-key-',4):($key==='media.storage_path'?MEDIA_BROWSER_ROOT:$default);}
function public_path(string $path=''):string{return dirname(__DIR__).'/public'.($path===''?'':'/'.ltrim($path,'/\\'));}
function url(string $page,array $params=[]):string{return '/?'.http_build_query(['page'=>$page]+$params);}
require dirname(__DIR__).'/public/app/media.php';
$file=MEDIA_BROWSER_ROOT.'/7/artworks/9/'.str_repeat('a',40).'.png';if(!is_dir(dirname($file)))mkdir(dirname($file),0750,true);if(!is_file($file))file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
$state=(string)($_GET['state']??'');if($state===''){header('Content-Type:text/html;charset=utf-8');echo '<a href="?state=published">image</a>';exit;}
$row=['studio_id'=>7,'studio_status'=>'active','deleted_at'=>null,'is_public'=>1,'is_sample'=>0,'record_status'=>'draft','catalogue_status'=>'active','public_site_visible'=>0];$viewer=null;
if($state==='published'){$row['record_status']='published';$row['public_site_visible']=1;}elseif($state==='deleted'){$row['record_status']='published';$row['public_site_visible']=1;$row['deleted_at']='2026-09-13 12:00:00';}elseif($state==='owner')$viewer=['studio_id'=>7];elseif($state==='cross')$viewer=['studio_id'=>8];
$access=media_artwork_access($row,$viewer);if(!$access['allowed'])media_route_not_found();media_send_file('private/7/artworks/9/'.str_repeat('a',40).'.png',$access['public']&&!$access['owner']);
