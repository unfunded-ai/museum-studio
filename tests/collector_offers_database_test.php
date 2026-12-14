<?php
declare(strict_types=1);
// Make an offer, and an accepted offer goes straight to payment (issue #657).
// offer -> accept -> checkout at that price; counter; decline; a plan without
// private prices shows no button and the server refuses a posted offer.
define('STUDIO_OPS', true);
const APP_VERSION = 'collector-offers-test';
$root = dirname(__DIR__);
require $root.'/public/app/schema.php';
require $root.'/public/app/ui_text.php';
require $root.'/public/app/artworks.php';
require $root.'/public/app/modules.php';
require $root.'/public/app/studio_time.php';
require $root.'/public/app/message_threads.php';
require $root.'/public/app/payment_providers/provider.php';
require $root.'/public/app/payment_department.php';
require $root.'/public/app/payment_checkout.php';
require $root.'/public/app/payment_store.php';

final class OfferRedirect extends RuntimeException {}
function db(): PDO { return $GLOBALS['offers_pdo']; }
function config(string $key, mixed $default = null): mixed { return $default; }
function verify_csrf(): void { if (($_POST['_csrf'] ?? '') !== 'fixture') throw new InvalidArgumentException('Invalid token'); }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="fixture">'; }
function flash(string $type, string $message): void { $GLOBALS['flashes'][] = [$type, $message]; }
function redirect(string $url): never { $GLOBALS['redirects'][] = $url; throw new OfferRedirect($url); }
function url(string $page, array $params = []): string { return './?'.http_build_query(['page' => $page] + $params); }
function absolute_url(string $path): string { return 'https://studio.example.test/'.ltrim(preg_replace('#^\./#', '', $path) ?? $path, '/'); }
function audit_event(mixed ...$args): void {}
function notify_artwork_inquiry(int $studioId, array $artwork, string $name, string $email, string $message): string { $GLOBALS['artist_mail'][] = $message; return 'sent'; }
function studio_setting(int $id, string $key, mixed $default = null): mixed { return $default; }
function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function public_artwork_link(array $art, array $extra = []): string { return url('public-artwork', ['id' => (int) $art['id']] + $extra); }
function public_artwork(int $studioId, int $artworkId, bool $preview = false): ?array { $q = db()->prepare('SELECT * FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NULL'); $q->execute([$artworkId, $studioId]); $a = $q->fetch(); if (!$a) return null; $a['images'] = []; return $a; }
function studio_payment_plan_locked(int $studioId): bool { return in_array($studioId, $GLOBALS['locked_studios'] ?? [], true); }
// The plan comes from the one plan list (plan_features.php); a locked studio here is on Free, Showcase is set by plan_keys.
function studio_artist_plan_key(int $studioId): string { return in_array($studioId, $GLOBALS['locked_studios'] ?? [], true) ? 'free' : ($GLOBALS['plan_keys'][$studioId] ?? 'artist'); }
function studio_notification_recipient(int $studioId): array { return ['artist@example.test', 'Ada Artist']; }
function send_email(int $studioId, string $to, string $toName, string $subject, string $body, string $reference = '', string $replyTo = '', string $html = '', string $fromName = ''): string { $GLOBALS['mail'][] = compact('to', 'subject', 'body'); return 'sent'; }
function check_offer(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAIL: '.$message.' '.json_encode(['flashes' => $GLOBALS['flashes'] ?? [], 'mail' => $GLOBALS['mail'] ?? []])); echo "PASS: $message\n"; }
function post_offer(array $studio, array $artwork, array $fields): void
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => 'fixture', 'offer_form' => '1'] + $fields;
    try { handle_public_offer($studio, $artwork); } catch (OfferRedirect) {}
}
function answer(array $owner, int $priceId, string $answer, array $extra = []): void
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => 'fixture', 'module_action' => 'offer-answer', 'offer_answer' => $answer, 'private_price_id' => $priceId] + $extra;
    try { handle_module_page($owner, 'private-prices'); } catch (OfferRedirect) {}
}

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];

// The refused-on-the-server case exits the request, so it runs as its own process.
if (($argv[1] ?? '') === 'refused') {
    $GLOBALS['offers_pdo'] = new PDO("mysql:host=$host;port=$port;dbname={$argv[2]};charset=utf8mb4", $user, $password, $options);
    $GLOBALS['locked_studios'] = [(int) $argv[3]];
    $_SESSION = [];
    post_offer(['id' => (int) $argv[3]], public_artwork((int) $argv[3], (int) $argv[4]), ['name' => 'Locked Buyer', 'email' => 'locked@example.test', 'offer_amount' => '900']);
    echo "NOT REFUSED\n";
    exit(0);
}

$database = 'studio_collector_offers_test_'.bin2hex(random_bytes(6));
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['offers_pdo'] = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
    $pdo = db();
    migrate($pdo);
    $_SESSION = [];
    create_initial_account($pdo, ['email' => 'offers@example.test', 'password' => 'Fixture-only-2026!', 'display_name' => 'Ada Artist', 'studio_name' => 'Ada Studio']);
    create_initial_account($pdo, ['email' => 'free@example.test', 'password' => 'Fixture-only-2026!', 'display_name' => 'Free Artist', 'studio_name' => 'Free Studio']);
    $studios = $pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    $owner = ['id' => (int) $studios[0]['owner_user_id'], 'studio_id' => (int) $studios[0]['id']];
    $studio = ['id' => $owner['studio_id']];
    $freeStudio = (int) $studios[1]['id'];
    $addWork = static function (int $studioId, int $ownerId, string $ref) use ($pdo): int {
        $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,shipping_price_mode,shipping_charge_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,created_at,updated_at) VALUES(?,?,?,?,'Painting',2026,'Oil',250000,'separate',15000,'DKK','published','available','active',1,NOW(),NOW())")->execute([$studioId, $ownerId, $ref, 'Harbor '.$ref]);
        return (int) $pdo->lastInsertId();
    };
    $artId = $addWork($owner['studio_id'], $owner['id'], 'OF-1');
    $art = public_artwork($owner['studio_id'], $artId);

    // 1. Make an offer on a Studio plan: kept as a private price, in Messages, copy emailed.
    check_offer(collector_offer_allowed($studio, $art), 'Studio plan shows Make an offer on an available work');
    post_offer($studio, $art, ['name' => 'Maya Collector', 'email' => 'Maya@Example.test', 'offer_amount' => '2,000', 'message' => 'I saw it at the open studio.']);
    $offer = $pdo->query("SELECT * FROM private_prices WHERE origin='collector' ORDER BY id DESC LIMIT 1")->fetch();
    check_offer(is_array($offer) && $offer['status'] === 'offered' && (int) $offer['price_minor'] === 200000 && (int) $offer['offered_minor'] === 200000 && $offer['currency_code'] === 'DKK', 'Posted offer is saved as an offered private price in the artwork currency');
    check_offer((int) $offer['shipping_minor'] === 15000 && $offer['shipping_price_mode'] === 'separate', 'Offer carries the work\'s shipping terms');
    check_offer($pdo->query("SELECT availability_status FROM artworks WHERE id=$artId")->fetchColumn() === 'available', 'The work stays for sale while the offer is open');
    $inquiry = $pdo->query('SELECT * FROM gallery_inquiries WHERE id='.(int) $offer['inquiry_id'])->fetch();
    check_offer(is_array($inquiry) && str_contains($inquiry['message'], 'I would like to offer') && str_contains($inquiry['message'], 'I saw it at the open studio.'), 'The offer is in Messages with the collector\'s note');
    $copy = end($GLOBALS['mail']);
    check_offer($copy['to'] === 'maya@example.test' && str_contains($copy['body'], 'Here is a copy of what you sent'), 'Collector gets the Messages copy of the offer');
    check_offer(!str_contains($copy['body'], "\u{2014}") && !empty($GLOBALS['artist_mail']), 'Artist is told, and no em dash in the copy');
    $amount = format_money(200000, 'DKK');
    check_offer($copy['subject'] === 'Your offer of '.$amount.' for Harbor OF-1' && str_contains($copy['body'], 'Thank you for your offer of '.$amount.' for Harbor OF-1.') && !str_contains($copy['body'], 'asking about'), 'The copy says it is about their offer, with the amount');
    $first = $pdo->query("SELECT body FROM message_thread_messages WHERE kind='copy' ORDER BY id LIMIT 1")->fetchColumn();
    check_offer(is_string($first) && str_contains($first, 'Thank you for your offer of '.$amount) && !str_contains($first, 'asking about'), 'The Messages thread starts with their offer, not an inquiry');

    // A second offer from the same person while one waits is not duplicated.
    post_offer($studio, $art, ['name' => 'Maya Collector', 'email' => 'maya@example.test', 'offer_amount' => '2100']);
    check_offer((int) $pdo->query("SELECT COUNT(*) FROM private_prices WHERE status='offered'")->fetchColumn() === 1, 'A waiting offer is not duplicated');
    post_offer($studio, $art, ['name' => 'Bad Amount', 'email' => 'bad@example.test', 'offer_amount' => 'lots']);
    check_offer((int) $pdo->query("SELECT COUNT(*) FROM private_prices WHERE origin='collector'")->fetchColumn() === 1, 'An offer without a real price is refused');

    // 2. Accept: the work is held and the collector is emailed their price page.
    $before = count($GLOBALS['mail']);
    answer($owner, (int) $offer['id'], 'accept');
    $accepted = $pdo->query('SELECT * FROM private_prices WHERE id='.(int) $offer['id'])->fetch();
    check_offer($accepted['status'] === 'accepted' && $pdo->query("SELECT availability_status FROM artworks WHERE id=$artId")->fetchColumn() === 'reserved', 'Accept marks the offer taken and holds the work');
    $sent = $GLOBALS['mail'][$before] ?? [];
    check_offer(($sent['subject'] ?? '') === 'Your offer for Harbor OF-1 was accepted' && str_contains($sent['body'], (string) $accepted['public_token']), 'Collector is emailed the acceptance with their price page');
    check_offer(str_contains($sent['body'], 'will be in touch to arrange payment'), 'Without checkout the email says the artist will arrange payment');
    $line = $pdo->query("SELECT body FROM message_thread_messages WHERE kind='reply' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check_offer(is_string($line) && str_contains($line, 'has accepted your offer'), 'The answer is kept in Messages');
    answer($owner, (int) $offer['id'], 'decline');
    check_offer($pdo->query('SELECT status FROM private_prices WHERE id='.(int) $offer['id'])->fetchColumn() === 'accepted', 'An answered offer cannot be answered again');

    // 3. The accepted price goes to checkout at that price for that collector.
    $checkoutArt = collector_offer_checkout_artwork($owner['studio_id'], $accepted);
    check_offer(is_array($checkoutArt) && (int) $checkoutArt['price_minor'] === 200000 && $checkoutArt['availability_status'] === 'available' && (int) $checkoutArt['shipping_charge_minor'] === 15000, 'Checkout sees the agreed price and shipping');
    check_offer(collector_offer_payable($owner['studio_id'], $accepted) === false, 'Without a connected payment company the price is not payable online');
    $now = '2026-10-16 20:00:00';
    $taxJson = json_encode(['snapshot_version' => 'government-tax-v1', 'tax_reason_code' => 'destination_not_registered', 'tax_minor' => 0, 'amount_minor' => 215000], JSON_THROW_ON_ERROR);
    $store = new PdoPaymentDepartmentStore($pdo);
    $store->initializePreference($owner['studio_id'], 'DKK', 'paypal', $now);
    $connection = $store->upsertConnection(['studio_id' => $owner['studio_id'], 'provider' => 'paypal', 'environment' => 'live', 'lifecycle_state' => 'enabled', 'provider_account_reference' => 'own-OFFER', 'created_at' => $now, 'updated_at' => $now]);
    $checkout = ['checkout_id' => str_repeat('b', 32), 'studio_id' => $owner['studio_id'], 'artwork_id' => $artId, 'connection_id' => (int) $connection['id'], 'sale_id' => null, 'provider' => 'paypal', 'environment' => 'test', 'checkout_state' => 'pending', 'payment_state' => 'pending', 'refund_state' => 'not_started', 'dispute_state' => 'none', 'connection_evidence_hash' => str_repeat('a', 64), 'inventory_id' => 'OF-1', 'item_title' => 'Harbor OF-1', 'artwork_minor' => 200000, 'shipping_minor' => 15000, 'shipping_price_mode' => 'separate', 'shipping_terms_note' => '', 'tax_minor' => 0, 'buyer_country_code' => 'DK', 'buyer_state_code' => null, 'buyer_address_line1' => '1 Havnegade', 'buyer_city' => 'Copenhagen', 'buyer_postal_code' => '1058', 'buyer_postal_fingerprint' => str_repeat('d', 64), 'artwork_tax_minor' => 0, 'shipping_tax_minor' => 0, 'tax_rate_millionths' => 0, 'tax_reason_code' => 'destination_not_registered', 'tax_rule_version' => 'government-tax-v1', 'tax_source_version_ids_json' => '[]', 'tax_snapshot_json' => $taxJson, 'tax_snapshot_sha256' => hash('sha256', $taxJson), 'amount_minor' => 215000, 'currency_code' => 'DKK', 'idempotency_key' => 'offer-checkout-proof', 'provider_checkout_reference' => 'cs_offer', 'provider_redirect_url' => null, 'provider_payment_reference' => null, 'provider_refund_reference' => null, 'failure_code' => null, 'expires_at' => '2026-10-16 20:30:00', 'paid_at' => null, 'refunded_at' => null, 'created_at' => $now, 'updated_at' => $now, 'private_price_id' => (int) $accepted['id']];
    $store->createCheckout($checkout);
    check_offer((int) $pdo->query("SELECT private_price_id FROM payment_checkouts WHERE checkout_id='".str_repeat('b', 32)."'")->fetchColumn() === (int) $accepted['id'], 'The checkout remembers the agreed price');
    $done = $store->finalizeCheckoutSale($checkout, ['provider_payment_reference' => 'pi_offer', 'payment_state' => 'confirmed', 'amount_minor' => 215000, 'currency_code' => 'DKK', 'buyer_name' => 'Maya Collector', 'buyer_email' => 'maya@example.test'], new DateTimeImmutable('2026-10-16 20:05:00', new DateTimeZone('UTC')));
    $sale = $pdo->query('SELECT * FROM sales WHERE id='.(int) ($done['sale_id'] ?? 0))->fetch();
    check_offer(is_array($sale) && (int) $sale['artwork_minor'] === 200000 && (int) $sale['private_price_id'] === (int) $accepted['id'] && $sale['currency_code'] === 'DKK', 'Paying the held work records the sale at the agreed price, linked to the offer');
    check_offer($pdo->query("SELECT availability_status FROM artworks WHERE id=$artId")->fetchColumn() === 'sold' && accepted_offers_needing_sale($owner['studio_id']) === [], 'The work is sold and no hand-recorded sale is asked for');

    // A plain checkout cannot sell a held work it has no accepted price for.
    $heldId = $addWork($owner['studio_id'], $owner['id'], 'OF-HELD');
    $pdo->exec("UPDATE artworks SET availability_status='reserved' WHERE id=$heldId");
    $plain = array_replace($checkout, ['checkout_id' => str_repeat('c', 32), 'artwork_id' => $heldId, 'idempotency_key' => 'plain-held', 'provider_checkout_reference' => 'cs_plain', 'private_price_id' => null]);
    $store->createCheckout($plain);
    $held = $store->finalizeCheckoutSale($plain, ['provider_payment_reference' => 'pi_plain', 'payment_state' => 'confirmed', 'amount_minor' => 215000, 'currency_code' => 'DKK'], new DateTimeImmutable('2026-10-16 20:06:00', new DateTimeZone('UTC')));
    check_offer(($held['checkout_state'] ?? '') === 'paid_unfulfilled' && empty($held['sale_id']), 'A held work is never sold to someone without the agreed price');

    // 4. Counter: the artist's price becomes an open private price for that collector.
    $counterArt = public_artwork($owner['studio_id'], $addWork($owner['studio_id'], $owner['id'], 'OF-2'));
    post_offer($studio, $counterArt, ['name' => 'Leo Buyer', 'email' => 'leo@example.test', 'offer_amount' => '1500']);
    $counter = $pdo->query("SELECT * FROM private_prices WHERE artwork_id=".(int) $counterArt['id'])->fetch();
    $before = count($GLOBALS['mail']);
    answer($owner, (int) $counter['id'], 'counter', ['counter_amount' => '1800', 'offer_note' => 'This is the best I can do.']);
    $counter = $pdo->query('SELECT * FROM private_prices WHERE id='.(int) $counter['id'])->fetch();
    check_offer($counter['status'] === 'active' && (int) $counter['price_minor'] === 180000 && (int) $counter['offered_minor'] === 150000, 'Counter turns the offer into an open private price at the artist\'s amount');
    $sent = $GLOBALS['mail'][$before] ?? [];
    check_offer(str_contains($sent['body'] ?? '', 'would like to suggest') && str_contains($sent['body'], 'This is the best I can do.') && str_contains($sent['body'], (string) $counter['public_token']), 'Collector is emailed the counter with a link to accept it');
    check_offer($pdo->query('SELECT availability_status FROM artworks WHERE id='.(int) $counterArt['id'])->fetchColumn() === 'available', 'A counter does not hold the work');
    answer($owner, (int) $counter['id'], 'counter', ['counter_amount' => '1900']);
    check_offer((int) $pdo->query('SELECT price_minor FROM private_prices WHERE id='.(int) $counter['id'])->fetchColumn() === 180000, 'A countered offer is not countered twice');

    // 5. Decline.
    $declineArt = public_artwork($owner['studio_id'], $addWork($owner['studio_id'], $owner['id'], 'OF-3'));
    post_offer($studio, $declineArt, ['name' => 'Ivy Low', 'email' => 'ivy@example.test', 'offer_amount' => '100']);
    $decline = $pdo->query("SELECT * FROM private_prices WHERE artwork_id=".(int) $declineArt['id'])->fetch();
    $before = count($GLOBALS['mail']);
    answer($owner, (int) $decline['id'], 'decline');
    check_offer($pdo->query('SELECT status FROM private_prices WHERE id='.(int) $decline['id'])->fetchColumn() === 'declined' && $pdo->query('SELECT availability_status FROM artworks WHERE id='.(int) $declineArt['id'])->fetchColumn() === 'available', 'Decline turns the offer down and the work stays for sale');
    check_offer(str_contains($GLOBALS['mail'][$before]['body'] ?? '', 'is not able to accept it this time'), 'Collector is emailed the decline calmly');

    // 6. Another studio cannot answer this studio's offer.
    $other = ['id' => (int) $studios[1]['owner_user_id'], 'studio_id' => $freeStudio];
    $otherArt = public_artwork($owner['studio_id'], $addWork($owner['studio_id'], $owner['id'], 'OF-4'));
    post_offer($studio, $otherArt, ['name' => 'Nia Far', 'email' => 'nia@example.test', 'offer_amount' => '1200']);
    $foreign = $pdo->query("SELECT id FROM private_prices WHERE artwork_id=".(int) $otherArt['id'])->fetchColumn();
    answer($other, (int) $foreign, 'accept');
    check_offer($pdo->query("SELECT status FROM private_prices WHERE id=".(int) $foreign)->fetchColumn() === 'offered', 'Another studio cannot answer the offer');

    // Translation-ready: the visible words come through t().
    $source = (string) file_get_contents($root.'/public/app/collector_offers.php');
    check_offer(!str_contains($source, "\u{2014}") && str_contains((string) file_get_contents($root.'/public/app/public_gallery.php'), "t('offers.public.button','Make an offer')"), 'Offer words go through the text helper with no em dashes');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
echo "Collector offers database checks passed.\n";
