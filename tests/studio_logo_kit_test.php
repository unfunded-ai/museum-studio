<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
const APP_NAME = 'Museum.Studio';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function asset_url(string $path): string { return $path; }
$_SESSION = [];
$root = dirname(__DIR__) . '/public';
// Exact approved kit from 1b3d9d39505e219da74ba7be179ab01f53b9af37.
$hashes = [
    'favicon.ico' => '5a74f751f701fab77431db81dddb4a7be3e03739b45341f21f27469eec95eeb1',
    'icon.svg' => '61f317ff23aafb2f9f3a75cc3b0d1649a58a08d4c2c18a892b9039e0050dea1b',
    'apple-touch-icon.png' => '460284d6a026365c5255d5ae2e665783eb64ab3608fb56068d5c0c4474a492a1',
    'icon-192.png' => 'dc56d87b8d38d867f814ba1b7295dd51ab4ac9b0499ea14255b93d0d13ea6474',
    'icon-512.png' => '5a7f7499103d7eaf044055fcc58865739095d61357c7b2e549a4c2931a96046b',
    'icon-maskable-512.png' => '7d7e72dcc23c865066765c05d3878d30bc3eacb5bcda81487b73c3a7bf4faa07',
    'site.webmanifest' => 'a65853586034b19aa39fdd3a68b9deac503078ce3465bfaae3e17bb7314e705a',
    'og-image.png' => 'bfb866c36153bfe4031ad9f3caf258488efaaac1b042a96cb05ad516f477a961',
];
foreach ($hashes as $file => $hash) check(hash_file('sha256', "$root/$file") === $hash, "$file matches the approved kit byte for byte");
$manifest = json_decode(file_get_contents("$root/site.webmanifest"), true, 512, JSON_THROW_ON_ERROR);
foreach ($manifest['icons'] as $icon) check(is_file($root . $icon['src']), 'Home-screen icon resolves: ' . $icon['src']);
check(getimagesize("$root/og-image.png")[0] === 1200 && getimagesize("$root/og-image.png")[1] === 630, 'Sharing image is 1200 by 630');
// Execute the real shared head without booting a database or creating an account.
$index = file_get_contents("$root/studio/index.php");
$start = strpos($index, 'function render_head(');
$end = strpos($index, 'function render_setup(', $start);
eval(str_replace('dirname(__DIR__)', var_export($root, true), substr($index, $start, $end - $start)));
ob_start(); render_head('Today', 'studio-purpose-enabled'); $html = ob_get_clean();
check(!str_contains($html, 'studio_brand_head') && !str_contains($html, 'og:image'), 'The Studio head carries no company-host metadata');
check(!is_file("$root/app/studio_brand_head.php"), 'The company-host metadata file is gone');
$artist = file_get_contents("$root/app/microsite_public.php");
// PR #463 (4 Oct 2026): the artist's own Site icon is given as a full address so phones can show it.
check(str_contains($artist, '<?php if($favicon):?><link rel="icon" href="<?=h(absolute_url($favicon[\'url\']))?>">'), 'Artist-selected icon remains unchanged');
foreach (['microsite_public.php', 'public_gallery.php'] as $file) {
    $source = file_get_contents("$root/app/$file");
    check(!str_contains($source, 'studio_brand_head.php') && !str_contains($source, 'app.museum.studio/og-image.png'), "$file retains artist sharing metadata");
}
