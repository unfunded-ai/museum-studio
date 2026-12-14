<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

// Children precede parents. Only records inserted by sample seeding are candidates.
const SAMPLE_REMOVAL_TABLES=['artwork_history','artwork_interests','gallery_inquiries','sales','private_prices','lookbooks','artworks','contacts'];

function sample_record_fingerprint(PDO $pdo,int $sid,string $table,int $id):?string
{
    if(!in_array($table,SAMPLE_REMOVAL_TABLES,true))throw new InvalidArgumentException('Unknown sample record type.');
    $q=$pdo->prepare("SELECT * FROM `$table` WHERE studio_id=? AND id=? FOR UPDATE");$q->execute([$sid,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    // Include owned children: changing/removing/reordering an image or Lookbook
    // item protects its parent even if no record-history event was written.
    $children=[];
    if($table==='artworks'||$table==='lookbooks'){
        $sql=$table==='artworks'?'SELECT * FROM artwork_images WHERE artwork_id=? ORDER BY id FOR UPDATE':'SELECT * FROM lookbook_items WHERE lookbook_id=? ORDER BY artwork_id FOR UPDATE';
        $q=$pdo->prepare($sql);$q->execute([$id]);$children=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256',json_encode([$row,$children],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}

/** Fail closed: no original fingerprint means no permission to bulk-delete. */
function sample_removal_plan(PDO $pdo,int $sid,array $state):array
{
    $remove=[];$present=[];
    foreach(SAMPLE_REMOVAL_TABLES as $table){
        $remove[$table]=[];$present[$table]=[];
        foreach(array_unique(array_map('intval',array_values($state['maps'][$table]??[]))) as $id){
            $fingerprint=sample_record_fingerprint($pdo,$sid,$table,$id);
            if($fingerprint===null)continue;
            $present[$table][]=$id;
            $original=$state['sample_baselines'][$table][$id]??null;
            if(is_string($original)&&hash_equals($original,$fingerprint)&&empty($state['sample_retained'][$table][$id]))$remove[$table][]=$id;
        }
    }
    // Use the actual schema so a new dependent table cannot silently acquire
    // ON DELETE CASCADE / SET NULL data loss. Unknown children protect parents.
    $q=$pdo->query("SELECT TABLE_NAME,CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION");
    $constraints=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $fk){
        if(!in_array($fk['REFERENCED_TABLE_NAME'],SAMPLE_REMOVAL_TABLES,true))continue;
        foreach(['TABLE_NAME','COLUMN_NAME','REFERENCED_TABLE_NAME','REFERENCED_COLUMN_NAME'] as $key)if(!preg_match('/^[a-zA-Z0-9_]+$/D',$fk[$key]))throw new RuntimeException('Unsafe schema identifier.');
        $key=$fk['TABLE_NAME'].':'.$fk['CONSTRAINT_NAME'];$constraints[$key][]=$fk;
    }
    if($constraints===[])throw new RuntimeException('Sample cleanup cannot verify record dependencies.');
    do{
        $changed=false;
        foreach($constraints as $columns){
            $child=$columns[0]['TABLE_NAME'];$parent=$columns[0]['REFERENCED_TABLE_NAME'];
            if($remove[$parent]===[])continue;
            $join=implode(' AND ',array_map(static fn($fk)=>'c.`'.$fk['COLUMN_NAME'].'`=p.`'.$fk['REFERENCED_COLUMN_NAME'].'`',$columns));
            $slots=implode(',',array_fill(0,count($remove[$parent]),'?'));
            $identity=match($child){'artwork_images'=>'c.artwork_id','lookbook_items'=>'c.lookbook_id',default=>in_array($child,SAMPLE_REMOVAL_TABLES,true)?'c.id':'NULL'};
            $q=$pdo->prepare("SELECT p.id parent_id,$identity child_id FROM `$parent` p JOIN `$child` c ON $join WHERE p.studio_id=? AND p.id IN ($slots) FOR UPDATE");
            $q->execute([$sid,...$remove[$parent]]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $link){
                $safe=match($child){
                    'artwork_images'=>$parent==='artworks', // image paths/metadata covered by fingerprint
                    'lookbook_items'=>in_array((int)$link['child_id'],$remove['lookbooks'],true),
                    default=>in_array((int)$link['child_id'],$remove[$child]??[],true),
                };
                if(!$safe&&in_array((int)$link['parent_id'],$remove[$parent],true)){
                    $remove[$parent]=array_values(array_diff($remove[$parent],[(int)$link['parent_id']]));$changed=true;
                }
            }
        }
    }while($changed);
    $keep=[];foreach($present as $table=>$ids)$keep[$table]=array_values(array_diff($ids,$remove[$table]));
    return ['removed'=>$remove,'kept'=>$keep];
}

/** The route and integration/browser tests all use this same atomic operation. */
function sample_content_remove(array $user,bool $confirmed):array
{
    require_capability($user,'studio.manage');$sid=(int)$user['studio_id'];
    if(!$confirmed)throw new InvalidArgumentException('Confirm removing sample content first. Nothing was removed.');
    if(($user['account_kind']??'artist')!=='artist'||sample_benchmark_is($sid))throw new InvalidArgumentException('Sample cleanup is unavailable for this studio.');
    $pdo=db();$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT id FROM studios WHERE id=? FOR UPDATE');$q->execute([$sid]);
        if(!$q->fetchColumn())throw new InvalidArgumentException('Studio not found.');
        $state=sample_content_state($user);$plan=sample_removal_plan($pdo,$sid,$state);
        // Only newly adopted samples change ownership. An already-owned work
        // keeps every field, including its publication and availability states.
        foreach($plan['kept']['artworks'] as $id){
            $known=isset($state['sample_baselines']['artworks'][$id]);
            if($known){
                $pdo->prepare("UPDATE artworks SET record_status='draft',public_site_visible=0,published_at=NULL WHERE studio_id=? AND id=? AND is_sample=1")->execute([$sid,$id]);
            }
        }
        foreach(SAMPLE_REMOVAL_TABLES as $table){
            foreach($plan['removed'][$table] as $id){
                $pdo->prepare("DELETE FROM `$table` WHERE studio_id=? AND id=?")->execute([$sid,$id]);
                unset($state['sample_baselines'][$table][$id]);
            }
            // Retain provenance for remaining sample offers/history. Losing it
            // would turn fictional examples into apparently genuine records.
            foreach($state['maps'][$table]??[] as $original=>$id)if(!in_array((int)$id,$plan['kept'][$table],true))unset($state['maps'][$table][$original]);
            foreach($plan['kept'][$table] as $id)$state['sample_retained'][$table][$id]=true;
        }
        $state['options']['samples']=false;
        save_studio_setting($pdo,$sid,sample_content_setting_key($sid),$state);
        // Website writing, layout and photographs are independently authored.
        // Keep all photo files, including ones referenced by published/history
        // snapshots, and clear only links to artwork actually removed.
        $q=$pdo->prepare('SELECT studio_id FROM microsite_sites WHERE studio_id=? FOR UPDATE');$q->execute([$sid]);
        $site=microsite_get($pdo,$sid);$removed=$plan['removed']['artworks'];
        $clean=function(mixed $value)use(&$clean,$removed):mixed{
            if(!is_array($value))return $value;
            if(($value['kind']??'')==='artwork'&&in_array((int)($value['id']??0),$removed,true))return null;
            foreach($value as $key=>$item){if($key==='artwork_ids'&&is_array($item))$value[$key]=array_values(array_diff($item,$removed));elseif(is_array($item))$value[$key]=$clean($item);}
            return $value;
        };
        if($site){$draft=$clean($site['draft']);if($draft!==$site['draft'])$pdo->prepare('UPDATE microsite_sites SET draft_json=?,revision=revision+1,updated_at=? WHERE studio_id=?')->execute([microsite_json($draft),gmdate('Y-m-d H:i:s'),$sid]);}
        $pdo->commit();return $plan;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
