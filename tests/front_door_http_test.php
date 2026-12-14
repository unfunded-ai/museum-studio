<?php
declare(strict_types=1);

/*
 * The front door. The plain address of the install is the artist's public website;
 * the studio is at /studio/. Fetched from the real application served by PHP's own
 * web server (no router script, no rewrite rules), exactly as a browser does.
 */

ob_start();
require __DIR__ . '/public_outcomes_harness.php';
$env = outcomes_start('front_door');
$pdo = $env['pdo'];
$base = rtrim($env['base'], '/');
$stamp = gmdate('Y-m-d H:i:s');
$failures = [];
$check = static function (bool $condition, string $label) use (&$failures): void {
    if (!$condition) $failures[] = $label;
};

create_initial_account($pdo, ['email' => 'front-door@example.test', 'password' => 'Front-door-fixture-2026!', 'display_name' => 'Maria Door', 'studio_name' => 'Door Studio']);
$studio = $pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$sid = (int) $studio['id'];
$uid = (int) $studio['owner_user_id'];
save_studio_setting($pdo, $sid, 'sample_data_enabled', false);
$pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,slug,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,purchase_mode,created_at,updated_at)
    VALUES (?,?,'FD-1','Door painting','door-painting','Painting',2026,'Oil on canvas',30,24,'in',180000,'USD','published','available','active',1,'site',?,?)")->execute([$sid, $uid, $stamp, $stamp]);

// A request that does not follow redirects: status, headers, body.
$get = static function (string $path, string $method = 'GET') use ($base): array {
    $context = stream_context_create(['http' => ['method' => $method, 'header' => "Connection: close\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    $body = @file_get_contents($base . $path, false, $context);
    $headers = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s?/', $headers[0] ?? '', $status);
    $location = '';
    foreach ($headers as $header) if (stripos($header, 'Location:') === 0) $location = trim(substr($header, 9));
    return [(int) ($status[1] ?? 0), $location, (string) $body];
};

// Before the website is online: the Coming soon page, never the studio sign-in.
$site = microsite_ensure($pdo, $sid);
[$status, , $body] = $get('/');
$check($status === 200 && str_contains($body, 'Coming soon') && !str_contains($body, 'name="password"'), 'the plain address shows the Coming soon page before the website is online');
[$status, , $body] = $get('/work');
$check($status === 200 && str_contains($body, 'Coming soon'), 'a website page shows the Coming soon page before the website is online');

microsite_set_online($pdo, $sid, (int) $site['revision'], $uid, true);

[$status, , $body] = $get('/');
$check($status === 200 && str_contains($body, 'Maria Door') && !str_contains($body, 'name="password"'), 'the plain address is the website home');
$check(str_contains($body, 'href="/work"') && str_contains($body, 'href="/about"'), 'website links are clean addresses from the root');
$check(preg_match('/(?:href|src|action)="(?!\/|#|https?:|mailto:|tel:)[^"]/', $body) === 0, 'no website link is relative, so none breaks on /work/some-painting');
$check(str_contains($body, '/assets/microsite-public.css'), 'website styles are loaded from the root assets');
foreach (['/work', '/about', '/contact', '/?site_page=work'] as $path) {
    [$status] = $get($path);
    $check($status === 200, "$path opens");
}
[$status, , $body] = $get('/work/door-painting');
$check($status === 200 && str_contains($body, 'Door painting'), 'an artwork page opens at /work/<name>');
$check(str_contains($body, 'action="/work/door-painting"'), 'forms on an artwork page post back to its clean address');
[$status] = $get('/?work=door-painting');
$check($status === 200, 'the plain form of an artwork address works without rewrite rules');
[$status] = $get('/work/no-such-work');
$check($status === 404, 'an unknown artwork is a 404');
[$status] = $get('/nothing/here');
$check($status === 404, 'an unknown address is a 404');

// The studio.
[$status, $location, $body] = $get('/studio/');
$check($status === 303 && str_contains($location, 'login'), 'the studio asks a signed-out visitor to sign in');
[$status, , $body] = $get('/studio/?page=login');
$check($status === 200 && str_contains($body, 'name="password"'), 'the studio sign-in page opens');
$check(str_contains($body, '/assets/app.css'), 'the studio loads its styles from the root assets');
[$status, $location] = $get('/studio');
$check($status === 301 && $location === '/studio/', '/studio without the closing slash goes to /studio/');

// Checkout returns. A collector who cancels, or comes back after paying, lands on the website page of the work.
$studioSlug = (string) $pdo->query('SELECT slug FROM studios ORDER BY id LIMIT 1')->fetchColumn();
$workId = (int) $pdo->query("SELECT id FROM artworks WHERE slug='door-painting'")->fetchColumn();
$cancel = payment_checkout_public_artwork_url($studioSlug, $workId, ['checkout' => 'cancelled']);
$check($cancel === '/work/door-painting?checkout=cancelled', 'the cancel address is the website page of the work');
[$status, , $body] = $get($cancel);
$check($status === 200 && str_contains($body, 'Door painting'), 'a signed-out collector who cancels sees the artwork page');
$thanks = payment_checkout_public_artwork_url($studioSlug, $workId, ['thanks' => 1]);
$check($thanks === '/work/door-painting?thanks=1', 'the after-payment address is the website page of the work');
[$status] = $get($thanks);
$check($status === 200, 'the after-payment address opens for a signed-out collector');
[$status, $location] = $get('/studio/?page=payment-checkout-return');
$check($status === 303 && !str_contains($location, 'login'), 'the payment return does not ask the collector to sign in');
[$status] = $get('/studio/?page=payment-webhook-paypal');
$check($status === 405, 'the webhook answers a signed-out request without a sign-in (POST only)');

// Old links.
[$status, $location] = $get('/?page=login');
$check($status === 302 && $location === '/studio/?page=login', 'an old studio link goes to /studio/');
[$status, $location] = $get('/?page=artworks&view=all');
$check($status === 302 && $location === '/studio/?page=artworks&view=all', 'an old studio link keeps its whole query');
[$status, $location] = $get('/?page=public-lookbook&token=abc');
$check($status === 302 && $location === '/studio/?page=public-lookbook&token=abc', 'an old lookbook link goes to /studio/');
$slug = (string) microsite_get($pdo, $sid)['slug'];
[$status, $location] = $get('/?page=microsite-public&site=' . $slug);
$check($status === 301 && $location === '/', 'the old website address goes to the plain address');
[$status, $location] = $get('/?page=microsite-public&site=' . $slug . '&site_page=work');
$check($status === 301 && $location === '/work', 'an old website page goes to its clean address');
[$status, $location] = $get('/?page=public-artwork&site=' . $slug . '&slug=door-painting');
$check($status === 301 && $location === '/work/door-painting', 'an old artwork address goes to its clean address');
[$status, $location] = $get('/studio/?page=microsite-public&site=' . $slug . '&site_page=about');
$check($status === 303 && $location === '/about', 'the old website address inside the studio goes to the website');

// Every file the studio's sign-in page asks for must exist, and the files that app.js
// loads by itself must come from /assets/, not from a /studio/assets/ that does not exist.
[$status, , $signInPage] = $get('/studio/?page=login');
preg_match_all('/(?:src|href)="([^"#]+\.(?:js|css|svg|png|ico|woff2|webmanifest)(?:\?[^"]*)?)"/', $signInPage, $assetLinks);
$check(count($assetLinks[1]) >= 3, 'the sign-in page links its styles and scripts');
foreach (array_unique($assetLinks[1]) as $assetLink) {
    $assetPath = str_starts_with($assetLink, '/') ? $assetLink : '/studio/' . ltrim(html_entity_decode($assetLink), './');
    [$assetStatus] = $get(html_entity_decode($assetPath));
    $check($assetStatus === 200, "a file the sign-in page asks for is missing: $assetLink");
}
$appScript = (string) file_get_contents($env['root'] . '/public/assets/app.js');
$check(preg_match('/[`\'"]assets\/(?!app\.js)[a-z.-]+\.(?:js|css)/', $appScript) === 0, 'app.js loads its companion files from where it came from, never by a path relative to /studio/');
foreach (['mobile.css', 'search.css', 'app-core.js', 'search.js'] as $companion) {
    [$companionStatus] = $get('/assets/' . $companion);
    $check($companionStatus === 200, "/assets/$companion opens");
}

// Offline again: the Coming soon page returns.
microsite_set_online($pdo, $sid, (int) microsite_get($pdo, $sid)['revision'], $uid, false);
[$status, , $body] = $get('/');
$check($status === 200 && str_contains($body, 'Coming soon'), 'taking the website offline shows the Coming soon page');

ob_end_clean();
if ($failures !== []) {
    fwrite(STDERR, "FAIL: front door\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS: the plain address is the website, /studio/ is the studio, and old links go to the right place.\n";
