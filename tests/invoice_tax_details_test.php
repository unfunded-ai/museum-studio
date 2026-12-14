<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/invoice_details.php';
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function invoice_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }

invoice_check(invoice_tax_details([]) === ['tax_label'=>'', 'tax_number'=>'', 'tax_jurisdiction'=>''], 'Unregistered artists need no tax identity');
invoice_check(invoice_tax_details(['tax_number'=>' DK 123 ', 'tax_label'=>' VAT '])['tax_number'] === 'DK 123', 'Registration is text, independent of an amount or rate');
foreach (['tax_label'=>str_repeat('x', 41), 'tax_number'=>"DK\n123", 'tax_jurisdiction'=>['invalid']] as $key=>$invalid) {
    try { invoice_tax_details([$key=>$invalid]); throw new RuntimeException('Invalid value accepted'); }
    catch (InvalidArgumentException $expected) { invoice_check(true, 'Reject invalid '.$key); }
}
foreach (['4,500.00'=>'EUR 1,234.56', '4.500,00'=>'EUR 1.234,56', '4 500,00'=>'EUR 1 234,56'] as $style=>$expected) {
    invoice_check(invoice_format_money(123456, 'EUR', $style) === $expected, 'Reuse selected number format '.$style);
}
invoice_check(invoice_format_money(123456, 'CAD', '4,500.00') === format_money(123456, 'CAD'), 'Preserve existing currency representation');
invoice_check(invoice_format_money(123456, 'USD', 'unknown') === '$1,234.56', 'Unknown historic style uses the existing default');
invoice_check(invoice_format_rate(8250000,'4 500,00')==='8,25%' && invoice_format_rate(0,'4,500.00')==='0%', 'Confirmed tax rates respect decimal format without losing zero');
invoice_check(invoice_identity_details([]) === ['invoice_seller_name'=>'','invoice_payment_terms'=>''], 'Optional invoice business identity has no assumed payment policy');
foreach (['invoice_seller_name'=>str_repeat('n',121),'invoice_payment_terms'=>"Due\nnow"] as $key=>$invalid) {
    try { invoice_identity_details([$key=>$invalid]); throw new RuntimeException('Invalid identity accepted'); }
    catch (InvalidArgumentException $expected) { invoice_check(true,'Reject invalid '.$key); }
}
echo "Invoice tax-details checks passed.\n";
