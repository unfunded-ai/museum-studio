<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_benchmark.php';
require_once __DIR__.'/signup_policy.php';

/** Sample previews require the studio's signed-in editor, never just a bearer URL. */
function sample_website_private_preview(int $studioId,bool $preview):bool
{
    $user=function_exists('current_user')?current_user():null;
    return $preview&&is_array($user)&&(int)($user['id']??0)>0&&(int)($user['studio_id']??0)===$studioId&&in_array($user['studio_role']??$user['role']??'',['owner','admin'],true);
}
function sample_website_examples_allowed(int $studioId,bool $preview):bool
{
    return showcase_sample_publication_allowed($studioId)||sample_website_private_preview($studioId,$preview);
}
function sample_website_state(int $studioId):array
{
    if(!function_exists('studio_setting'))return [];
    foreach(['signup_state','sample_content_state'] as $key){$state=studio_setting($studioId,$key);if(is_array($state))return $state;}
    return [];
}
function sample_website_photo_is_sample(int $studioId,string $id):bool
{
    return sample_media_file_is_sample(microsite_image_path($studioId,$id));
}
/** Known paragraphs are removed separately so an artist's added writing survives. */
function sample_website_public_snapshot(array $snapshot,array $studio,bool $preview=false):array
{
    $sid=(int)($studio['id']??0);
    if(sample_website_examples_allowed($sid,$preview))return $snapshot;
    $state=sample_website_state($sid);
    static $package=null;$package??=json_decode((string)file_get_contents(__DIR__.'/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);
    $names=array_unique(array_filter(['Alex Rowan',(string)($state['options']['display_name']??''),(string)($studio['display_name']??''),(string)($studio['name']??''),function_exists('studio_setting')?(string)studio_setting($sid,'public_artist_name',''):'']));
    $baselines=[];
    foreach($names as $name)foreach(['draft','legacy_draft'] as $key)if(isset($package[$key]))$baselines[]=signup_personalize($package[$key],$name);
    if(is_array($state['website_sample_snapshot']??null))$baselines[]=$state['website_sample_snapshot'];
    // The built-in default Press page is example content too, whether or not the sample studio was ever loaded.
    // The two example lines carry the artist name the studio had when the page was made; read it back so a later name change cannot let them through.
    $pressNames=array_merge($names,['']);
    foreach($snapshot['pages']['press']['content']??[] as $node)foreach(['quote'=>'/^(.+) makes work that rewards a second look\.$/su','title'=>'/^Inside (.+)\'s studio$/su'] as $key=>$pattern)if(is_string($node['props'][$key]??null)&&preg_match($pattern,trim($node['props'][$key]),$found))$pressNames[]=$found[1];
    if(function_exists('microsite_press_page'))foreach(array_unique($pressNames) as $name)$baselines[]=['pages'=>['press'=>microsite_press_page($name)]];
    $fields=['body','secondary_body','quote','summary','description','search_description','author','publication','date','title','url','alt','secondary_heading','venue','dates','caption','updated','file_detail','heading','mentions'];
    $known=[];
    $collect=function(array $data)use(&$collect,&$known,$fields):void{
        foreach($data as $key=>$value){if(is_array($value)){if($key==='mentions')foreach($value as $mention)if(is_string($mention))$known['mentions'][trim($mention)]=true;$collect($value);continue;}if(!is_string($value)||!in_array($key,$fields,true)||trim($value)==='')continue;
            if(in_array($key,['heading','secondary_heading'],true)&&in_array($value,['Selected work','Selected paintings','Material and method','Solo exhibitions','Group exhibitions','Inquiries and studio visits','Also written about in','Press kit','Exhibitions, collections and current work'],true))continue;
            foreach(preg_split('/\R+/u',trim($value))?:[] as $line)if(trim($line)!=='')$known[$key][trim($line)]=true;
        }
    };
    foreach($baselines as $base)$collect($base);
    $filter=function(array $data)use(&$filter,$known,$sid):array{
        if(($data['kind']??'')==='upload'&&isset($data['id'])&&sample_website_photo_is_sample($sid,(string)$data['id']))return [];
        $claim=false;foreach(['publication','quote','title','description','venue'] as $identity)if(isset($data[$identity])&&is_string($data[$identity])&&isset($known[$identity][trim($data[$identity])]))$claim=true;
        if(!empty($data['publication'])&&!isset($known['publication'][trim((string)$data['publication'])]))$claim=false;
        foreach($data as $key=>$value){
            if(!$claim&&!empty($data['publication'])&&in_array($key,['title','venue','author'],true))continue;
            if(in_array($key,['date','dates','updated','file_detail'],true)&&!$claim)continue;
            if(is_array($value)){if($key==='mentions')$value=array_values(array_filter($value,static fn($item)=>!is_string($item)||!isset($known['mentions'][trim($item)])));$data[$key]=$filter($value);continue;}
            if(is_string($value)&&isset($known[$key])){$parts=preg_split('/(\R+)/u',$value,-1,PREG_SPLIT_DELIM_CAPTURE)?:[];foreach($parts as &$part)if(isset($known[$key][trim($part)]))$part='';unset($part);$data[$key]=trim(implode('',$parts));}
        }
        return $data;
    };
    $original=$snapshot;$snapshot=$filter($snapshot);
    foreach($snapshot['pages']??[] as $page=>$data)foreach($data['content']??[] as $index=>$node){
        if($node===($original['pages'][$page]['content'][$index]??null))continue;
        $p=$node['props']??[];$meaningful=false;
        foreach(['body','secondary_body','quote','summary','description','publication','title','venue','caption'] as $key)if(trim((string)($p[$key]??''))!=='')$meaningful=true;
        foreach(['heading','secondary_heading'] as $key){$heading=trim((string)($p[$key]??''));if($heading!==''&&!in_array($heading,['Selected work','Selected paintings','Material and method','Solo exhibitions','Group exhibitions','Inquiries and studio visits','Also written about in','Press kit','Exhibitions, collections and current work'],true))$meaningful=true;}
        if(!empty($p['media'])||!empty($p['mentions'])||!empty($p['artwork_ids']))$meaningful=true;
        if(!$meaningful)$snapshot['pages'][$page]['content'][$index]['props']['hidden']=true;
    }
    foreach($snapshot['settings']['social_links']??[] as $key=>$link)if(is_string($link)&&preg_match('~^https://(?:instagram\.com/sample_artist|threads\.com/@sample_artist|x\.com/sample_artist|facebook\.com/sample_artist)/?$~D',$link))unset($snapshot['settings']['social_links'][$key]);
    return $snapshot;
}
