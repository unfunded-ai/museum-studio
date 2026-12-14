<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/** Reject unchanged packaged input before an upload decoder can change its bytes. */
function sample_media_bytes_are_sample(string $bytes):bool
{
    static $manifest=null;$manifest??=require __DIR__.'/sample_media_hashes.php';
    return isset($manifest['sizes'][strlen($bytes)])&&isset($manifest['sha256'][hash('sha256',$bytes)]);
}

/** Recognize packaged examples, including historical native copies whose flag was lost. */
function sample_media_path_is_sample(string $storagePath):bool
{
    $storagePath=trim(str_replace('\\','/',$storagePath));
    if(str_starts_with($storagePath,'assets/signup-samples/'))return true;
    if($storagePath===''||!function_exists('media_absolute_path'))return false;
    try{$file=media_absolute_path($storagePath);}catch(InvalidArgumentException){return false;}
    return sample_media_file_is_sample($file);
}

/** Internal callers pass a validated tenant-owned absolute media path. */
function sample_media_file_is_sample(string $file):bool
{
    if(!is_file($file)||!is_readable($file))return false;
    static $manifest=null,$known=[];
    $manifest??=require __DIR__.'/sample_media_hashes.php';
    $size=filesize($file);
    if($size===false||!isset($manifest['sizes'][$size]))return false;
    // Stored artwork images are immutable; replacements receive a new path.
    $key=$file.'|'.$size.'|'.filemtime($file);
    if(array_key_exists($key,$known))return $known[$key];
    $hash=hash_file('sha256',$file);
    return $known[$key]=$hash!==false&&isset($manifest['sha256'][$hash]);
}

/** A genuine primary photo does not erase sample provenance in secondary views. */
function sample_artwork_has_sample_media(PDO $pdo,int $studioId,int $artworkId):bool
{
    if($studioId<1||$artworkId<1)return false;
    $q=$pdo->prepare('SELECT i.storage_path FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=? AND a.id=?');
    $q->execute([$studioId,$artworkId]);
    while(($path=$q->fetchColumn())!==false){if(sample_media_path_is_sample((string)$path))return true;}
    return false;
}

/** Resolve historical example identity without changing a subscriber's record. */
function sample_artwork_is_sample(array $artwork,?PDO $pdo=null):bool
{
    if(!empty($artwork['is_sample']))return true;
    foreach($artwork['images']??[] as $image)if(sample_media_path_is_sample((string)($image['storage_path']??'')))return true;
    if(sample_media_path_is_sample((string)($artwork['primary_image']??'')))return true;
    if((int)($artwork['studio_id']??0)<1||(int)($artwork['id']??0)<1)return false;
    if($pdo===null&&function_exists('db'))$pdo=db();
    return $pdo instanceof PDO&&sample_artwork_has_sample_media($pdo,(int)$artwork['studio_id'],(int)$artwork['id']);
}
