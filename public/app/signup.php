<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/studio_hosts.php';
require_once __DIR__.'/signup_policy.php';
require_once __DIR__.'/signup_samples.php';

function signup_initialize(PDO $pdo,int $studioId,array $options):void
{
    $state=['version'=>1,'stage'=>1,'options'=>$options,'maps'=>[]];
    save_studio_setting($pdo,$studioId,'signup_state',$state);
    save_studio_setting($pdo,$studioId,'time_zone',studio_validate_timezone((string)($options['time_zone']??'UTC')));
    save_studio_setting($pdo,$studioId,'public_artist_name',$options['display_name']);
    save_studio_setting($pdo,$studioId,'profile_display_name',$options['display_name']);
    save_studio_setting($pdo,$studioId,'selling_currencies',$options['currencies']??[$options['currency']]);
    save_studio_setting($pdo,$studioId,'payment_preference',$options['payment']);
    save_studio_setting($pdo,$studioId,'payments_enabled',false);
    save_studio_setting($pdo,$studioId,'first_value_onboarding_status','pending');
    $country=preg_match('/^[A-Z]{2}$/D',(string)($options['country_code']??''))===1?(string)$options['country_code']:'US';
    $pdo->prepare('UPDATE studios SET country_code=?,currency_code=? WHERE id=?')->execute([$country,$options['currency'],$studioId]);
    // A second currency chosen at signup is only saved. It stays off the gallery until switched on in Settings, Selling.
    save_studio_setting($pdo,$studioId,'secondary_currency_code',(string)($options['secondary_currency']??''));
    save_studio_setting($pdo,$studioId,'secondary_currency_enabled',false);
    // The country sets how numbers and dates are written, the unit new works
    // start in and the time zone. The browser's own zone is kept when it is in
    // that country. Each one can be changed later in Settings.
    $formats=studio_country_formats($country,(string)($options['time_zone']??''));
    save_studio_setting($pdo,$studioId,'number_format',$formats['numbers']);
    save_studio_setting($pdo,$studioId,'date_format',$formats['dates']);
    save_studio_setting($pdo,$studioId,'measurement_unit',$formats['measurement']);
    save_studio_setting($pdo,$studioId,'time_zone',studio_validate_timezone($formats['time_zone']));
}

function signup_state(array $user):?array
{
    $state=studio_setting((int)$user['studio_id'],'signup_state');
    return is_array($state)?$state:null;
}

function signup_enforce_access(array $user,string $page):void
{
    if(($user['account_kind']??'artist')!=='artist')return;
    sample_content_enforce_access($user,$page);
    $state=signup_state($user);if(!$state)return;
    if($page==='signup-samples')signup_manage_samples($user);
    if($_SERVER['REQUEST_METHOD']==='POST' && $page==='artwork'){
        $art=get_artwork((int)$user['studio_id'],(int)($_GET['id']??0));
        if(is_array($art) && sample_artwork_is_sample($art) && !showcase_sample_publication_allowed((int)$user['studio_id']) && in_array($_POST['record_section']??'',['publish','visibility'],true)){
            flash('notice','This is a sample artwork. Replace it with your own artwork before publishing.');
            redirect(url('artwork',['id'=>$art['id']]));
        }
    }
}
