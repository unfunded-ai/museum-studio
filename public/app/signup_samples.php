<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_removal.php';

/** Only catalogue order is read from the explicitly configured fictional benchmark.
 * Copy no tenant content, credentials or contact details. Existing studios keep their order.
 */
function signup_sample_order(PDO $pdo,array $rows):array
{
    $benchmarkId=(int)config('signup_sample_benchmark_studio_id',0);
    if($benchmarkId<1)return $rows;
    $q=$pdo->prepare('SELECT slug FROM artworks WHERE studio_id=? AND deleted_at IS NULL ORDER BY CASE WHEN sort_order=0 THEN 1 ELSE 0 END,sort_order,created_at DESC,id DESC');
    $q->execute([$benchmarkId]);$slugs=$q->fetchAll(PDO::FETCH_COLUMN);
    $expected=array_column($rows,'slug');
    // Retain the approved package if the benchmark is absent or being rebuilt.
    if(count($slugs)!==count($expected)||count(array_unique($slugs))!==count($slugs)||array_diff($expected,$slugs))return $rows;
    $positions=array_flip($slugs);
    foreach($rows as &$row)$row['sort_order']=$positions[$row['slug']]+1;
    unset($row);return $rows;
}

/** Caller owns the transaction and locks the new studio; no filesystem side effects. */
function signup_seed_stage(PDO $pdo,array $user,array &$state,int $stage):void
{
    $data=json_decode((string)file_get_contents(__DIR__.'/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);
    if($stage===1)$data['rows']['artworks']=signup_sample_order($pdo,$data['rows']['artworks']);
    $data=signup_personalize($data,$user['display_name']);$sid=(int)$user['studio_id'];
    $maps=$state['maps']??[];$created=[];
    $maps['studios'][6]=$sid;$maps['users'][7]=(int)$user['id'];
    $map=static function(string $table,mixed $id)use(&$maps):mixed{
        if($id===null)return null;
        if(!isset($maps[$table][(int)$id]))throw new RuntimeException('Sample reference could not be prepared.');
        return $maps[$table][(int)$id];
    };
    $tables=$stage===1?['artworks','artwork_images']:['contacts','private_prices','sales','gallery_inquiries','lookbooks','lookbook_items','artwork_interests','artwork_history'];
    $foreign=['studio_id'=>'studios','user_id'=>'users','owner_user_id'=>'users','created_by_user_id'=>'users','artwork_id'=>'artworks','contact_id'=>'contacts','lookbook_id'=>'lookbooks','private_price_id'=>'private_prices'];
    foreach($tables as $table)foreach($data['rows'][$table] as $row){
        if(isset($row['lookbook_id'],$maps['lookbooks'][(int)$row['lookbook_id']])&&!empty($state['sample_retained']['lookbooks'][(int)$maps['lookbooks'][(int)$row['lookbook_id']]]))continue;
        if(isset($row['artwork_id'],$maps['artworks'][(int)$row['artwork_id']])){
            if(!empty($state['sample_retained']['artworks'][(int)$maps['artworks'][(int)$row['artwork_id']]]))continue;
            $own=$pdo->prepare('SELECT 1 FROM artworks WHERE id=? AND studio_id=? AND is_sample=0');
            $own->execute([(int)$maps['artworks'][(int)$row['artwork_id']],$sid]);
            if($own->fetchColumn())continue;
        }
        $old=$row['id']??null;unset($row['id']);
        if($old!==null && isset($maps[$table][(int)$old])){
            $existingId=(int)$maps[$table][(int)$old];
            $sql=match($table){
                'artwork_images'=>'SELECT i.id FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE i.id=? AND a.studio_id=?',
                'lookbook_items'=>'SELECT i.id FROM lookbook_items i JOIN lookbooks l ON l.id=i.lookbook_id WHERE i.id=? AND l.studio_id=?',
                default=>'SELECT id FROM `'.$table.'` WHERE id=? AND studio_id=?',
            };
            $existing=$pdo->prepare($sql);$existing->execute([$existingId,$sid]);
            if($existing->fetchColumn())continue;
        }
        foreach($foreign as $key=>$target)if(array_key_exists($key,$row))$row[$key]=$map($target,$row[$key]);
        if($table==='lookbook_items'){
            $existing=$pdo->prepare('SELECT 1 FROM lookbook_items WHERE lookbook_id=? AND artwork_id=?');
            $existing->execute([$row['lookbook_id'],$row['artwork_id']]);
            if($existing->fetchColumn())continue;
        }
        foreach(['represented_artist_id','current_location_id','wall_view_id'] as $key)if(!empty($row[$key]))throw new RuntimeException('Sample has an unexpected external reference.');
        if(isset($row['public_token']))$row['public_token']=studio_token();
        if(isset($row['sale_uuid']))$row['sale_uuid']=uuid_v4();
        if(isset($row['currency_code']))$row['currency_code']=$state['options']['currency'];
        if($table==='artworks'){
            $row['inventory_id']=next_inventory_id($pdo,$sid);
            $row['is_sample']=1;$row['ai_status']='reference_record';$row['record_status']='draft';$row['public_site_visible']=0;$row['published_at']=null;
            $row['seo_title']=$row['title'].'  -  '.$user['display_name'];
            $row['internal_notes']='Sample artwork. Replace with your own work before publishing.';
        }
        if($table==='contacts'){$row['newsletter_consent']=0;$row['personal_updates']=0;}
        if($table==='lookbooks'){
            $row['contact_name']=$user['display_name'];$row['contact_email']='';$row['contact_phone']='';$row['status']='draft';
            $row['cover_footer_text']='Sample collection  -  '.$user['display_name'];
        }
        if($table==='sales'){$row['sale_number']='SAMPLE-'.$sid.'-'.$old;$row['private_note']='Sample historical order. No payment was taken.';}
        $keys=array_keys($row);
        foreach($keys as $key)if(!preg_match('/^[a-z_][a-z0-9_]*$/D',$key))throw new RuntimeException('Invalid sample field.');
        $q=$pdo->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$keys).'`) VALUES ('.implode(',',array_fill(0,count($keys),'?')).')');
        $q->execute(array_values($row));if($old!==null){$maps[$table][(int)$old]=(int)$pdo->lastInsertId();$created[$table][]=(int)$pdo->lastInsertId();}
    }
    $state['maps']=$maps;
    // Capture only newly inserted records, after their child images/items exist.
    // Never bless an existing edited or legacy record as an untouched example.
    foreach(SAMPLE_REMOVAL_TABLES as $table)foreach($created[$table]??[] as $id){
        $state['sample_baselines'][$table][$id]=sample_record_fingerprint($pdo,$sid,$table,$id);
    }
}

/** Repeatable restoration: add missing examples without replacing existing records. */
function signup_restore_samples(array $user):void
{
    if(($user['account_kind']??'artist')!=='artist')throw new InvalidArgumentException('Sample content is for an artist studio.');
    require_capability($user,'studio.manage');
    $pdo=db();$sid=(int)$user['studio_id'];$pdo->beginTransaction();
    try{
        $pdo->prepare('SELECT id FROM studios WHERE id=? FOR UPDATE')->execute([$sid]);
        $state=sample_content_state($user);
        if(!$state || (int)$state['stage']!==5)throw new InvalidArgumentException('Finish setting up your studio before adding sample content.');
        microsite_ensure($pdo,$sid,['artist_name'=>$user['display_name']]);
        $previousArtworkMap=$state['maps']['artworks']??[];
        $previousWebsiteVersion=(int)($state['website_sample_version']??0);
        $state['options']['samples']=true;
        signup_seed_stage($pdo,$user,$state,1);
        signup_seed_stage($pdo,$user,$state,2);
        $site=microsite_get($pdo,$sid);
        if($site){
            // Build a reference draft, then retain the artist's current design and writing.
            $legacy=microsite_validate_draft($pdo,$sid,signup_sample_website_draft($pdo,$user,$state,true));
            signup_seed_website($pdo,$user,$state);
            $example=microsite_get($pdo,$sid)['draft'];
            $draft=$site['draft'];
            $replaced=[];
            foreach($previousArtworkMap as $original=>$oldId)if(isset($state['maps']['artworks'][$original]))$replaced[(int)$oldId]=(int)$state['maps']['artworks'][$original];
            $repair=function(mixed $value)use(&$repair,$replaced):mixed{
                if(!is_array($value))return $value;
                if(($value['kind']??'')==='artwork'&&isset($replaced[(int)($value['id']??0)]))$value['id']=$replaced[(int)$value['id']];
                foreach($value as $key=>$item){if($key==='artwork_ids')$value[$key]=array_map(fn($id)=>$replaced[(int)$id]??$id,$item);elseif(is_array($item))$value[$key]=$repair($item);}
                return $value;
            };
            $draft=signup_filter_converted_sample_links($pdo,$sid,$state,$repair($draft));
            $defaults=microsite_normalize_snapshot(microsite_default_draft(['artist_name'=>$user['display_name']]));
            if($draft==$defaults)$draft=$example;
            // Only replace settings that still exactly match the old generated template.
            if($draft['settings']==$legacy['settings'])$draft['settings']=$example['settings'];
            // Older sample sets missed the footer when another design setting had changed.
            // Fill only missing profiles during that upgrade; retain artists' own URLs.
            if($previousWebsiteVersion<3)foreach($example['settings']['social_links'] as $network=>$url){
                if(trim((string)($draft['settings']['social_links'][$network]??''))==='')$draft['settings']['social_links'][$network]=$url;
            }
            if($draft['navigation']==$legacy['navigation'])$draft['navigation']=$example['navigation'];
            // Reading a pre-Press snapshot supplies this exact hidden placeholder.
            // Upgrade it only during explicit sample restoration; retain edited Press pages.
            if($previousWebsiteVersion<4 && $draft['pages']['press']===microsite_press_page()){
                $draft['pages']['press']=$example['pages']['press'];
                foreach($draft['navigation'] as &$item)if($item['page']==='press')$item['visible']=true;
                unset($item);
            }
            foreach($example['pages'] as $key=>$page){
                if(empty($draft['pages'][$key]['content'])||$draft['pages'][$key]['content']==$defaults['pages'][$key]['content']){$draft['pages'][$key]['content']=$page['content'];continue;}
                $byId=[];foreach($page['content']??[] as $block)$byId[$block['props']['id']??'']=$block;
                $oldById=[];foreach($legacy['pages'][$key]['content']??[] as $block)$oldById[$block['props']['id']??'']=$block;
                $seen=[];$hasSampleSection=false;
                foreach($draft['pages'][$key]['content'] as &$block){
                    $id=$block['props']['id']??'';$seen[$id]=true;$original=$byId[$id]??null;$old=$oldById[$id]??null;
                    if(!$original || ($original['type']??'')!==($block['type']??''))continue;
                    $hasSampleSection=true;
                    // Removal clears these links. Restore only an empty link on an existing sample section.
                    foreach(['media','artwork_ids'] as $field)if(empty($block['props'][$field])&&!empty($original['props'][$field]))$block['props'][$field]=$original['props'][$field];
                    // Repair the former painting substitution and shortened copy, not personal edits.
                    foreach(['media','body','alt','caption'] as $field)if(array_key_exists($field,$original['props'])&&$old&&($block['props'][$field]??null)==($old['props'][$field]??null))$block['props'][$field]=$original['props'][$field];
                }unset($block);
                if($hasSampleSection)foreach($byId as $id=>$block)if(!isset($seen[$id]))$draft['pages'][$key]['content'][]=$block;
            }
            $draft=microsite_validate_draft($pdo,$sid,$draft);
            $pdo->prepare('UPDATE microsite_sites SET draft_json=?,revision=?,updated_at=? WHERE studio_id=?')->execute([microsite_json($draft),(int)$site['revision']+1,gmdate('Y-m-d H:i:s'),$sid]);
        }
        save_studio_setting($pdo,$sid,sample_content_setting_key($sid),$state);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function signup_sample_website_draft(PDO $pdo,array $user,array $state,bool $legacy=false):array
{
    $data=json_decode((string)file_get_contents(__DIR__.'/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);
    $draft=signup_personalize($data[$legacy?'legacy_draft':'draft'],$user['display_name']);
    if(!$legacy)$draft['settings']['social_links']=$data['draft']['settings']['social_links'];
    $remap=function(mixed $value)use(&$remap,$state):mixed{
        if(!is_array($value))return $value;
        if(($value['kind']??'')==='artwork')$value['id']=$state['maps']['artworks'][$value['id']];
        foreach($value as $k=>$v){if($k==='artwork_ids')$value[$k]=array_map(fn($id)=>$state['maps']['artworks'][$id],$v);elseif(is_array($v))$value[$k]=$remap($v);}
        return $value;
    };
    return microsite_normalize_snapshot(signup_filter_converted_sample_links($pdo,(int)$user['studio_id'],$state,$remap($draft)));
}

function signup_seed_website(PDO $pdo,array $user,array &$state):void
{
    if(!$state['options']['samples'])return;
    $data=json_decode((string)file_get_contents(__DIR__.'/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);
    foreach($data['website_images'] as $id=>$image){
        $source=dirname(__DIR__).'/'.$image['path'];
        if(!preg_match('~^assets/signup-samples/website-[a-f0-9]{32}\.png$~D',$image['path'])||!is_file($source)||hash_file('sha256',$source)!==$image['sha256'])throw new RuntimeException('A sample website photograph is unavailable.');
        $target=microsite_image_path((int)$user['studio_id'],$id);$dir=dirname($target);
        if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('The sample website photographs could not be prepared.');
        if(!is_file($target)&&!copy($source,$target))throw new RuntimeException('The sample website photograph could not be copied.');
        if(hash_file('sha256',$target)!==$image['sha256'])throw new RuntimeException('An existing website photograph must be preserved.');
    }
    $draft=signup_sample_website_draft($pdo,$user,$state);
    $draft=microsite_validate_draft($pdo,(int)$user['studio_id'],$draft);
    $pdo->prepare('UPDATE microsite_sites SET draft_json=?,revision=revision+1,updated_at=? WHERE studio_id=?')->execute([microsite_json($draft),gmdate('Y-m-d H:i:s'),$user['studio_id']]);
    $state['website_sample_snapshot']=$draft;
    $state['website_sample_version']=(int)$data['website_version'];
    $state['website_images']=array_keys($data['website_images']);
}

/** A converted private work is no longer an example that restoration may feature. */
function signup_filter_converted_sample_links(PDO $pdo,int $studioId,array $state,array $draft):array
{
    $ids=array_values($state['maps']['artworks']??[]);
    if(!$ids)return $draft;
    $q=$pdo->prepare('SELECT id FROM artworks WHERE studio_id=? AND is_sample=0 AND NOT (record_status=\'published\' AND public_site_visible=1 AND catalogue_status=\'active\') AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
    $q->execute([$studioId,...$ids]);$unavailable=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    $clean=function(mixed $value)use(&$clean,$unavailable):mixed{
        if(!is_array($value))return $value;
        if(($value['kind']??'')==='artwork'&&in_array((int)($value['id']??0),$unavailable,true))return null;
        foreach($value as $key=>$item){if($key==='artwork_ids')$value[$key]=array_values(array_diff($item,$unavailable));elseif(is_array($item))$value[$key]=$clean($item);}
        return $value;
    };
    return $clean($draft);
}
