<?php

declare(strict_types=1);

function public_checkout_check(bool $condition,string $message):void{if($condition)return;fwrite(STDERR,"Payment public-checkout contract failed: {$message}\n");exit(1);}

$root=dirname(__DIR__);$index=(string)file_get_contents($root.'/public/studio/index.php');$gallery=(string)file_get_contents($root.'/public/app/public_gallery.php');$checkout=(string)file_get_contents($root.'/public/app/payment_checkout.php');$modules=(string)file_get_contents($root.'/public/app/modules.php');
public_checkout_check(str_contains($index,"if (\$page === 'payment-checkout-start')")&&strpos($index,"payment-checkout-start")<strpos($index,'$user = require_auth();'),'collector checkout must route before Studio authentication');
public_checkout_check(str_contains($index,"str_starts_with(\$page, 'payment-webhook-')")&&strpos($index,"payment-webhook-")<strpos($index,'$user = require_auth();'),'provider webhooks must route before Studio authentication');
public_checkout_check(str_contains($checkout,"url('payment-checkout-start'")&&str_contains($checkout,'name="checkout_request_token"'),'Acquire must submit a real idempotent checkout request');
public_checkout_check(str_contains($gallery,'payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),$id,$art'),'public Acquire must use current payment-department and artwork evidence instead of legacy settings');
public_checkout_check(str_contains($gallery,'studio_tax_readiness(db(),$id'),'public Acquire must read current seller tax readiness');
public_checkout_check(substr_count($checkout,'studio_tax_readiness(db()')>=1&&str_contains($checkout,'payment_checkout_tax_ready'),'checkout start must re-read and enforce seller tax readiness server-side');
public_checkout_check(str_contains($checkout,"studio_setting(\$studioId,payment_provider_choice_setting_key(),false)"),'public checkout must remain off until the artist explicitly chooses one of the four cards');
public_checkout_check(str_contains($modules,"'tax_profile_ready'")&&str_contains($modules,"'tax_profile_reason'"),'Getting Paid must carry normalized tax readiness in its view model');
public_checkout_check(str_contains($modules,'Sales tax setup must be completed')&&str_contains($modules,'Finish Selling in Settings')&&str_contains($modules,"'settings'=>1,'section'=>'selling'"),'Payments must link a blocked owner to Settings, Selling');
public_checkout_check(str_contains($modules,'Your provider connection remains intact.')&&str_contains($modules,'collectors can still inquire'),'tax blocking must preserve provider evidence and explain the inquiry fallback');
public_checkout_check(str_contains($gallery,'$payable=false;')&&!str_contains($gallery,"studio_setting(\$studioId,'payment_connected'"),'private offers must not expose a dead legacy Pay link');
public_checkout_check(!str_contains($gallery,'tax calculated from delivery address'),'public artwork pages must not promise unsupported tax automation');
public_checkout_check(str_contains($checkout,'payment_checkout_browser_return')&&!preg_match('/function payment_checkout_browser_return[^}]+(?:INSERT INTO sales|finalizeCheckoutSale)/s',$checkout),'browser return must remain non-authoritative');
public_checkout_check(str_contains($checkout,'data-inquiry-toggle'),'tax or payment blocking must retain the inquiry action');
fwrite(STDOUT,"PASS: public Acquire routes to provider checkout while inquiry-only and browser-return behavior remain fail-closed.\n");
