<?php
declare(strict_types=1);

// Every checkout stores its tax rule label in payment_checkouts.tax_rule_version,
// VARCHAR(80). A longer label made every US PayPal checkout fail with
// "Secure checkout could not start" (14 October 2026). Keep every label within 80.
$root = dirname(__DIR__);
$engine = (string) file_get_contents($root.'/public/app/tax/government_tax_engine.php');
$schema = (string) file_get_contents($root.'/public/app/schema.php');
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: $message\n"); exit(1); };
if (!str_contains($schema, 'tax_rule_version VARCHAR(80)')) $fail('the column size changed; update this check');
preg_match_all("/'((?:studio|government)-[a-z-]+-v\\d+(?::[a-z_]+)*)'/", $engine, $labels);
if (count($labels[1]) < 3) $fail('expected the declared, typed US and VAT rule labels');
foreach ($labels[1] as $label) {
    if (strlen($label) > 80) $fail("tax rule label longer than 80 characters: $label");
}
// Run the typed US quote itself, as a PayPal checkout does.
if (!defined('STUDIO_OPS')) define('STUDIO_OPS', true);
require_once $root.'/public/app/tax/government_tax_engine.php';
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER, country_code TEXT, state_code TEXT, declared_rate_millionths INTEGER)');
$pdo->exec("INSERT INTO studio_tax_profiles VALUES (30, 'US', 'CA', 97500)");
foreach ([['CA', '90012'], ['NY', '10001']] as [$state, $zip]) {
    $quote = government_tax_us_typed_rate_quote($pdo, 30, ['address_line1' => '100 Main Street', 'city' => 'Town', 'state_code' => $state, 'postal_code' => $zip, 'country_code' => 'US'], 100, 0, true);
    if (strlen((string) $quote['tax_rule_version']) > 80) $fail('a typed US checkout would not fit its tax rule label');
}
echo "Tax rule label length contract passed.\n";
