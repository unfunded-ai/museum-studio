<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/microsite_host_test.php';
require_once dirname(__DIR__).'/public/app/lookbook_sharing.php';
$token=str_repeat('a',48);
check(lookbook_share_url(1,$token)==='https://art.example.com/studio/?page=public-lookbook&token='.$token, 'Lookbook link uses the address where this install lives');
$GLOBALS['studio_ops_config']=[];$_SERVER['HTTP_HOST']='studio.example.org';$_SERVER['HTTPS']='on';
check(lookbook_share_url(1,$token)==='https://studio.example.org/studio/?page=public-lookbook&token='.$token, 'Without a setting the Lookbook link uses the address the studio is opened on');
