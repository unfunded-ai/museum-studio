<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/lookbook_share_render_test.php';

$_GET=['id'=>$book,'tab'=>'share'];
$_SESSION['lookbook_share_saved']=['id'=>$book,'status'=>'published'];
ob_start();render_lookbooks_page($owner);$confirmed=ob_get_clean();
lookbook_render_check(str_contains($confirmed,'The link is live. You can copy or email it.') && str_contains($confirmed,'role="status"'), 'Live sharing confirmation is visible beside the control');
lookbook_render_check(!isset($_SESSION['lookbook_share_saved']), 'Sharing confirmation is shown only once');
ob_start();render_lookbooks_page($owner);$again=ob_get_clean();
lookbook_render_check(!str_contains($again,'The link is live. You can copy or email it.'), 'A later visit does not repeat an old save confirmation');
db()->prepare("UPDATE lookbooks SET status='draft' WHERE id=?")->execute([$book]);
$_SESSION['lookbook_share_saved']=['id'=>$book,'status'=>'draft'];
ob_start();render_lookbooks_page($owner);$off=ob_get_clean();
lookbook_render_check(str_contains($off,'The link is off. Collectors cannot open it.'), 'Switching off gives its own clear confirmation');
