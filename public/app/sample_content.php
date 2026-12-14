<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/signup_policy.php';
require_once __DIR__.'/signup_samples.php';
require_once __DIR__.'/sample_benchmark.php';

/** Conversion cannot relabel bundled examples or byte-identical internal copies as original art. */
function sample_artwork_images_are_original(PDO $pdo,int $studioId,int $artworkId):bool
{
    $q=$pdo->prepare('SELECT i.storage_path,i.image_role FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=? AND a.id=?');
    $q->execute([$studioId,$artworkId]);$images=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$images)return false;
    $primary=false;
    foreach($images as $image){
        $path=(string)$image['storage_path'];
        if(sample_media_path_is_sample($path))return false;
        try{$file=media_absolute_path($path);}catch(InvalidArgumentException){return false;}
        if(!is_file($file)||!is_readable($file))return false;
        if($image['image_role']==='primary')$primary=true;
    }
    return $primary;
}

function sample_content_setting_key(int $studioId):string
{
    return is_array(studio_setting($studioId,'signup_state'))?'signup_state':'sample_content_state';
}
function sample_content_state(array $user):?array
{
    if(($user['account_kind']??'artist')!=='artist')return null;
    $state=studio_setting((int)$user['studio_id'],sample_content_setting_key((int)$user['studio_id']));
    return is_array($state)?$state:['version'=>1,'stage'=>5,'options'=>['samples'=>false,'currency'=>$user['currency_code']??'USD'],'maps'=>[]];
}
function signup_is_seed_record(int $studioId,string $table,int $id):bool
{
    $state=studio_setting($studioId,sample_content_setting_key($studioId));
    return is_array($state)&&in_array($id,array_values($state['maps'][$table]??[]),true);
}
function sample_content_enforce_access(array $user,string $page):void
{
    if($page==='signup-samples'){
        if(($user['account_kind']??'artist')!=='artist'){http_response_code(403);exit('Sample content is for an artist studio.');}
        signup_manage_samples($user);
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST' && $page==='artwork'){
        $art=get_artwork((int)$user['studio_id'],(int)($_GET['id']??0));
        if(is_array($art) && sample_artwork_is_sample($art) && !showcase_sample_publication_allowed((int)$user['studio_id']) && in_array($_POST['record_section']??'',['publish','visibility'],true)){
            flash('notice','This is sample content. Add your own artwork before publishing.');
            redirect(url('artwork',['id'=>$art['id']]));
        }
    }
}
function sample_content_presence(array $user,array $state):array
{
    $examples=json_decode((string)file_get_contents(__DIR__.'/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);
    $total=0;$missing=false;
    foreach(['artworks','contacts','gallery_inquiries','private_prices','sales','lookbooks'] as $table){
        $ids=array_values(array_unique(array_map('intval',$state['maps'][$table]??[])));
        $present=0;
        if($ids){
            $sampleCount=$table==='artworks'?'SUM(CASE WHEN is_sample=1 THEN 1 ELSE 0 END)':'COUNT(*)';
            $q=db()->prepare('SELECT COUNT(*) present,'.$sampleCount.' samples FROM `'.$table.'` WHERE studio_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
            $q->execute([(int)$user['studio_id'],...$ids]);$row=$q->fetch();
            $present=(int)$row['present'];$total+=(int)$row['samples'];
        }
        if($present<count($examples['rows'][$table]))$missing=true;
    }
    if($total>0&&(int)($state['website_sample_version']??0)<(int)$examples['website_version'])$missing=true;
    if($total<1)return ['has_samples'=>false,'missing'=>$missing,'removable'=>0,'kept_artworks'=>0];
    $plan=sample_removal_plan(db(),(int)$user['studio_id'],$state);
    return ['has_samples'=>true,'missing'=>$missing,'removable'=>array_sum(array_map('count',$plan['removed'])),'kept_artworks'=>count($plan['kept']['artworks'])];
}

function sample_content_controls(string $page,array $presence):void
{
    $returnTo=$page==='dashboard'?'dashboard':'artworks';
    echo '<div class="sample-content-actions">';
    if(($presence['removable']??($presence['has_samples']?1:0))>0){
        echo '<form method="post" action="'.h(url('signup-samples')).'" data-signup-sample-clear data-sample-retained="'.(int)($presence['kept_artworks']??0).'" data-sample-removable="'.(int)($presence['removable']??0).'">'.csrf_field().'<input type="hidden" name="action" value="remove"><input type="hidden" name="return_to" value="'.$returnTo.'"><button class="button button--secondary" type="submit">Remove sample content</button></form>';
    }
    if(!$presence['has_samples']||$presence['missing']){
        echo '<form method="post" action="'.h(url('signup-samples')).'">'.csrf_field().'<input type="hidden" name="action" value="restore"><input type="hidden" name="return_to" value="'.$returnTo.'"><button class="button button--secondary" type="submit">'.($presence['has_samples']?'Restore missing sample content':'Add sample content').'</button></form>';
    }
    if($presence['has_samples'])echo '<a class="button button--secondary" href="'.h(url('artwork-new')).'">Add my own artwork</a>';
    echo '</div>';
}

/**
 * The owner's private product-film demo (a verified demo_studio_binding: registry entry, internal_test_demo,
 * active test account, test-only payments) shows its works as the artist's own: no Sample content card and
 * no "Sample artwork" row label. Display only. is_sample and every sample rule (limits, paperwork, Lookbooks,
 * website, payments) stay exactly as they are. The benchmark and showcase Studios never bind, so they keep their marks.
 */
function sample_marks_hidden(int $studioId):bool
{
    return $studioId>0&&function_exists('demo_studio_binding')&&demo_studio_binding($studioId)!==null;
}

function signup_sample_notice(array $user):void
{
    if(($user['account_kind']??'artist')!=='artist')return;
    if(sample_benchmark_is((int)$user['studio_id']))return;
    if(sample_marks_hidden((int)$user['studio_id']))return;
    $state=sample_content_state($user);if(!$state||!user_can($user,'studio.manage'))return;
    $page=(string)($_GET['page']??'dashboard');
    if($page!=='dashboard')return;
    $presence=sample_content_presence($user,$state);
    echo '<section class="record-panel"><h2>Sample content '.field_help('Add, remove or restore the example studio here. Removing sample content keeps your own records, website writing and any sample artwork you customized. Restore missing sample content is shown only when examples are missing.','How do I manage the samples?').'</h2><p>'.($presence['has_samples']?'Your studio contains sample content. To clear the untouched examples, choose Remove sample content. Your own records, website writing and any sample artwork you customized are kept.':'Explore a complete studio with artworks, people, messages, offers, sales, Lookbooks and a full sample website with page text and photographs. You can remove the examples here whenever you are ready.').'</p>';
    sample_content_controls($page,$presence);echo '</section>';
}

function signup_manage_samples(array $user):never
{
    require_capability($user,'studio.manage');$sid=(int)$user['studio_id'];
    if(sample_benchmark_is($sid)){
        flash('notice','Sample content is managed directly in this benchmark studio.');
        redirect(url('dashboard'));
    }
    $state=sample_content_state($user);$pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        verify_csrf();
        if(($_POST['action']??'')==='restore'){
            try{signup_restore_samples($user);flash('success','Sample content added: artworks, people, messages, offers, sales and Lookbooks. Your existing content was kept. Nothing was published.');}
            catch(Throwable $e){error_log('Sample restoration: '.$e->getMessage());flash('error','Sample content could not be added. Nothing was changed. Please try again.');}
            redirect(url(($_POST['return_to']??'')==='artworks'?'artworks':'dashboard'));
        }
        if(($_POST['action']??'')==='remove'){
            try{
                $result=sample_content_remove($user,($_POST['confirm_sample_delete']??'')==='1');
                $kept=count($result['kept']['artworks']);
                $removed=array_sum(array_map('count',$result['removed']));
                flash('success',($removed>0?'Unchanged sample records removed. ':'No unchanged sample records could be safely removed. ').($kept>0?$kept.' artwork'.($kept===1?' was':'s were').' kept. ':'').'Your website writing, design and photographs were kept.');
            }catch(Throwable $e){error_log('Sample cleanup: '.$e->getMessage());flash('error',$e instanceof InvalidArgumentException?$e->getMessage():'Samples could not be changed safely. Nothing was removed.');}
            redirect(url(($_POST['return_to']??'')==='dashboard'?'dashboard':'artworks'));
        }
        $pdo->beginTransaction();
        try{
            $pdo->prepare('SELECT id FROM studios WHERE id=? FOR UPDATE')->execute([$sid]);$state=sample_content_state($user);
            if(($_POST['action']??'')==='convert'){
                $id=(int)($_POST['artwork_id']??0);$art=get_artwork($sid,$id);
                if(empty($art['is_sample']))throw new InvalidArgumentException('Choose a sample artwork.');
                foreach(['sales','private_prices','gallery_inquiries','artwork_interests'] as $table){
                    $q=$pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE studio_id=? AND artwork_id=?");$q->execute([$sid,$id]);
                    if((int)$q->fetchColumn())throw new InvalidArgumentException('This example has sales or collector history. Add your own work as a new artwork so it starts with a clean history.');
                }
                if(!sample_artwork_images_are_original($pdo,$sid,$id))throw new InvalidArgumentException('Replace all sample pictures with your own artwork before converting this record.');
                $pdo->prepare("UPDATE artworks SET is_sample=0,record_status='draft',public_site_visible=0,published_at=NULL,availability_status='not_set',updated_at=? WHERE id=? AND studio_id=?")->execute([gmdate('Y-m-d H:i:s'),$id,$sid]);
                $pdo->commit();flash('success','This is now your own artwork. It stays private until you publish it.');redirect(url('artwork',['id'=>$id]));
            }
            throw new InvalidArgumentException('Choose an available sample action. Nothing was changed.');
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('Sample management: '.$e->getMessage());flash('error',$e instanceof InvalidArgumentException?$e->getMessage():'Samples could not be changed safely. Nothing was removed.');redirect(url('artworks'));}
    }
    redirect(url('artworks'));
}
