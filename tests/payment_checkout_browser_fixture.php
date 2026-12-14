<?php

// Local-only fixture for the actual public payment action renderer and status copy.
declare(strict_types=1);
if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)){http_response_code(403);exit;}
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_providers/provider.php';
require dirname(__DIR__).'/public/app/payment_checkout.php';

function h(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function url(string $page='',array $query=[]):string{return '/?'.http_build_query(['page'=>$page]+$query);}
function csrf_field():string{return '<input type="hidden" name="csrf_token" value="fixture-csrf">';}
function public_artwork_link(array $artwork,array $query=[]):string{return '/?'.http_build_query(['page'=>'public-artwork','studio'=>'fixture-studio','id'=>(int)$artwork['id']]+$query);}

$studio=['slug'=>'fixture-studio'];$artwork=['id'=>27];$token=str_repeat('a',32);
$state=(string)($_GET['state']??'pending');[$type,$copy]=payment_checkout_public_status_copy($state);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payment checkout browser fixture</title><link rel="stylesheet" href="/public/assets/app.css"><style>body{margin:0;background:#f5f2ec;color:#1a1a19}.fixture{max-width:620px;margin:56px auto;padding:28px}.fixture-card{background:#fff;padding:36px}.fixture-status{margin:0 0 24px;padding:14px;border:1px solid currentColor}.fixture-status[data-type="success"]{color:#286340}.fixture-status[data-type="error"]{color:#8b2d25}</style></head><body><main class="fixture"><section class="fixture-card" aria-label="Checkout states"><h1>Public checkout</h1><p class="fixture-status" data-type="<?=h($type)?>" role="status"><?=h($copy)?></p><div data-state="enabled"><?php render_payment_checkout_primary_action($studio,$artwork,true,false,$token,'Acquire');?></div><div data-state="inquiry"><?php render_payment_checkout_primary_action($studio,$artwork,false,false,'','Inquire about this work');?></div><div data-state="embed-enabled"><?php render_payment_checkout_primary_action($studio,$artwork,true,true,$token,'Acquire');?></div><div data-state="embed-inquiry"><?php render_payment_checkout_primary_action($studio,$artwork,false,true,'','Inquire about this work');?></div></section></main></body></html>
