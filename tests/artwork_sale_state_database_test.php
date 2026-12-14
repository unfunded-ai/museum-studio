<?php
declare(strict_types=1);

// Reuse the existing real-handler fixture, then exercise independent inventory
// states. Every fixture stays in its randomly named local test database.
require __DIR__.'/accepted_offer_sales_database_test.php';
$ids = static fn(bool $private = false): array => array_map('intval', array_column(sale_artwork_choices($owner['studio_id'], $private), 'id'));
check_offer_sale(!in_array($art, $ids(), true), 'An unpaid sale is absent from the new sale choices');
check_offer_sale(!in_array($art, $ids(true), true), 'An unpaid sale is absent from private-price choices');
check_offer_sale(artwork_inventory_state(get_artwork($owner['studio_id'], $art)) === 'reserved', 'A held draft counts as held, not draft');

$makeWork = static function(string $ref, string $publication, string $availability) use ($pdo, $owner): int {
    $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,created_at,updated_at) VALUES(?,?,?,?,'Painting',2026,'Oil',10000,'USD',?,?,NOW(),NOW())")->execute([$owner['studio_id'],$owner['id'],$ref,$ref,$publication,$availability]);
    return (int)$pdo->lastInsertId();
};
$draft = $makeWork('DRAFT-CHOICE', 'draft', 'available');
$published = $makeWork('PUBLIC-CHOICE', 'published', 'available');
$manualSold = $makeWork('MANUALLY-SOLD', 'draft', 'sold');
check_offer_sale(in_array($draft, $ids(), true) && !in_array($draft, $ids(true), true), 'A draft can be sold in person but cannot be offered privately');
check_offer_sale(in_array($published, $ids(), true) && in_array($published, $ids(true), true), 'A published unsold work remains available in both forms');
check_offer_sale(!in_array($manualSold, $ids(), true) && !in_array($manualSold, $ids(true), true), 'A manually marked sold work is excluded without needing a sale record');
check_offer_sale(artwork_inventory_state(get_artwork($owner['studio_id'], $manualSold)) === 'sold', 'A sold draft counts as sold, not draft');

$offerCount = (int)$pdo->query('SELECT COUNT(*) FROM private_prices')->fetchColumn();
$_POST = ['_csrf'=>'fixture','module_action'=>'create','artwork_id'=>$draft,'contact_id'=>$contact,'price_amount'=>'100'];
handle_module_page($owner, 'private-prices');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM private_prices')->fetchColumn() === $offerCount && !db()->inTransaction(), 'Posting a draft directly refuses the offer and releases its transaction');

$_POST = ['_csrf'=>'fixture','module_action'=>'create','artwork_id'=>$draft,'contact_id'=>$contact,'artwork_amount'=>'100','shipping_amount'=>'0','status'=>'paid'];
handle_module_page($owner, 'sales');
$saleCount = (int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn();
check_offer_sale($saleCount === 2 && get_artwork($owner['studio_id'], $draft)['availability_status'] === 'sold', 'Recording payment on an in-person draft sale marks the actual work sold');
check_offer_sale(!in_array($draft, $ids(), true), 'The newly sold work disappears from the next sale form');
handle_module_page($owner, 'sales');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $saleCount && !db()->inTransaction(), 'Repeating a direct sale POST cannot create a second sale');

// Simulate an old inconsistent availability value: the sale must still guard it.
$pdo->prepare("UPDATE artworks SET availability_status='available' WHERE id=?")->execute([$draft]);
handle_module_page($owner, 'sales');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $saleCount, 'A paid sale prevents resale even when the artwork has a stale availability value');
$pdo->prepare("UPDATE sales SET status='refunded' WHERE artwork_id=?")->execute([$draft]);
check_offer_sale(in_array($draft, $ids(), true), 'An explicitly returned work can be resold after refund');
db()->beginTransaction();
check_offer_sale((int)lock_artwork_for_sale($owner['studio_id'], $draft)['id'] === $draft, 'Refund history does not permanently lock a returned work');
db()->rollBack();
check_offer_sale(sale_artwork_choices($other['studio_id']) === [], 'Sale choices stay within their studio');
echo "Artwork sale-state database checks passed.\n";
