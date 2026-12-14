<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';

/** Private, immutable account bindings keep the owner's demo separate from customers. */
function demo_studio_registry():array
{
    $path=getenv('STUDIO_DEMO_CONFIG') ?: private_data_path('demo-studios.json');
    try {
        if(!is_file($path))return [];
        $value=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
        return is_array($value['studios']??null)?$value['studios']:[];
    }catch(Throwable){return [];}
}

function demo_studio_is_marked(int $studioId,?PDO $pdo=null):bool
{
    if($studioId<1)return false;
    try {
        if($pdo===null){if(!function_exists('db'))return false;$pdo=db();}
        $q=$pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='internal_test_demo'");
        $q->execute([$studioId]);
        return in_array($q->fetchColumn(),['true','1'],true);
    }catch(Throwable){return false;}
}

/** An incomplete demo binding must never select the platform's live credentials. */
function demo_studio_requires_test(int $studioId,?PDO $pdo=null):bool
{
    return $studioId>0&&(isset(demo_studio_registry()[(string)$studioId])||demo_studio_is_marked($studioId,$pdo));
}

function demo_studio_binding(int $studioId,?PDO $pdo=null):?array
{
    $binding=demo_studio_registry()[(string)$studioId]??null;
    if(!is_array($binding)||!is_string($binding['account_id']??null)||$binding['account_id']==='')return null;
    if(function_exists('config')){
        if($studioId===(int)config('signup_sample_benchmark_studio_id',0)
            ||in_array($studioId,array_map('intval',(array)config('signup_showcase_studio_ids',[])),true))return null;
    }
    try {
        if($pdo===null){if(!function_exists('db'))return null;$pdo=db();}
        if(!demo_studio_is_marked($studioId,$pdo))return null;
        $q=$pdo->prepare("SELECT account_id,is_test FROM account_lifecycle WHERE studio_id=? AND state='active'");
        $q->execute([$studioId]);$account=$q->fetch(PDO::FETCH_ASSOC);
        if(!$account||(int)$account['is_test']!==1||!hash_equals($binding['account_id'],(string)$account['account_id']))return null;
        foreach(['payment_connections'=>'environment'] as $table=>$column){
            $q=$pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE studio_id=? AND {$column}<>'test'");
            $q->execute([$studioId]);if((int)$q->fetchColumn()>0)return null;
        }
        return $binding;
    }catch(Throwable){return null;}
}
