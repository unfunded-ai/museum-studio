<?php
declare(strict_types=1);

// "Go to" in Universal Search finds places and features by everyday words,
// including ones that live inside tabs, drawers and forms.
define('STUDIO_OPS', true);
function url(string $page = 'dashboard', array $params = []): string { return './?' . http_build_query(['page' => $page] + $params); }
require dirname(__DIR__) . '/public/app/search.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: {$message}\n";
};
$top = static function (string $query, array $context = []): ?array {
    $items = studio_search_places(['studio_id' => 1], studio_search_parse_query($query), $context);
    return $items[0] ?? null;
};

$check(isset(studio_search_domains(['studio_id' => 1])['places']), 'Search has a Go to area');
$check(($top('commission')['title'] ?? '') === 'Add a commission', '"commission" finds Add a commission');
$check(($top('deposit')['title'] ?? '') === 'Add a commission', '"deposit" finds Add a commission');
$check(str_contains((string) ($top('commission')['url'] ?? ''), 'add=commission'), 'Add a commission opens the form');
$check(($top('certificate of authenticity')['title'] ?? '') === 'Paperwork', 'A certificate is found under the Paperwork tab');
$check(($top('vat')['title'] ?? '') === 'Settings: Selling', 'VAT finds the Selling settings');
$check(($top('moms')['title'] ?? '') === 'Settings: Selling', 'Moms finds the Selling settings');
$check(($top('password')['title'] ?? '') === 'Settings: Account', 'Password finds Account settings');
$check(($top('paypal')['title'] ?? '') === 'Payments', 'PayPal finds Payments');
$check(($top('getting paid')['title'] ?? '') === 'Payments', 'The old name Getting paid still finds Payments');
$check(($top('trash')['title'] ?? '') === 'Recently deleted', 'Trash finds Recently deleted');
$paperwork = $top('invoice', ['type' => 'artwork', 'id' => 42]);
$check(($paperwork['title'] ?? '') === 'Paperwork' && str_contains((string) $paperwork['url'], 'id=42') && str_contains((string) $paperwork['url'], 'tab=paperwork'), 'From an artwork, a tab result opens that artwork\'s tab');
$check(($top('comission')['title'] ?? '') === 'Add a commission', 'A misspelled "comission" still finds Add a commission');
$check(($top('certifcate')['title'] ?? '') === 'Paperwork', 'A misspelled "certifcate" still finds Paperwork');
$check($top('zzqx nothing') === null, 'Nonsense finds no place');
$check(($top('commission')['score'] ?? 0) < 900, 'Places never outrank an exact record match');
// Issue #764: every feature findable, plans respected, "settings" first. Its own process: it loads the plan code.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/search_places_every_feature_test.php'), $everyFeature);
$check($everyFeature === 0, 'Search finds every feature (tests/search_places_every_feature_test.php)');
echo "Search Go to contract passed.\n";
