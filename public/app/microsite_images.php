<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';
require_once __DIR__.'/sample_website_provenance.php';

/** Immutable, tenant-owned raster photographs, stored outside the public directory. */
function microsite_image_path(int $studioId,string $id,?string $extension=null):string
{
    if($studioId<1||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Choose a photo from this website.');
    if($extension!==null&&!in_array($extension,['png','webp'],true))throw new InvalidArgumentException('Choose a valid photo format.');
    $base=private_data_path('microsite-images').'/'.$studioId.'/'.$id;
    return $base.'.'.($extension??(is_file($base.'.webp')?'webp':'png'));
}
function microsite_image_files(int $studioId):array
{
    $dir=dirname(microsite_image_path($studioId,str_repeat('0',32)));
    return array_merge(glob($dir.'/*.png')?:[],glob($dir.'/*.webp')?:[]);
}
function microsite_image_reference(int $studioId,mixed $id):string
{
    if(!is_string($id)||!is_file(microsite_image_path($studioId,$id)))throw new InvalidArgumentException('Choose a photo uploaded to this website.');
    return $id;
}
function microsite_image_encode(string $bytes):string
{
    if(sample_media_bytes_are_sample($bytes))throw new InvalidArgumentException('This is sample artwork. Upload a photograph of your own work instead.');
    if(strlen($bytes)<12||strlen($bytes)>2*1024*1024)throw new InvalidArgumentException('Choose a PNG, JPEG or WebP photo up to 2 MB.');
    $info=@getimagesizefromstring($bytes);
    if(!$info||!in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG,IMAGETYPE_WEBP],true))throw new InvalidArgumentException('Choose a valid PNG, JPEG or WebP photo. SVG and other files are not supported.');
    [$width,$height]=$info;
    if($width<1||$height<1||$width>6000||$height>6000||$width*$height>12000000)throw new InvalidArgumentException('Use a photo up to 6000 pixels on either side and 12 million pixels in total.');
    if(!function_exists('imagecreatefromstring'))throw new RuntimeException('Photo processing is unavailable. Your page has been kept.');
    $source=@imagecreatefromstring($bytes);
    if(!$source)throw new InvalidArgumentException('This photo could not be read. Export a fresh PNG, JPEG or WebP and try again.');
    // Apply camera orientation before discarding metadata. No original upload bytes are retained.
    if($info[2]===IMAGETYPE_JPEG&&function_exists('exif_read_data')){
        $stream=fopen('php://temp','r+');fwrite($stream,$bytes);rewind($stream);$exif=@exif_read_data($stream);fclose($stream);
        $orientation=(int)($exif['Orientation']??1);
        if(in_array($orientation,[2,4,5,7],true))imageflip($source,IMG_FLIP_HORIZONTAL);
        $angle=[3=>180,4=>180,5=>90,6=>-90,7=>-90,8=>90][$orientation]??0;
        if($angle){$rotated=imagerotate($source,$angle,0);imagedestroy($source);$source=$rotated;}
        $width=imagesx($source);$height=imagesy($source);
    }
    $ratio=min(1,2400/$width,2400/$height);$w=max(1,(int)round($width*$ratio));$h=max(1,(int)round($height*$ratio));
    $canvas=imagecreatetruecolor($w,$h);
    try{
        imagealphablending($canvas,false);imagesavealpha($canvas,true);imagefill($canvas,0,0,imagecolorallocatealpha($canvas,0,0,0,127));
        if(!imagecopyresampled($canvas,$source,0,0,0,0,$w,$h,$width,$height))throw new RuntimeException('The photo could not be prepared.');
        $webp=$info[2]===IMAGETYPE_WEBP;
        if($webp&&!function_exists('imagewebp'))throw new RuntimeException('WebP photo processing is unavailable. Your page has been kept.');
        ob_start();try{if(!($webp?imagewebp($canvas,null,80):imagepng($canvas,null,6)))throw new RuntimeException('The photo could not be prepared.');$safe=ob_get_contents();}finally{ob_end_clean();}
        if(!is_string($safe)||$safe===''||!@getimagesizefromstring($safe))throw new RuntimeException('The photo could not be prepared.');
        return $safe;
    }finally{imagedestroy($source);imagedestroy($canvas);}
}
function microsite_image_url(array $site,string $id,bool $private=false,string $token=''):string
{
    return url('microsite-image',['site'=>$site['slug'],'asset'=>$id]+($private?($token!==''?['site_preview'=>$token]:['draft'=>'1']):[]));
}
function microsite_image_library(array $site):array
{
    $files=microsite_image_files((int)$site['studio_id']);
    usort($files,static fn($a,$b)=>filemtime($a)<=>filemtime($b));$items=[];
    foreach($files as $file){$id=pathinfo($file,PATHINFO_FILENAME);if(preg_match('/^[a-f0-9]{32}$/D',$id))$items[]=['id'=>$id,'label'=>'Website photo '.(count($items)+1).(sample_media_file_is_sample($file)?' — Preview only':''),'url'=>microsite_image_url($site,$id,true)];}
    return $items;
}
function microsite_image_is_visible(array $snapshot,string $id):bool
{
    foreach($snapshot['pages']??[] as $pageKey=>$page){
        $visible=$pageKey==='home';foreach($snapshot['navigation']??[] as $nav)if($nav['page']===$pageKey)$visible=(bool)$nav['visible'];
        if(!$visible)continue;
        foreach($page['content']??[] as $node)if(empty($node['props']['hidden'])&&($node['props']['media']['kind']??'')==='upload'&&($node['props']['media']['id']??null)===$id)return true;
    }
    foreach(['social_image','favicon'] as $key)if(($snapshot['settings'][$key]['kind']??'')==='upload'&&($snapshot['settings'][$key]['id']??null)===$id)return true;
    return false;
}
function microsite_handle_image_upload():never
{
    $user=current_user();if(!$user)microsite_json_response(['ok'=>false,'error'=>'Sign in again before uploading a photo.'],401);
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')microsite_json_response(['ok'=>false,'error'=>'Use Upload a photo in the page editor.'],405);
    if(!is_string($_POST['csrf']??null)||!hash_equals(csrf_token(),$_POST['csrf']))microsite_json_response(['ok'=>false,'error'=>'This form expired. Reload the page before uploading.'],419);
    try{
        $site=microsite_owner_site($user);$studioId=(int)$user['studio_id'];$upload=$_FILES['photo']??[];
        if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name']))throw new InvalidArgumentException('Choose a PNG, JPEG or WebP photo up to 2 MB.');
        $size=filesize($upload['tmp_name']);if($size===false||$size>2*1024*1024)throw new InvalidArgumentException('Choose a photo up to 2 MB.');
        $safe=microsite_image_encode((string)file_get_contents($upload['tmp_name']));$id=bin2hex(random_bytes(16));$extension=getimagesizefromstring($safe)[2]===IMAGETYPE_WEBP?'webp':'png';$path=microsite_image_path($studioId,$id,$extension);$dir=dirname($path);
        if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('The photo could not be saved.');
        $lock=fopen($dir.'/.upload.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Please try uploading again.');
        try{
            $files=microsite_image_files($studioId);$used=0;foreach($files as $file)$used+=(int)filesize($file);
            if(count($files)>=128||$used+strlen($safe)>128*1024*1024)throw new InvalidArgumentException('Website photo storage is full. Contact Support before uploading another photo.');
            if(file_put_contents($path,$safe,LOCK_EX)!==strlen($safe)){if(is_file($path))unlink($path);throw new RuntimeException('The photo could not be saved.');}
        }finally{flock($lock,LOCK_UN);fclose($lock);}
        microsite_json_response(['ok'=>true,'image'=>['id'=>$id,'label'=>'Website photo '.(count($files)+1),'url'=>microsite_image_url($site,$id,true)]]);
    }catch(Throwable $e){microsite_json_response(['ok'=>false,'error'=>microsite_safe_error($e)],422);}
}
function microsite_image_response_bytes(string $path,int $turn):string
{
    $bytes=(string)file_get_contents($path);
    if($turn===0)return $bytes;
    if(!in_array($turn,[90,180,270],true))throw new InvalidArgumentException('Choose a quarter-turn rotation.');
    $webp=getimagesizefromstring($bytes)[2]===IMAGETYPE_WEBP;
    if(!function_exists('imagecreatefromstring')||($webp&&!function_exists('imagewebp')))throw new RuntimeException('Photo processing is unavailable.');
    $source=imagecreatefromstring($bytes);$rotated=null;
    try{
        $rotated=imagerotate($source,-$turn,imagecolorallocatealpha($source,0,0,0,127));imagesavealpha($rotated,true);
        ob_start();try{if(!($webp?imagewebp($rotated,null,80):imagepng($rotated)))throw new RuntimeException('The photo could not be prepared.');return (string)ob_get_contents();}finally{ob_end_clean();}
    }finally{imagedestroy($source);if($rotated)imagedestroy($rotated);}
}
/** Private delivery copies: originals and the editor's image library are never rewritten. */
function microsite_image_webp_delivery(string $path,int $turn):?string
{
    if(!in_array($turn,[0,90,180,270],true)||!is_file($path)||is_link($path)||!function_exists('imagewebp'))return null;
    $size=filesize($path);$info=@getimagesize($path);
    if(!$size||$size<65536||!$info||$info[2]!==IMAGETYPE_PNG||$info[0]*$info[1]>12000000)return null;
    $digest=hash_file('sha256',$path);if(!is_string($digest))return null;
    $dir=dirname($path).'/.webp-delivery';
    if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)))return null;
    $target=$dir.'/'.$digest.'-'.$turn.'-q90-v1.webp';
    $width=in_array($turn,[90,270],true)?$info[1]:$info[0];$height=in_array($turn,[90,270],true)?$info[0]:$info[1];
    $valid=static function(string $file)use($size,$width,$height):bool{
        if(!is_file($file)||is_link($file))return false;
        $bytes=filesize($file);$dimensions=@getimagesize($file);
        return $bytes>12&&$bytes<$size&&$dimensions&&$dimensions[2]===IMAGETYPE_WEBP&&$dimensions[0]===$width&&$dimensions[1]===$height;
    };
    if($valid($target))return $target;
    $skip=$target.'.skip';$skipped=static fn():bool=>is_file($skip)&&!is_link($skip)&&file_get_contents($skip)==='not-smaller';
    if($skipped()||is_link($target.'.lock'))return null;
    $lock=@fopen($target.'.lock','c');if(!$lock)return null;
    @chmod($target.'.lock',0600);
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return null;}
    $source=null;$rotated=null;$temporary=null;
    try{
        if($valid($target))return $target;
        if($skipped())return null;
        $source=@imagecreatefrompng($path);if(!$source)return null;
        if(!imageistruecolor($source)&&!imagepalettetotruecolor($source))return null;
        imagealphablending($source,false);imagesavealpha($source,true);
        if($turn!==0){
            $rotated=imagerotate($source,-$turn,imagecolorallocatealpha($source,0,0,0,127));if(!$rotated)return null;
            imagealphablending($rotated,false);imagesavealpha($rotated,true);
        }
        $temporary=tempnam($dir,'webp-');if($temporary===false)return null;
        @chmod($temporary,0600);
        if(!imagewebp($rotated?:$source,$temporary,90))return null;
        if(!$valid($temporary)){
            $encoded=@getimagesize($temporary);
            if($encoded&&$encoded[2]===IMAGETYPE_WEBP&&$encoded[0]===$width&&$encoded[1]===$height&&filesize($temporary)>=$size){
                if(@file_put_contents($skip,'not-smaller')!==false)@chmod($skip,0600);
            }
            return null;
        }
        if(!@rename($temporary,$target))return $valid($target)?$target:null;
        return $target;
    }catch(Throwable){return null;}
    finally{
        if($source instanceof GdImage)imagedestroy($source);
        if($rotated instanceof GdImage)imagedestroy($rotated);
        if(is_string($temporary)&&is_file($temporary))@unlink($temporary);
        flock($lock,LOCK_UN);fclose($lock);
    }
}
function microsite_route_image():void
{
    // Public website photos may be kept 10 minutes (approval B, 23 Oct 2026); drafts and previews never.
    header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'none'; sandbox");
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);return;}
    foreach(['site','asset','draft','site_preview','turn'] as $key)if(isset($_GET[$key])&&!is_string($_GET[$key])){http_response_code(400);return;}
    $slug=$_GET['site']??'';$id=$_GET['asset']??'';if(strlen($slug)>63||!preg_match('/^[a-f0-9]{32}$/D',$id)){http_response_code(404);return;}
    $q=db()->prepare("SELECT ms.studio_id FROM microsite_sites ms JOIN studios s ON s.id=ms.studio_id WHERE ms.slug=? AND s.status='active' AND s.account_kind='artist'");$q->execute([$slug]);$studioId=(int)$q->fetchColumn();
    if(!$studioId){http_response_code(404);return;}$site=microsite_get(db(),$studioId);$token=(string)($_GET['site_preview']??'');
    if(microsite_preview_stranger($site,$token)){http_response_code(404);return;}
    if(isset($_GET['draft'])){
        $user=current_user();if(!$user){http_response_code(403);return;}
        try{microsite_assert_actor(db(),$studioId,(int)$user['id']);}catch(Throwable){http_response_code(403);return;}
    }else{
        if($token!==''){$previewSite=microsite_authorized_preview_site($site,$token);if(!$previewSite){http_response_code(403);return;}$site=$previewSite;}
        if(!microsite_image_is_visible(($token!==''?$site['draft']:$site['published'])??[],$id)){http_response_code(404);return;}
    }
    $path=microsite_image_path($studioId,$id);if(!is_file($path)){http_response_code(404);return;}
    if(!sample_website_examples_allowed($studioId,isset($_GET['draft'])||$token!=='')&&sample_media_file_is_sample($path)){http_response_code(404);return;}
    $turn=$_GET['turn']??'0';if(!in_array($turn,['0','90','180','270'],true)){http_response_code(400);return;}
    $published=!isset($_GET['draft'])&&$token==='';
    if($published){
        $delivery=microsite_image_webp_delivery($path,(int)$turn);
        if($delivery!==null){$path=$delivery;$turn='0';}
        header('Cache-Control: public, max-age='.(defined('STUDIO_PUBLIC_MEDIA_SECONDS')?STUDIO_PUBLIC_MEDIA_SECONDS:600));
    }
    $extension=pathinfo($path,PATHINFO_EXTENSION);
    header('Content-Type: image/'.$extension);header('Content-Disposition: inline; filename="website-photo.'.$extension.'"');
    if($turn!=='0'){
        try{$bytes=microsite_image_response_bytes($path,(int)$turn);}catch(Throwable){http_response_code(503);return;}
        header('Content-Length: '.strlen($bytes));
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $bytes;return;
    }
    $prefix=function_exists('media_accel_prefix')?media_accel_prefix('website_photos'):null;
    $root=private_data_path('microsite-images').'/';
    if($prefix!==null&&str_starts_with($path,$root)&&preg_match('~^[1-9][0-9]*/(?:\.webp-delivery/[a-f0-9]{64}-(?:0|90|180|270)-q90-v1|[a-f0-9]{32})\.(?:png|webp)$~D',substr($path,strlen($root)))===1){
        header('X-Accel-Redirect: '.$prefix.substr($path,strlen($root)));return;
    }
    header('Content-Length: '.filesize($path));
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')readfile($path);
}
