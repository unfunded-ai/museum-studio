<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function microsite_slug_normalize(string $slug):string
{
    $slug=strtolower(trim($slug));
    if(in_array($slug,['manager','manage','webdisk','cpcontacts','cpcalendars','whm','smtp','imap','pop','ns','origin','preview','send','pay','link','sip','lyncdiscover','msoid'],true))throw new InvalidArgumentException('That address is reserved for Museum.Studio. Please choose another.');
    if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$slug)||in_array($slug,['www','studio','gallery','support','admin','api','app','mail','email','ftp','cpanel','webmail','autodiscover','autoconfig','staging','test','dev','status','cdn','assets','static','billing','checkout','account','accounts','login','signup','help','museum','blog','shop','ns1','ns2'],true))throw new InvalidArgumentException('Choose an available artist address using letters, numbers and hyphens.');
    return $slug;
}
function microsite_domains_ensure_schema(PDO $pdo):void
{
    $id=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS microsite_slug_history (slug VARCHAR(63) PRIMARY KEY, studio_id BIGINT NOT NULL, created_at VARCHAR(30) NOT NULL)");
    microsite_release_former_addresses_once($pdo);
}
/** Owner decision 3 Oct 2026: when an artist changes their web address the old one is released at once. No reservation, no redirect.
 *  This removes names that were held back before that rule. It only touches a studio that still has a website under a different
 *  name, so the name kept after an account deletion (no website row) is left alone. Safe to run any number of times. */
function microsite_release_former_addresses(PDO $pdo):int
{
    $q=$pdo->prepare('DELETE FROM microsite_slug_history WHERE EXISTS (SELECT 1 FROM microsite_sites ms WHERE ms.studio_id=microsite_slug_history.studio_id AND ms.slug<>microsite_slug_history.slug)');$q->execute();return $q->rowCount();
}
function microsite_release_former_addresses_once(PDO $pdo):void
{
    static $done=null;$done??=new WeakMap();if(isset($done[$pdo])||$pdo->inTransaction())return;
    try{
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'&&function_exists('apply_versioned_migration')&&function_exists('ensure_migration_ledger')){
            ensure_migration_ledger($pdo);
            apply_versioned_migration($pdo,'0038_release_former_addresses',['DELETE FROM microsite_slug_history WHERE EXISTS (SELECT 1 FROM microsite_sites ms WHERE ms.studio_id=microsite_slug_history.studio_id AND ms.slug<>microsite_slug_history.slug)']);
        }else microsite_release_former_addresses($pdo);
        $done[$pdo]=true;
    }catch(PDOException){/* the websites table is not there yet; try again on a later call */}
}
function microsite_slug_available(PDO $pdo,string $slug,int $studioId=0):bool
{
    if(!$pdo->inTransaction())microsite_domains_ensure_schema($pdo);$slug=microsite_slug_normalize($slug);
    foreach(['microsite_sites','microsite_slug_history'] as $table){$q=$pdo->prepare("SELECT studio_id FROM $table WHERE slug=:slug");$q->execute(['slug'=>$slug]);$id=$q->fetchColumn();if($id!==false&&(int)$id!==$studioId)return false;}return true;
}
/** Reserve current and retired addresses in one unique namespace; caller owns transaction. */
function microsite_reserve_slug(PDO $pdo,string $slug,int $studioId):void
{
    $slug=microsite_slug_normalize($slug);
    try{$q=$pdo->prepare('INSERT INTO microsite_slug_history (slug,studio_id,created_at) VALUES (:slug,:studio,:at)');$q->execute(['slug'=>$slug,'studio'=>$studioId,'at'=>gmdate('c')]);}
    catch(PDOException $e){$q=$pdo->prepare('SELECT studio_id FROM microsite_slug_history WHERE slug=:slug');$q->execute(['slug'=>$slug]);if((int)$q->fetchColumn()!==$studioId)throw new InvalidArgumentException('That artist address is already taken. Please choose another.',0,$e);}
}
