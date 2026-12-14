<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/studio_time.php';
require_once __DIR__.'/ui_text.php';

function signup_options(array $input): array
{
    if(($input['terms_accepted']??'')!=='1')throw new InvalidArgumentException('Please agree to the Terms of Service before creating your account.');
    $name=trim((string)($input['display_name']??''));
    if($name===''||mb_strlen($name)>120)throw new InvalidArgumentException('Enter your artist name (up to 120 characters).');
    // Country & currency (13 Oct 2026): one main currency and an optional second one.
    $country=strtoupper(trim((string)($input['country_code']??'US')));
    if(!preg_match('/^[A-Z]{2}$/D',$country)||(function_exists('studio_selling_countries')&&!isset(studio_selling_countries()[$country])))throw new InvalidArgumentException('Choose the country you sell from.');
    $currency=trim((string)($input['currency']??'USD'));
    if(!is_string($input['currency']??'USD')||!preg_match('/^[A-Z]{3}$/D',$currency))throw new InvalidArgumentException('Choose your main currency.');
    $secondary=strtoupper(trim((string)($input['secondary_currency']??'')));
    if($secondary!==''&&(!preg_match('/^[A-Z]{3}$/D',$secondary)||$secondary===$currency||(function_exists('studio_reference_currency_choices')&&!isset(studio_reference_currency_choices()[$secondary]))))throw new InvalidArgumentException('Choose a different second currency, or None.');
    $currencies=$secondary===''?[$currency]:[$currency,$secondary];
    $payment=(string)($input['payment']??'unsure');
    if(!in_array($payment,['PayPal','none','unsure'],true))throw new InvalidArgumentException('Choose a payment preference.');
    $samples=(string)($input['samples']??'no');
    if(!in_array($samples,['yes','no'],true))throw new InvalidArgumentException('Choose whether to include sample content.');
    return ['time_zone'=>studio_validate_timezone((string)($input['time_zone']??'UTC')),'display_name'=>$name,'country_code'=>$country,'currency'=>$currency,'secondary_currency'=>$secondary,'currencies'=>$currencies,'payment'=>$payment,'samples'=>$samples==='yes'];
}

function signup_personalize(mixed $value,string $name):mixed
{
    if(is_array($value)){foreach($value as $key=>$item)$value[$key]=$key==='social_links'?[]:signup_personalize($item,$name);return $value;}
    if(!is_string($value))return $value;
    if(preg_match('/(?:https?:\/\/|@)[^\s]*alex/i',$value))return '';
    $value=str_ireplace(['alex-rowan','alexrowan_demo'],['sample-artist','sample-artist'],$value);
    return preg_replace_callback('/\b(?:Alex Rowan|Alex|Rowan)\b/iu',static fn()=>$name,$value);
}
