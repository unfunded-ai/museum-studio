<?php
declare(strict_types=1);
// Reuse the existing synthetic Settings harness; render its actual drawer after selecting local fixture values.
function config(string $key,mixed $default=null):mixed{return $key==='reference_rates.cache_file'?sys_get_temp_dir().'/secondary-currency-browser-absent.json':$default;}
$_GET['section']='selling';
ob_start();require __DIR__.'/settings_drawer_audit_fixture.php';ob_end_clean();
$user['country_code']='CA';
$user['currency_code']=in_array($_GET['currency']??'CAD',['CAD','SEK','ZZZ'],true)?($_GET['currency']??'CAD'):'CAD';
$GLOBALS['audit_settings']['secondary_currency_enabled']=true;
$GLOBALS['audit_settings']['secondary_currency_code']='USD';
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Saved currency fixture</title><link rel="stylesheet" href="/public/assets/app.css"><link rel="stylesheet" href="/public/assets/mobile.css"></head><body><?php render_settings_drawer($user,'selling');?></body></html>
