<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__.'/lookbook_share_render_test.php';

$_GET=['token'=>$token];
$GLOBALS['microsite_hosted_studio_id']=$owner['studio_id']+1;
http_response_code(200);
ob_start();render_public_lookbook();$foreign=ob_get_clean();
lookbook_render_check(http_response_code()===404 && trim($foreign)==='Lookbook not found.', 'Another artist host cannot display this Lookbook token');
$GLOBALS['microsite_hosted_studio_id']=$owner['studio_id'];
http_response_code(200);
ob_start();render_public_lookbook();$own=ob_get_clean();
lookbook_render_check(http_response_code()===200 && str_contains($own,'Own draft'), 'Owning artist host displays the collector-safe Lookbook');
ob_end_flush();
