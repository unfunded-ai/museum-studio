<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';
require_once __DIR__.'/sample_website_provenance.php';

/** Logos live outside the web root. Only the checked image route can serve them. */
function microsite_logo_path(int $studioId,string $id):string
{
    if($studioId<1||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Choose your uploaded logo.');
    return private_data_path('microsite-logos').'/'.$studioId.'/'.$id.'.png';
}
function microsite_logo_reference(int $studioId,mixed $id):?string
{
    if($id===null)return null;
    if(!is_string($id)||!is_file(microsite_logo_path($studioId,$id)))throw new InvalidArgumentException('Upload a logo for this website first.');
    return $id;
}

/** Decode bounded raster pixels, then create a new PNG; never retain original upload bytes. */
function microsite_logo_encode(string $bytes):string
{
    if(sample_media_bytes_are_sample($bytes))throw new InvalidArgumentException('This is sample artwork. Upload a photograph of your own work instead.');
    if(strlen($bytes)<12||strlen($bytes)>2*1024*1024)throw new InvalidArgumentException('Choose a PNG, JPEG or WebP logo under 2 MB.');
    $info=@getimagesizefromstring($bytes);
    if(!$info||!in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG,IMAGETYPE_WEBP],true))throw new InvalidArgumentException('Choose a valid PNG, JPEG or WebP image. SVG and other files are not supported.');
    [$width,$height]=$info;
    if($width<1||$height<1||$width>4096||$height>4096||$width*$height>8000000)throw new InvalidArgumentException('Use a logo up to 4096 pixels on either side and 8 million pixels in total.');
    if(!function_exists('imagecreatefromstring'))throw new RuntimeException('Logo image processing is unavailable. Your current header has been kept.');
    $source=@imagecreatefromstring($bytes);
    if(!$source)throw new InvalidArgumentException('This logo image could not be read. Export a fresh PNG, JPEG or WebP and try again.');
    $ratio=min(1,880/$width,224/$height);$w=max(1,(int)round($width*$ratio));$h=max(1,(int)round($height*$ratio));
    $canvas=imagecreatetruecolor($w,$h);
    try{
        imagealphablending($canvas,false);imagesavealpha($canvas,true);
        imagefill($canvas,0,0,imagecolorallocatealpha($canvas,0,0,0,127));
        if(!imagecopyresampled($canvas,$source,0,0,0,0,$w,$h,$width,$height))throw new RuntimeException('The logo could not be prepared.');
        ob_start();try{if(!imagepng($canvas,null,6))throw new RuntimeException('The logo could not be prepared.');$safe=ob_get_contents();}finally{ob_end_clean();}
        return $safe;
    }finally{imagedestroy($source);imagedestroy($canvas);}
}
function microsite_logo_upload(PDO $pdo,int $studioId,int $actorId,array $upload):string
{
    microsite_assert_actor($pdo,$studioId,$actorId);
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name']))throw new InvalidArgumentException('Choose a PNG, JPEG or WebP logo under 2 MB and try again.');
    $size=filesize($upload['tmp_name']);if($size===false||$size>2*1024*1024)throw new InvalidArgumentException('Choose a logo under 2 MB.');
    $bytes=file_get_contents($upload['tmp_name']);if($bytes===false)throw new RuntimeException('The logo could not be read.');
    $safe=microsite_logo_encode($bytes);$id=bin2hex(random_bytes(16));$path=microsite_logo_path($studioId,$id);$dir=dirname($path);
    if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('The logo could not be saved.');
    // Retain immutable historical logos, but bound each studio's storage consumption.
    $files=glob($dir.'/*.png')?:[];$used=0;foreach($files as $file)$used+=(int)filesize($file);
    if(count($files)>=128||$used+strlen($safe)>64*1024*1024)throw new InvalidArgumentException('Logo storage is full. Contact Support before uploading another logo.');
    if(file_put_contents($path,$safe,LOCK_EX)!==strlen($safe)){if(is_file($path))unlink($path);throw new RuntimeException('The logo could not be saved.');}
    return $id;
}
function microsite_logo_url(array $site,bool $draft=false,string $token=''):string
{
    $snapshot=$draft?$site['draft']:$site['published'];$id=$snapshot['settings']['logo']??null;
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return '';
    if(!sample_website_examples_allowed((int)$site['studio_id'],$draft)&&sample_media_file_is_sample(microsite_logo_path((int)$site['studio_id'],$id)))return '';
    return url('microsite-logo',['site'=>$site['slug'],'asset'=>$id]+($draft?($token!==''?['site_preview'=>$token]:['draft'=>'1']):[]));
}
function microsite_route_logo():void
{
    header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'none'; sandbox");
    foreach(['site','asset','draft','site_preview'] as $key)if(isset($_GET[$key])&&!is_string($_GET[$key])){http_response_code(400);return;}
    $slug=$_GET['site']??'';$asset=$_GET['asset']??'';
    if(strlen($slug)>63||!preg_match('/^[a-f0-9]{32}$/D',$asset)){http_response_code(404);return;}
    $q=db()->prepare("SELECT ms.studio_id FROM microsite_sites ms JOIN studios s ON s.id=ms.studio_id WHERE ms.slug=? AND s.status='active' AND s.account_kind='artist'");$q->execute([$slug]);$studioId=(int)$q->fetchColumn();
    if(!$studioId){http_response_code(404);return;}
    $site=microsite_get(db(),$studioId);$token=(string)($_GET['site_preview']??'');if(microsite_preview_stranger($site,$token)){http_response_code(404);return;}$private=isset($_GET['draft'])||$token!=='';
    if(isset($_GET['draft'])){
        $user=current_user();if(!$user){http_response_code(403);return;}
        try{microsite_assert_actor(db(),$studioId,(int)$user['id']);}catch(Throwable){http_response_code(403);return;}
    }elseif($token!==''){
        $previewSite=microsite_authorized_preview_site($site,$token);if(!$previewSite){http_response_code(403);return;}$site=$previewSite;
    }
    $snapshot=$private?$site['draft']:$site['published'];
    if(($snapshot['settings']['logo']??null)!==$asset||(!$private&&($snapshot['settings']['header']??'name')!=='logo')){http_response_code(404);return;}
    $path=microsite_logo_path($studioId,$asset);if(!is_file($path)){http_response_code(404);return;}
    if(!sample_website_examples_allowed($studioId,$private)&&sample_media_file_is_sample($path)){http_response_code(404);return;}
    header('Content-Type: image/png');header('Content-Disposition: inline; filename="studio-logo.png"');header('Content-Length: '.filesize($path));
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')readfile($path);
}
