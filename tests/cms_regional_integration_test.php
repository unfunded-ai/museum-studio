<?php
declare(strict_types=1);

// Exercise both independently developed Regional features through one real handler.
require __DIR__.'/secondary_currency_settings_test.php';
$invoice = ['invoice_seller_name'=>'Example Canadian Studio','invoice_payment_terms'=>'Due in 30 days','tax_label'=>'GST','tax_number'=>'CA-FIXTURE','tax_jurisdiction'=>'Canada'];
save($invoice+['secondary_currency_enabled'=>'1','secondary_currency_code'=>'EUR']);
verify($GLOBALS['last_flash'][0]==='success','Combined Regional submission succeeds');
foreach ($invoice as $key=>$value) verify(studio_setting(1,$key)===$value,'Combined submission retains '.$key);
verify(studio_setting(1,'secondary_currency_enabled')===true && studio_setting(1,'secondary_currency_code')==='EUR','Invoice details and second currency persist together');
$before=$pdo->query('SELECT * FROM studio_settings ORDER BY key')->fetchAll();
save(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'USD','invoice_seller_name'=>str_repeat('x',121)]);
verify($GLOBALS['last_flash'][0]==='error' && $before===$pdo->query('SELECT * FROM studio_settings ORDER BY key')->fetchAll(),'Invalid invoice identity rolls back the secondary currency change too');
save(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'CAD','tax_label'=>'Changed']);
verify($GLOBALS['last_flash'][0]==='error' && $before===$pdo->query('SELECT * FROM studio_settings ORDER BY key')->fetchAll(),'Invalid secondary currency rolls back invoice changes too');
verify($original===[$pdo->query('SELECT * FROM artworks')->fetchAll(),$pdo->query('SELECT * FROM sales')->fetchAll()],'Combined settings never rewrite artwork or sale money');
