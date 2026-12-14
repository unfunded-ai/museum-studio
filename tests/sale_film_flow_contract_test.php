<?php
declare(strict_types=1);

// The private price and sale paths shown in the films (25 Oct 2026).
$root = dirname(__DIR__);
$modules = (string) file_get_contents($root.'/public/app/modules.php');
$record = (string) file_get_contents($root.'/public/app/record.php');
$csp = (string) file_get_contents($root.'/public/assets/csp-actions.js');
function check(bool $ok, string $label): void { if (!$ok) { echo "FAIL: $label\n"; exit(1); } echo "PASS: $label\n"; }

check(str_contains($csp, '.document-tools button:not([name="invoice_action"])'), 'Save draft and Issue on Prepare invoice do not open the print dialog');
check(str_contains($modules, '<label data-pricing-field="exact">Price') && str_contains($modules, '<label data-pricing-field="percent" hidden>Percent off'), 'Private prices show one price box at a time');
check(str_contains($csp, "field.dataset.pricingField !== select.value"), 'The price box follows the pricing choice');
check(str_contains($modules, 'Sales through your Studio website appear in Sales automatically.') && str_contains($modules, "<p class=\"sale-manual-note\"<?=\$saleDefaults ? ' hidden' : ''?>>"), 'The sale window shows one clear note for an accepted offer');
check(str_contains($record, "<strong><?=h(sale_tone(\$sale)['label'])?></strong>") && !str_contains($record, 'This work was recorded as <?=h($sale'), 'The Selling tab uses plain sale words');
check(str_contains((string) file_get_contents($root.'/public/assets/app.css'), '[data-pricing-field][hidden]{display:none!important}'), 'The hidden price box really hides');
echo "Sale film flow contract passed.\n";
