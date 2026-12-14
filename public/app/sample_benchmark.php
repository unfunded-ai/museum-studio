<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';
require_once __DIR__.'/demo_studio.php';

function sample_benchmark_is(int $studioId):bool
{
    return $studioId>0&&function_exists('config')&&$studioId===(int)config('signup_sample_benchmark_studio_id',0);
}
function protected_account_info(int $studioId):?array
{
    if($studioId<1||!function_exists('config'))return null;
    if(sample_benchmark_is($studioId))return [
        'kind'=>'sample_benchmark',
        'label'=>'Sample benchmark',
        'owner_operator_id'=>(string)config('signup_sample_benchmark_owner_operator_id',''),
    ];
    $showcaseIds=config('signup_showcase_studio_ids',[]);
    if(!is_array($showcaseIds))$showcaseIds=[];
    $showcaseIds=array_values(array_unique(array_filter(array_map(static fn($id)=>(int)$id,$showcaseIds),static fn($id)=>$id>0)));
    if(!in_array($studioId,$showcaseIds,true))return null;
    return [
        'kind'=>'showcase_website',
        'label'=>'Showcase website',
        'owner_operator_id'=>(string)config('signup_showcase_owner_operator_id',''),
    ];
}
/** The configured original benchmark and showcase Studios retain public samples. */
function showcase_sample_publication_allowed(int $studioId):bool
{
    return in_array(protected_account_info($studioId)['kind']??'',['sample_benchmark','showcase_website'],true)
        ||demo_studio_binding($studioId)!==null;
}
function protected_account_owner_allowed(int $studioId,string $operatorId):bool
{
    $protection=protected_account_info($studioId);
    if($protection===null)return true;
    $owner=$protection['owner_operator_id'];
    return $owner!==''&&hash_equals($owner,$operatorId);
}
function protected_account_lifecycle_change_allowed(int $studioId,string $operatorId):bool
{
    $protection=protected_account_info($studioId);
    if($protection===null)return true;
    if($protection['kind']==='showcase_website')return false;
    return protected_account_owner_allowed($studioId,$operatorId);
}
function protected_account_session_allowed(int $studioId,array $session):bool
{
    if(protected_account_info($studioId)===null)return true;
    $grant=$session['mm_owner_access']??[];
    return (int)($grant['studio_id']??0)===$studioId
        &&(int)($grant['user_id']??0)>0
        &&(int)($grant['user_id']??0)===(int)($session['user_id']??0)
        &&(int)($grant['expires_at']??0)>=time()
        &&protected_account_owner_allowed($studioId,(string)($grant['operator_id']??''));
}
function protected_account_require_operator(PDO $pdo,string $accountId,string $operatorId):void
{
    $q=$pdo->prepare('SELECT studio_id FROM account_lifecycle WHERE account_id=?');$q->execute([$accountId]);
    if(!protected_account_owner_allowed((int)$q->fetchColumn(),$operatorId))throw new InvalidArgumentException('Only the designated owner may edit this protected Studio.');
}
function protected_account_require_lifecycle_change(PDO $pdo,string $accountId,string $operatorId):void
{
    $q=$pdo->prepare('SELECT studio_id FROM account_lifecycle WHERE account_id=?');$q->execute([$accountId]);
    $studioId=(int)$q->fetchColumn();
    if(!protected_account_lifecycle_change_allowed($studioId,$operatorId)){
        $label=protected_account_info($studioId)['label']??'Protected Studio';
        throw new InvalidArgumentException($label.' protection prevents deletion or account reclassification.');
    }
}
function protected_account_require_internal_reclassification(PDO $pdo,string $accountId):void
{
    $q=$pdo->prepare('SELECT studio_id FROM account_lifecycle WHERE account_id=?');$q->execute([$accountId]);
    $protection=protected_account_info((int)$q->fetchColumn());
    if(($protection['kind']??'')==='showcase_website')throw new InvalidArgumentException($protection['label'].' protection prevents account reclassification.');
}
function protected_account_add_fields(array $account,int $studioId):array
{
    $protection=protected_account_info($studioId);
    $account['is_sample_benchmark']=$protection!==null&&$protection['kind']==='sample_benchmark';
    $account['is_showcase_website']=$protection!==null&&$protection['kind']==='showcase_website';
    if($protection!==null){
        $account['protected_account_kind']=$protection['kind'];
        $account['protected_account_label']=$protection['label'];
        $account['protected_owner_operator_id']=$protection['owner_operator_id'];
        if($protection['kind']==='sample_benchmark')$account['benchmark_owner_operator_id']=$protection['owner_operator_id'];
    }
    return $account;
}
function sample_benchmark_owner_allowed(int $studioId,string $operatorId):bool
{
    return protected_account_owner_allowed($studioId,$operatorId);
}
function sample_benchmark_session_allowed(int $studioId,array $session):bool
{
    return protected_account_session_allowed($studioId,$session);
}
function sample_benchmark_require_operator(PDO $pdo,string $accountId,string $operatorId):void
{
    protected_account_require_operator($pdo,$accountId,$operatorId);
}
