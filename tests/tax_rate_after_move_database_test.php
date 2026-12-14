<?php
declare(strict_types=1);

// Tax rate after a move (issue #742, owner yes 17 October 2026).
// 1. A new country: the old country's rate, still showing in the rate box, is
//    not saved back by the Selling save. The box is empty after the save and
//    checkout waits for the new rate.
// 2. US with PayPal, a new state: the typed rate is kept and Selling
//    asks once to check it, until the rate is saved again.
// Real Selling save, real settings, a disposable local database; mail is a stub.
define('STUDIO_OPS', true);
const APP_VERSION = 'tax-rate-after-move-test';
function client_ip(): string { return '127.0.0.1'; }
function db(): PDO { return $GLOBALS['move_pdo']; }
function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['page' => $page] + $params); }
function absolute_url(string $path): string { return 'https://studio.example.test' . $path; }
function field_help(string $text, string $label = ''): string { return '<span class="help-dot">?</span>'; }
function microsite_slug_normalize(string $value): string { return $value; }
function microsite_assert_claimable(string $value): void {}
function studio_notification_recipient(int $studioId): array { return ['artist' . $studioId . '@example.test', 'Alex Rowan']; }
function send_email(int $studioId, string $to, string $toName, string $subject, string $body, string $reference = '', string $replyTo = '', string $html = '', string $fromName = '', array $attachments = []): string
{
    $GLOBALS['mails'][] = compact('studioId', 'to', 'subject', 'body', 'html');
    return 'not_configured';
}
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAIL: ' . $message); echo "PASS: $message\n"; }

$root = dirname(__DIR__) . '/public/app/';
require $root . 'schema.php';
require $root . 'platform.php';
require $root . 'settings.php';
require $root . 'payment_department.php';
require $root . 'settings_approved.php';

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Local fixture only.');
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_move_test_' . bin2hex(random_bytes(6));
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $dbUser, $password, $options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['move_pdo'] = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $dbUser, $password, $options);
    $pdo = db();
    $GLOBALS['mails'] = [];
    $_SESSION = [];
    migrate($pdo);
    apply_checkout_pause_migration($pdo);

    // One studio per case: owner, country, payment company, checkout on.
    $n = 0;
    $studio = static function (string $country, string $provider) use ($pdo, &$n): array {
        $n++;
        create_initial_account($pdo, ['email' => "move$n@example.test", 'password' => 'Fixture-only-2026!', 'display_name' => "Artist $n", 'studio_name' => "Move Studio $n"]);
        $row = $pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id DESC LIMIT 1')->fetch();
        $sid = (int) $row['id'];
        $pdo->prepare('UPDATE studios SET country_code=?,currency_code=? WHERE id=?')->execute([$country, $country === 'US' ? 'USD' : 'EUR', $sid]);
        save_studio_setting($pdo, $sid, 'payment_provider', $provider);
        save_studio_setting($pdo, $sid, payment_provider_choice_setting_key(), true);
        $pdo->prepare("INSERT INTO studio_payment_preferences (studio_id,selected_provider,active_connection_id,checkout_enabled,currency_code,row_version,created_at,updated_at) VALUES (?,?,NULL,1,'USD',1,'2026-10-17 10:00:00','2026-10-17 10:00:00')")
            ->execute([$sid, strtolower($provider)]);
        return ['id' => (int) $row['owner_user_id'], 'studio_id' => $sid, 'studio_role' => 'owner'];
    };
    $userOf = static function (array $owner) use ($pdo): array {
        $s = $pdo->prepare('SELECT country_code,currency_code FROM studios WHERE id=?');
        $s->execute([$owner['studio_id']]);
        return $owner + $s->fetch();
    };
    $abroad = static fn (string $country, string $street, string $rate): array => ['country_code' => $country, 'currency_code' => 'EUR', 'legal_name' => 'Nordic Studio', 'address_line1' => $street, 'address_line2' => '', 'city' => 'Copenhagen', 'postal_code' => '1000', 'declared_tax_rate' => $rate];
    $us = static fn (string $state, string $zip, string $rate): array => ['country_code' => 'US', 'currency_code' => 'USD', 'legal_name' => 'Rowan Studio', 'address_line1' => '1 Main Street', 'address_line2' => '', 'city' => 'Town', 'state_code' => $state, 'postal_code' => $zip, 'declared_tax_rate' => $rate];
    // The Selling save as Settings runs it: inside the transaction, then the one email.
    $at = 0;
    $save = static function (array $owner, array $post) use ($pdo, $userOf, &$at): void {
        $at++;
        $pdo->beginTransaction();
        try {
            handle_selling_settings($pdo, $userOf($owner), $post, sprintf('2026-10-17 12:%02d:00', $at));
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        checkout_pause_send_email($pdo, $owner['studio_id']);
    };
    $rate = static fn (array $owner): ?int => studio_tax_international_rate($pdo, $owner['studio_id'])['rate'];
    $selling = static function (array $owner) use ($pdo, $userOf): string {
        ob_start();
        render_selling_settings($userOf($owner), $pdo);
        return (string) ob_get_clean();
    };
    // The first rate box: the US one for PayPal, otherwise the one abroad.
    $rateBox = static fn (string $html): ?string => preg_match('/name="declared_tax_rate" value="([^"]*)"/', $html, $m) ? $m[1] : null;
    $lastMail = static fn (): array => $GLOBALS['mails'][count($GLOBALS['mails']) - 1];
    $readiness = static fn (array $owner): array => studio_tax_readiness($pdo, $owner['studio_id'], new DateTimeImmutable('2026-10-17 13:00:00', new DateTimeZone('UTC')));

    // --- 1. Denmark to Germany: the box still says 25, the Selling save sends it.
    $dane = $studio('DK', 'PayPal');
    $save($dane, $abroad('DK', '1 Strøget', '25'));
    check($rate($dane) === 250000, 'Setup: a Danish studio with 25%');
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=1 WHERE studio_id=?')->execute([$dane['studio_id']]);
    $mailsBefore = count($GLOBALS['mails']);
    $save($dane, $abroad('DE', '2 Unter den Linden', '25'));
    check($rate($dane) === null, 'New country: the old 25% sent by the form is not saved back');
    check($readiness($dane)['reason_code'] === 'declared_tax_rate_needed', 'New country: the existing Tax rate needed state, checkout waits for the rate');
    $page = $selling($dane);
    check($rateBox($page) === '', 'New country: the rate box is empty after the save');
    check(str_contains($page, 'Enter your rate below and save') && str_contains($page, 'data-checkout-pause-step="rate"'), 'New country: the #738 notice on Selling names the step, enter your rate');
    check(count($GLOBALS['mails']) === $mailsBefore + 1 && str_contains($lastMail()['body'], 'it has no tax rate yet. Enter your rate under Selling') && str_contains($lastMail()['html'], 'section=selling'), 'New country: the one email says enter your rate and goes to Selling');
    check(str_contains(checkout_pause_profile_notice($pdo, $dane['studio_id'], '/?section=selling'), 'Go to Selling'), 'New country: You points to Selling');
    // The next Selling save posts the now empty box: the rate stays cleared.
    $save($dane, $abroad('DE', '2 Unter den Linden', ''));
    check($rate($dane) === null && $readiness($dane)['reason_code'] === 'declared_tax_rate_needed', 'The rate stays cleared after the next form save');
    $save($dane, $abroad('DE', '2 Unter den Linden', '19'));
    check($rate($dane) === 190000 && $readiness($dane)['ready'] === true, 'Entering the new rate saves it and the tax is ready again');
    check(str_contains($selling($dane), 'data-checkout-pause-step="turn_on"'), 'Then the one step left is the Buy button');
    // A new number typed in the same click as the new country is the new rate.
    $save($dane, $abroad('AT', '3 Ringstraße', '20'));
    check($rate($dane) === 200000, 'New country with a new number typed in the same click: that number is kept');
    // 25,0 and 25 % are the old number too.
    $save($dane, $abroad('DK', '1 Strøget', '20,0 %'));
    check($rate($dane) === null, 'The old number written another way is not saved back either');

    // --- Same country: the rate stays.
    $other = $studio('DK', 'PayPal');
    $save($other, $abroad('DK', '1 Strøget', '25'));
    $save($other, $abroad('DK', '9 Nyhavn', '25'));
    check($rate($other) === 250000 && $rateBox($selling($other)) === '25', 'Same country, new street: the rate is kept and shown');
    check(!str_contains($selling($other), 'data-tax-rate-moved'), 'Same country: no reminder');

    // --- Abroad to the United States with PayPal: the old 25% is dropped, not refused by the 12% US limit.
    $back = $studio('DK', 'PayPal');
    $save($back, $abroad('DK', '1 Strøget', '25'));
    $save($back, $us('CA', '90012', '25'));
    check($rate($back) === null && $readiness($back)['reason_code'] === 'declared_tax_rate_needed', 'Moving from Denmark to the US with PayPal: the Danish rate is not carried over');
    check(!str_contains($selling($back), 'data-tax-rate-moved'), 'Moving in from abroad: no state reminder, the rate is simply needed');

    // --- 2. US with PayPal, California to Nevada: the box still says 9.5.
    $pat = $studio('US', 'PayPal');
    $save($pat, $us('CA', '90012', '9.5'));
    check($rate($pat) === 95000 && !str_contains($selling($pat), 'data-tax-rate-moved'), 'Setup: California with 9.5%, no reminder');
    $pdo->prepare('UPDATE studio_payment_preferences SET checkout_enabled=1 WHERE studio_id=?')->execute([$pat['studio_id']]);
    $mailsBefore = count($GLOBALS['mails']);
    $save($pat, $us('NV', '89501', '9.5'));
    check($rate($pat) === 95000, 'New state: the typed rate is kept');
    $page = $selling($pat);
    check(str_contains($page, 'You moved to Nevada. Check that this rate is right for it.') && substr_count($page, 'data-tax-rate-moved') === 1 && $rateBox($page) === '9.5', 'New state: one calm line beside the kept rate on Selling');
    check(str_contains($page, 'data-checkout-pause-step="rate_moved"') && str_contains($page, 'You moved to Nevada, so check that your sales tax rate below is right for it and save'), 'New state: the #738 notice on Selling asks to check the rate');
    $you = checkout_pause_profile_notice($pdo, $pat['studio_id'], '/?section=selling');
    check(str_contains($you, 'You moved to Nevada, so check that your sales tax rate under Selling is right for it') && str_contains($you, 'Go to Selling'), 'New state: You says the same and goes to Selling');
    check(count($GLOBALS['mails']) === $mailsBefore + 1 && str_contains($lastMail()['body'], 'You moved to Nevada') && str_contains($lastMail()['html'], 'Go to Selling') && str_contains($lastMail()['html'], 'section=selling'), 'New state: the one email mentions it and goes to Selling');
    // Saving the rate again answers it.
    $save($pat, $us('NV', '89501', '9.5'));
    $page = $selling($pat);
    check(!str_contains($page, 'data-tax-rate-moved') && !str_contains($page, 'You moved to'), 'Saving the rate again clears the reminder');
    check(str_contains($page, 'data-checkout-pause-step="turn_on"') && $rate($pat) === 95000, 'Then the notice moves on to the Buy button, the rate unchanged');

    // A new state with a new rate typed in the same click needs no reminder.
    $save($pat, $us('NY', '10001', '8.875'));
    check($rate($pat) === 88750 && !str_contains($selling($pat), 'data-tax-rate-moved'), 'New state with a new rate typed at once: no reminder');

    // A new state saved under You (no rate box) also asks for the check.
    $userNow = $userOf($pat);
    $pdo->beginTransaction();
    studio_tax_save_settings($pdo, $userNow, ['legal_name' => 'Rowan Studio', 'address_line1' => '5 Lake Road', 'address_line2' => '', 'city' => 'Chicago', 'state_code' => 'IL', 'postal_code' => '60601', 'country_code' => 'US', 'declared_tax_state' => 'NY', 'home_state_registered' => '1'], new DateTimeImmutable('2026-10-17 14:00:00', new DateTimeZone('UTC')));
    $pdo->commit();
    check($rate($pat) === 88750 && str_contains($selling($pat), 'You moved to Illinois. Check that this rate is right for it.'), 'A new state saved under You keeps the rate and shows the reminder on Selling');

    // --- No Cards in the United States: nothing typed, nothing to check.
    $noCards = $studio('US', 'No checkout at all');
    $save($noCards, $us('CA', '90012', ''));
    $save($noCards, $us('OR', '97201', ''));
    $page = $selling($noCards);
    check($rate($noCards) === null && !str_contains($page, 'data-tax-rate-moved') && str_contains($page, 'Nothing to fill in. Checkout adds the right sales tax from your business address.'), 'US with No Cards: no rate, no reminder, Selling unchanged');
    check((string) studio_setting($noCards['studio_id'], STUDIO_TAX_RATE_MOVED_SETTING, '') === '', 'US with No Cards: nothing is remembered');

    // --- Wording: the text helper, no em dashes, US spelling.
    $source = file_get_contents($root . 'checkout_pause.php') . file_get_contents($root . 'selling_settings.php') . file_get_contents($root . 'studio_tax_profile.php');
    check(!str_contains($source, "\u{2014}") && !preg_match('/colour|behaviour|organis/i', $source), 'No em dashes, US spelling');
    check(str_contains($source, "t('settings.selling.rate_moved',") && str_contains($source, "t('checkout_pause.rate_moved',") && str_contains($source, "t('checkout_pause.rate_moved_here',"), 'The new words go through the text helper');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
echo "Tax rate after a move test passed.\n";
