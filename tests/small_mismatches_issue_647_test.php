<?php
// Issue 647: small mismatches and layout faults seen in the 16 October pictures.
declare(strict_types=1);
define('STUDIO_OPS', true);
$root = dirname(__DIR__);
function check(bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); } echo "PASS $label\n"; }
function db(): PDO { return $GLOBALS['test_db']; }
function source_function(string $file, string $name): string
{
    $code = (string) file_get_contents($file);
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^\}/ms', $code, $match)) throw new RuntimeException("Missing $name");
    return $match[0];
}

$modules = (string) file_get_contents("$root/public/app/modules.php");
$index = (string) file_get_contents("$root/public/studio/index.php");
$record = (string) file_get_contents("$root/public/app/record.php");
$gallery = (string) file_get_contents("$root/public/app/public_gallery.php");
$css = (string) file_get_contents("$root/public/assets/app.css");

// 1. A buyer is a Collector on People and on their own page, from one function.
eval(source_function("$root/public/app/modules.php", 'studio_contact_buyer_ids'));
eval(source_function("$root/public/app/modules.php", 'studio_contact_type'));
$GLOBALS['test_db'] = new PDO('sqlite::memory:');
db()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
db()->exec("CREATE TABLE artwork_interests(studio_id INTEGER,contact_id INTEGER,interest_level TEXT);
CREATE TABLE sales(studio_id INTEGER,contact_id INTEGER,status TEXT);
INSERT INTO artwork_interests VALUES(1,10,'purchased'),(1,11,'interested'),(2,12,'purchased');
INSERT INTO sales VALUES(1,13,'paid'),(1,14,'unpaid');");
$buyers = studio_contact_buyer_ids(1, [10, 11, 12, 13, 14]);
check(array_keys($buyers) == [10, 13] || array_keys($buyers) == [13, 10], 'Purchased on a work or a paid sale makes a buyer, in this studio only');
check(studio_contact_type(['id' => 10, 'contact_type' => 'interested'], $buyers) === 'collector', 'A buyer saved as Interested shows as Collector');
check(studio_contact_type(['id' => 11, 'contact_type' => 'interested'], $buyers) === 'interested', 'Someone who has not bought stays Interested');
check(studio_contact_type(['id' => 13, 'contact_type' => 'gallery'], $buyers) === 'gallery', 'A chosen relationship other than Interested is kept');
check(substr_count($modules, 'studio_contact_type(') >= 3 && str_contains($modules, "\$edit['contact_type']=studio_contact_type(\$edit,\$buyerIds)"), 'People list and person page both read studio_contact_type');

// 2 to 4. Today: one for-sale set, the real website state, sales in recent activity.
check(str_contains($index, "\$forSale=\$inventory['for_sale'];") && str_contains($index, "'count'=>count(\$forSale)"), 'Every for-sale number on Today reads the same set');
check(str_contains($index, "\$siteLive=!\$paused&&studio_website_online(\$studioId);") && str_contains($index, "\$siteLive?'live on your site right now'"), 'Today says live on your site only when the website is online');
check(str_contains($gallery, 'if(!$preview&&!studio_website_online((int)$row[\'id\'],$site))return null;'), 'Public pages and Today ask the same website question');
check(str_contains($index, '$activity=studio_today_activity($studioId,5);') && str_contains((string) file_get_contents("$root/public/app/studio_today.php"), 'FROM sales s JOIN artworks a'), 'What happened lately includes sales');

// 5. A published work does not say "before you can publish".
check(str_contains($record, "'Published, but {count} things are still missing.'") && str_contains($record, '$headline = $published'), 'Published work lists what is missing without contradicting its badge');

// 6 and 10. Sample content: real titles, no em dash in places.
$samples = json_decode((string) file_get_contents("$root/public/app/signup-samples.json"), true, 64, JSON_THROW_ON_ERROR);
$rowsText = json_encode($samples['rows'], JSON_UNESCAPED_UNICODE);
foreach (['Vestibulum', 'Aenean lacinia', 'Porta felis', 'Nulla pariatur', 'Venenatis', 'Magna aliqua', 'Mollis interdum', 'Curabitur', 'Commodo cursus'] as $latin) {
    check(!str_contains($rowsText, $latin), "Sample rows no longer use $latin");
}
$titles = array_column($samples['rows']['artworks'], 'title');
foreach (['Ivory Hour', 'Field in Sections', 'Ember Shoreline', 'Rust at Dusk', 'Still Ridge', 'Shelter for Light', 'Two Weathers', 'Horizon, Divided', 'Slate and Ochre'] as $title) {
    check(in_array($title, $titles, true), "Sample title $title is present");
}
check(count($titles) === 20 && count(array_unique($titles)) === 20, 'Twenty sample works keep twenty different titles');
foreach ($samples['rows']['artworks'] as $work) {
    check(!str_contains((string) ($work['location_text'] ?? ''), '—'), 'No em dash in the place of ' . $work['slug']);
}

// 7. Sales on a phone: tabs wrap, never a scrolling strip; the hint fits.
check(str_contains($css, '.sales-page nav.sales-view-tabs{flex-wrap:wrap;overflow:visible;max-width:100%}') && !str_contains($css, '.sales-page nav.sales-view-tabs{flex-wrap:nowrap'), 'Sales tabs wrap on a phone');
check(str_contains($modules, 'placeholder="Work, reference, buyer or email"'), 'Sales search hint is short enough for a phone');
$tabsCss = (string) file_get_contents("$root/public/assets/record-tabs.css");
$tabsJs = (string) file_get_contents("$root/public/assets/record-tabs.js");
check(str_contains($css, '.sales-page nav.sales-view-tabs a{padding:8px 8px;font-size:12.5px}'), 'Sales tabs are slightly smaller on a phone so all four fit on one row');
check(str_contains($tabsJs, "window.matchMedia('(max-width: 560px)')") && str_contains($tabsJs, 'tabs.length % n === 0') && str_contains($tabsJs, "list.classList.add('is-grid')"), 'A phone tab row that cannot fit one row becomes an even grid, never three plus one');
check(str_contains($tabsCss, 'grid-template-columns: repeat(var(--tab-cols, 2), minmax(0, 1fr));') && str_contains($tabsCss, '@media (max-width: 560px) {' . "\n" . '  body.app-page :is(.record-tabs'), 'The even tab grid is for phones only; desktop stays as it is');

// 8. The free-plan credit under an artwork page has the footer's side margin.
check(str_contains($css, '.store>.gallery-credit{margin:48px 56px 0}'), 'Artwork page credit lines up with the footer above it');

echo "Issue 647 checks passed\n";
