<?php
declare(strict_types=1);

// Private prices after a refund or a change of mind (owner report, 25 Oct 2026):
// a refunded or canceled sale no longer blocks recording the offer's sale again, and
// re-opening, turning down, withdrawing or removing a taken offer releases the hold.
$root = dirname(__DIR__);
$offers = (string) file_get_contents($root.'/public/app/accepted_offer_sales.php');
$modules = (string) file_get_contents($root.'/public/app/modules.php');
function check(bool $ok, string $label): void { if (!$ok) { echo "FAIL: $label\n"; exit(1); } echo "PASS: $label\n"; }
check(str_contains($offers, "(s.private_price_id=p.id OR s.artwork_id=p.artwork_id) AND s.status IN ('paid','unpaid'))"), 'Only an open sale blocks recording a taken offer');
check(str_contains($offers, 'function private_price_release_hold(') && str_contains($offers, "availability_status='reserved'") && str_contains($offers, 'artwork_open_sale($studioId, $artworkId)'), 'Releasing a hold keeps open sales and other taken offers safe');
check(substr_count($modules, "=== 'accepted'") >= 2 && substr_count($modules, 'private_price_release_hold($studioId, (int) $ownedOffer[\'artwork_id\'], $now);') === 2, 'Re-open, turn down, withdraw and remove all release the hold');
check(str_contains((string) file_get_contents($root.'/public/assets/destructive-alert-dialog.js'), 'If it was taken, its hold on the work is released.'), 'The remove confirmation says what happens to the hold');
echo "Private price refund and release passed.\n";
