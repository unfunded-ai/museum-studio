<?php
declare(strict_types=1);
require __DIR__.'/accepted_offer_sales_database_test.php';

$token=bin2hex(random_bytes(24));
$pdo->prepare("INSERT INTO lookbooks(studio_id,name,public_token,status,created_at,updated_at) VALUES(?,'Shared selection',?,'draft',NOW(),NOW())")->execute([$owner['studio_id'],$token]);
$book=(int)$pdo->lastInsertId();
$post=['_csrf'=>'fixture','module_action'=>'save','lookbook_id'=>$book,'return_tab'=>'share','name'=>'Shared selection','published'=>'1'];
$_POST=$post;handle_module_page($owner,'lookbooks');
check_offer_sale($pdo->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='draft','Real handler refuses publishing an empty Lookbook');
check_offer_sale(end($GLOBALS['flashes'])===['error','Add your own works before sending this lookbook.'],'Empty publish gives exact plain message');
$pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,is_sample,created_at,updated_at) VALUES(?,?,'BOOK-SAMPLE','Example work','Painting',2026,'Oil',10000,'USD',1,NOW(),NOW())")->execute([$owner['studio_id'],$owner['id']]);
$sample=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,0,NOW())')->execute([$book,$sample]);
$_POST=$post;handle_module_page($owner,'lookbooks');
check_offer_sale($pdo->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='draft','Samples alone cannot enable sharing');
$pdo->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,1,NOW())')->execute([$book,$art]);
$_POST=$post;handle_module_page($other,'lookbooks');
check_offer_sale($pdo->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='draft','Another Studio cannot publish the Lookbook');
$_POST=$post;handle_module_page($owner,'lookbooks');
check_offer_sale($pdo->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='published','Own non-sample draft enables the real share handler');
check_offer_sale(end($GLOBALS['redirects'])==='/?page=lookbooks&id='.$book.'&tab=share','Saving returns to Send it');
check_offer_sale(end($GLOBALS['flashes'])===['success','The lookbook details and sharing state were saved.'],'Saving gives confirmation');
unset($post['published']);$_POST=$post;handle_module_page($owner,'lookbooks');
check_offer_sale($pdo->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='draft','Switching off revokes the shared link');
echo "Lookbook handler checks passed. Local fixture retained: $database\n";
