<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/payment_department.php';
$preference=['studio_id'=>72,'selected_provider'=>'paypal','checkout_enabled'=>false];
$cards=payment_provider_card_models($preference,[],true);
if($cards['paypal']['badge']!=='Selected')throw new RuntimeException('Selection must never be labelled active payments.');
$foreign=['paypal'=>['studio_id'=>1,'provider'=>'paypal','display_label'=>'Owner private account','lifecycle_state'=>'enabled']];
if(payment_provider_card_models($preference,$foreign,true)['paypal']['connection_label']!==null)throw new RuntimeException('Never show another studio account as this artist connection.');
if(!function_exists('payment_account_confirmation_matches'))throw new RuntimeException('Checkout requires an exact account confirmation.');
$account=['studio_id'=>72,'provider'=>'paypal','environment'=>'live','provider_account_reference'=>'JOHNMERCH123'];
if(payment_account_confirmation_matches($preference,$account,'wrong'))throw new RuntimeException('Reject wrong-account confirmation.');
$confirmation=hash('sha256','paypal:live:JOHNMERCH123');
if(!payment_account_confirmation_matches($preference,$account,$confirmation))throw new RuntimeException('Accept exact selected artist-account confirmation.');
$account['studio_id']=1;
if(payment_account_confirmation_matches($preference,$account,$confirmation))throw new RuntimeException('Reject another studio account even with its confirmation.');
echo "PASS: selection truth, account identity isolation and exact confirmation.\n";
