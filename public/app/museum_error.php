<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/ui_text.php';

/** The existing Museum.Studio website shell, without WordPress, DB or session state. */
function render_museum_error(string $message,string $label,string $href,int $status=404,string $detail=''):void
{
    $escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES,'UTF-8');
    $css=function_exists('asset_url')?asset_url('assets/museum-error.css'):'/assets/museum-error.css';
    http_response_code($status);header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');header('X-Robots-Tag: noindex, nofollow, noarchive');header('Referrer-Policy: no-referrer');
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title><?=$escape($message)?> · Museum.Studio</title><link rel="stylesheet" href="<?=$escape($css)?>"></head><body class="public-error-museum"><div class="ms-page"><header class="site-header"><a class="so-wordmark" href="https://unfunded.ai/museum-studio/" aria-label="<?=$escape(t('museum_error.home','Museum.Studio, home'))?>"><b><em>MUSEUM</em>.STUDIO</b></a></header><main class="not-found"><h1 class="h1 h1--72"><?=$escape($message)?></h1><?php if($detail!==''):?><p class="lead"><?=$escape($detail)?></p><?php endif?><p class="lead"><a class="error-recovery" href="<?=$escape($href)?>" rel="noreferrer"><?=$escape($label)?></a></p></main><footer class="site-footer"><div class="site-footer__top"><div class="site-footer__brand"><a class="ms-lockup" href="https://unfunded.ai/museum-studio/"><svg class="ms-mark" viewBox="0 0 1000 1000" aria-hidden="true"><path d="M0 85H754.3V1000H577.5V449A200.35 217.7 0 0 0 176.8 449V1000H0Z"></path><path d="M837.2 81.6L1000 0V1000H837.2Z"></path></svg><span>Museum.Studio</span></a></div></div><div class="site-footer__bottom"><p class="site-footer__copy"><?=$escape(t('museum_error.credit','Museum.Studio'))?></p></div></footer></div></body></html><?php
}
