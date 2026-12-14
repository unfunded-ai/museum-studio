<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function microsite_social_choices():array
{
    return [
        'instagram'=>['label'=>'Instagram','example'=>'https://www.instagram.com/yourname/','hosts'=>['instagram.com']],
        'threads'=>['label'=>'Threads','example'=>'https://www.threads.com/@yourname','hosts'=>['threads.com','threads.net']],
        'x'=>['label'=>'X (Twitter)','example'=>'https://x.com/yourname','hosts'=>['x.com','twitter.com']],
        'facebook'=>['label'=>'Facebook','example'=>'https://www.facebook.com/yourname','hosts'=>['facebook.com','m.facebook.com']],
    ];
}

/** Only direct HTTPS profile links; never embeds, scripts or redirect endpoints. */
function microsite_social_url(string $platform,mixed $value):string
{
    $choice=microsite_social_choices()[$platform]??null;
    if(!$choice||!is_string($value))throw new InvalidArgumentException('Enter a social profile link.');
    $value=trim($value);if($value==='')return '';
    $error='Enter a full HTTPS link to your '.$choice['label'].' profile, or leave it blank.';
    if(strlen($value)>500||preg_match('/[\x00-\x20\x7f\x22\x27\x3c\x3e\x5c]/',$value))throw new InvalidArgumentException($error);
    $url=parse_url($value);
    if(!is_array($url)||strtolower($url['scheme']??'')!=='https'||isset($url['user'])||isset($url['pass'])||isset($url['port']))throw new InvalidArgumentException($error);
    $host=strtolower($url['host']??'');if(str_starts_with($host,'www.'))$host=substr($host,4);
    if(!in_array($host,$choice['hosts'],true))throw new InvalidArgumentException($error);
    $path=rtrim($url['path']??'','/');$query='';
    if($platform==='facebook'&&$path==='/profile.php'){
        parse_str($url['query']??'',$params);$id=$params['id']??'';
        if(!is_string($id)||!preg_match('/^[0-9]{1,30}$/D',$id))throw new InvalidArgumentException($error);
        $query='?id='.$id;
    }else{
        $pattern=match($platform){
            'threads'=>'~^/@[a-zA-Z0-9._]{1,60}$~D',
            'x'=>'~^/[a-zA-Z0-9_]{1,50}$~D',
            'facebook'=>'~^/(?:[a-zA-Z0-9._-]{1,120}|(?:people|pages)/[a-zA-Z0-9._-]{1,120}/[0-9]{1,30})$~D',
            default=>'~^/[a-zA-Z0-9._-]{1,120}$~D'
        };
        if(!preg_match($pattern,$path))throw new InvalidArgumentException($error);
        $reserved=['accounts','login','logout','signup','intent','share','sharer','sharer.php','l.php','redirect','explore','search','home','reel','reels','p','stories','settings','i'];
        if(in_array(strtolower(ltrim($path,'/')),$reserved,true))throw new InvalidArgumentException($error);
    }
    // Share tracking and fragments are unnecessary for reaching the profile.
    return 'https://'.$host.$path.$query;
}

function microsite_social_links(mixed $value):array
{
    if(!is_array($value)||array_diff(array_keys($value),array_keys(microsite_social_choices())))throw new InvalidArgumentException('Choose one of the available social platforms.');
    $links=[];foreach(microsite_social_choices()as$key=>$choice)$links[$key]=microsite_social_url($key,$value[$key]??'');return $links;
}

function microsite_social_prefix(string $platform):string
{
    return ['instagram'=>'instagram.com/','threads'=>'threads.com/@','x'=>'x.com/','facebook'=>'facebook.com/'][$platform]??'';
}

/** Friendly form input; persisted snapshots still contain validated HTTPS URLs only. */
function microsite_social_input_url(string $platform,mixed $value):string
{
    if(!isset(microsite_social_choices()[$platform])||!is_string($value))throw new InvalidArgumentException('Enter your social handle or profile link.');
    $value=trim($value);if($value==='')return '';
    try{
    if(str_contains($value,':')||str_starts_with($value,'//'))return microsite_social_url($platform,$value);
    foreach(microsite_social_choices()[$platform]['hosts']as$host){
        if(str_starts_with(strtolower($value),$host.'/')||str_starts_with(strtolower($value),'www.'.$host.'/'))return microsite_social_url($platform,'https://'.$value);
    }
    if(str_starts_with($value,'@'))$value=substr($value,1);
    return microsite_social_url($platform,'https://'.microsite_social_prefix($platform).$value);
    }catch(InvalidArgumentException){throw new InvalidArgumentException('Enter a valid '.microsite_social_choices()[$platform]['label'].' handle or profile link, or leave it blank.');}
}

function microsite_social_input_value(string $platform,mixed $value):string
{
    try{$url=microsite_social_url($platform,$value);}catch(InvalidArgumentException){return '';}
    if($url==='')return '';
    $parts=parse_url($url);$value=ltrim($parts['path']??'','/');
    if($platform==='threads')$value=ltrim($value,'@');
    return $value.(isset($parts['query'])?'?'.$parts['query']:'');
}

/** Recheck stored links at the rendering boundary; invalid legacy values stay private. */
function microsite_social_items(array $settings):array
{
    $items=[];$links=is_array($settings['social_links']??null)?$settings['social_links']:[];
    foreach(microsite_social_choices()as$key=>$choice){
        try{$url=microsite_social_url($key,$links[$key]??'');}catch(InvalidArgumentException){continue;}
        if($url!=='')$items[]=['key'=>$key,'label'=>$choice['label'],'url'=>$url];
    }
    return $items;
}
