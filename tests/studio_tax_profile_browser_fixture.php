<?php

declare(strict_types=1);
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) { http_response_code(403); exit; }
define('STUDIO_OPS', true);
session_name('studio_tax_profile_fixture');
session_start();

function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $page,array $params=[]):string { return '/?'.http_build_query(['page'=>$page]+$params); }
function field_help(string $text, string $label = 'What this means'): string { return '<span class="help-dot" title="'.h($text).'" data-help-label="'.h($label).'">?</span>'; }

require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';
require dirname(__DIR__) . '/public/app/tax/studio_tax_service.php';
putenv('STUDIO_TAX_SERVICE='.(isset($_GET['service'])?'stripe_test':''));

$default = [
    'legal_name'=>'Private Studio LLC','address_line1'=>'123 Main Street','address_line2'=>'Suite 4',
    'city'=>'Los Angeles','state_code'=>'CA','postal_code'=>'90012','country_code'=>'US',
];
$profile = is_array($_SESSION['tax_profile'] ?? null) ? $_SESSION['tax_profile'] : $default;
$registered = (bool) ($_SESSION['home_registered'] ?? true);
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $profile = studio_tax_normalize_address_input($_POST);
    try {
        studio_tax_validate_address_input($profile);
        $registered = isset($_POST['home_state_registered']);
        $_SESSION['tax_profile'] = $profile;
        $_SESSION['home_registered'] = $registered;
        $message = 'Sales tax settings saved.';
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}
$reason = (string) ($_GET['reason'] ?? 'address_verification_needed');
$readiness = ['ready'=>$reason==='ready','reason_code'=>$reason,'seller_state'=>$profile['state_code']??null,'verified_at'=>null,'source_version'=>null];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Studio tax Settings browser fixture</title><link rel="icon" href="data:,"><link rel="stylesheet" href="/public/assets/app.css">
<style>body{margin:0;background:#e9e5df}.drawer-panel{display:flex}.fixture-tabs{padding:0 22px}.fixture-tabs a{pointer-events:none}.fixture-main{min-height:100vh}.fixture-status{margin:0 0 12px;padding:10px 12px;background:#fff;border:1px solid #d8d2ca;border-radius:8px}</style></head>
<body><main class="fixture-main"><div class="drawer-veil"></div><aside class="drawer-panel" role="dialog" aria-modal="true" aria-labelledby="settings-drawer-title">
<header class="drawer-head"><div class="drawer-head-title"><h1 id="settings-drawer-title">Settings</h1></div></header>
<nav class="drawer-tabs fixture-tabs" aria-label="Settings sections"><a>You</a><a>Studio</a><a>Regional</a><a class="is-active">Sales tax</a><a>Shipping</a></nav>
<div class="drawer-body"><?php if($message!==''):?><p class="fixture-status" role="status"><?=h($message)?></p><?php endif?><?php if($error!==''):?><p class="fixture-status" role="alert"><?=h($error)?></p><?php endif?>
<form class="settings-approved module-form" method="post"><?php render_studio_tax_settings_card($profile,$readiness,$registered);?><footer class="settings-save"><button class="button button--primary" type="submit">Save changes</button></footer></form>
</div></aside></main></body></html>
