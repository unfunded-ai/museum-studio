<?php
declare(strict_types=1);

// Connecting PayPal with the artist's own Client ID and Secret, on a disposable database and a fake
// transport. Nothing here can reach PayPal. The Secret is checked against every table, the rendered
// page, every message and the error log.

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$dbPassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test') . '_paypal_own';
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) throw new RuntimeException('Loopback database only.');
$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$configPath = $root . '/public/app/config.local.php';
$configBackup = is_file($configPath) ? file_get_contents($configPath) : null;
file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export(['installed' => true, 'app_key' => bin2hex(random_bytes(32)),
    'database' => ['host' => $host, 'port' => $port, 'name' => $database, 'user' => $dbUser, 'password' => $dbPassword],
    'app' => ['public_origin' => 'https://mariapaints.example'],
    'mail' => ['api_key' => ''], 'signups' => ['alert_email' => '']], true) . ";\n");
$errorLog = tempnam(sys_get_temp_dir(), 'ppown');
ini_set("log_errors", "1"); register_shutdown_function(static function () use ($errorLog) { $e = error_get_last(); if ($e && in_array($e["type"], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) fwrite(STDERR, "FATAL: " . $e["message"] . " at " . $e["file"] . ":" . $e["line"] . "\n"); });
ini_set('error_log', $errorLog);

function own_check(bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "PayPal own-codes test failed: {$message}\n"); exit(1); } }

require $root . '/public/app/bootstrap.php';
require_once $root . '/public/app/payment_connections.php';
require_once $root . '/public/app/modules.php';

final class OwnTransport implements PaymentHttpTransport
{
    public array $requests = [];
    /** @param array<int,array|Throwable> $responses */
    public function __construct(public array $responses) {}
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        $next = array_shift($this->responses);
        if ($next === null) throw new RuntimeException('Unexpected extra request to ' . $url);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
}

try {
    $_SESSION = [];
    $pdo = db();
    $tokenOk = ['status' => 200, 'headers' => [], 'body' => '{"access_token":"ACCESS_TOKEN_abcdefghijklmnopqrstuvwxyz"}'];
    $refused = ['status' => 401, 'headers' => [], 'body' => '{"error":"invalid_client","error_description":"Client Authentication failed"}'];
    $clientId = 'AbCdEf1234567890LiveClientId';
    $secret = 'SECRETvalueNEVERshown0987654321xyz';
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $stamp = $now->format('Y-m-d H:i:s');

    $userId = create_artist_account('own-codes@example.test', 'Own-codes-password-2026!', 'Own Codes', 'Own Codes Studio');
    $studioId = (int) $pdo->query('SELECT id FROM studios WHERE owner_user_id=' . $userId)->fetchColumn();
    $user = ['id' => $userId, 'studio_id' => $studioId, 'studio_role' => 'owner', 'currency_code' => 'USD', 'email' => 'own-codes@example.test'];
    $store = new PdoPaymentDepartmentStore($pdo);
    $store->initializePreference($studioId, 'USD', 'paypal', $stamp);
    payment_department_select_provider($store, $studioId, $userId, 'paypal', 'live', $now);
    save_studio_setting($pdo, $studioId, payment_provider_choice_setting_key(), true);
    $cipher = payment_credential_cipher();
    $creds = static fn(): int => (int) $pdo->query('SELECT COUNT(*) FROM payment_connection_credentials')->fetchColumn();
    $messages = [];

    // 1. Wrong codes: PayPal refuses live and sandbox. Nothing stored, plain words.
    $transport = new OwnTransport([$refused, $refused]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now);
    $messages[] = $r['message'];
    own_check(!$r['ok'] && $r['message'] === 'PayPal did not accept these codes. Copy the Client ID and the Secret again from the Live tab in PayPal.', 'wrong codes need the exact plain message: ' . $r['message']);
    own_check($creds() === 0, 'wrong codes must store nothing');
    own_check(($store->loadConnections($studioId, 'live')['paypal']['lifecycle_state'] ?? 'selected') !== 'enabled', 'wrong codes must not connect');

    // 2. Test (sandbox) codes: live refuses, sandbox accepts. Told to switch to Live, nothing stored, sandbox asked once.
    $transport = new OwnTransport([$refused, $tokenOk]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now);
    $messages[] = $r['message'];
    own_check(!$r['ok'] && $r['message'] === 'These are PayPal test codes. In PayPal, switch from Sandbox to Live and copy the Live codes.', 'test codes need the test-codes message: ' . $r['message']);
    own_check($creds() === 0 && count($transport->requests) === 2, 'test codes store nothing and the test host is asked exactly once');
    own_check(str_contains($transport->requests[0]['url'], 'https://api-m.paypal.com/') && str_contains($transport->requests[1]['url'], 'https://api-m.sandbox.paypal.com/'), 'live is asked first, then the test host');

    // 3. PayPal unreachable: its own message, one request only, nothing stored.
    $transport = new OwnTransport([new RuntimeException('timeout')]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now);
    $messages[] = $r['message'];
    own_check(!$r['ok'] && $r['message'] === 'PayPal could not be reached from your web host. Try again in a minute.' && count($transport->requests) === 1 && $creds() === 0, 'unreachable PayPal needs its own message and stores nothing');
    $transport = new OwnTransport([['status' => 503, 'headers' => [], 'body' => 'down']]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now);
    own_check(!$r['ok'] && $r['code'] === 'unreachable' && $creds() === 0, 'a PayPal outage is not "wrong codes"');

    // 4. Codes that cannot be real are refused with no call at all.
    $transport = new OwnTransport([]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, 'short', 'x y', $now);
    own_check(!$r['ok'] && $transport->requests === [] && $creds() === 0, 'malformed codes are refused without calling PayPal');
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, '', '', $now);
    own_check(!$r['ok'] && $r['code'] === 'missing', 'empty fields ask for both codes');

    // 5. Good codes: connected, encrypted, checkout still off.
    $transport = new OwnTransport([$tokenOk]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now);
    $messages[] = $r['message'];
    own_check($r['ok'] && $r['code'] === 'connected', 'good codes connect');
    own_check(count($transport->requests) === 1 && str_contains($transport->requests[0]['url'], 'https://api-m.paypal.com/v1/oauth2/token'), 'good codes need one live token check');
    $connection = $store->loadConnections($studioId, 'live')['paypal'];
    own_check($connection['lifecycle_state'] === 'enabled' && !empty($connection['capabilities']['production_authorized']), 'PayPal is marked connected and ready');
    own_check((int) $store->loadPreference($studioId)['checkout_enabled'] === 0, 'connecting never switches checkout on');
    own_check($creds() === 1, 'one credential row is stored');
    // Never plaintext anywhere in the database.
    $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $dump = json_encode($pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
        own_check(!str_contains((string) $dump, $secret), "the Secret appears in plain text in {$table}");
        own_check(!str_contains((string) $dump, $clientId), "the full Client ID appears in plain text in {$table}");
        own_check(!str_contains((string) $dump, base64_encode($secret)), "the Secret appears base64 encoded in {$table}");
    }
    // But the app can read it back for checkout.
    $hydrated = payment_recovery_hydrate_connection($store, $connection, false);
    own_check($hydrated['paypal_client_id'] === $clientId && $hydrated['paypal_secret'] === $secret, 'the stored codes decrypt for checkout');
    $other = $store->loadCredentialBundle($studioId, (int) $connection['id']);
    $wrongContext = false;
    try { payment_decrypt_credential_bundle($cipher, $other, 'payment-credential:' . ($studioId + 1) . ':paypal:live:' . $connection['id']); } catch (Throwable) { $wrongContext = true; }
    own_check($wrongContext, 'the codes do not decrypt for another studio');

    // 6. The rendered Payments page: shortened Client ID, never the Secret, never the full Client ID.
    $context = ['tax_readiness' => ['ready' => true, 'reason_code' => 'ready', 'seller_state' => 'CA', 'verified_at' => $stamp, 'source_version' => 'x'],
        'preference' => $store->loadPreference($studioId), 'connections' => $store->loadConnections($studioId, 'live')];
    if (!function_exists('render_app_start')) { function render_app_start(array $u, string $t, string $p, bool $w = false, string $c = ''): void { echo '<main>'; } }
    if (!function_exists('render_app_end')) { function render_app_end(): void { echo '</main>'; } }
    ob_start();
    render_getting_paid_page($user, $context);
    $page = (string) ob_get_clean();
    own_check(str_contains($page, 'AbCdEf') && !str_contains($page, $secret) && !str_contains($page, $clientId), 'the page shows a shortened Client ID and never the Secret');
    own_check(!str_contains($page, 'name="paypal_secret"') && str_contains($page, 'Disconnect PayPal'), 'a connected page offers Disconnect, not the code boxes');

    // 7. Check connection: PayPal refuses the saved codes later, checkout goes off, nothing is shown raw.
    $store->saveCredentialBundle($studioId, (int) $connection['id'], $other, $stamp); // unchanged, proves re-save is safe
    $transport = new OwnTransport([new RuntimeException('network')]);
    $r = payment_paypal_recheck($pdo, $transport, $user, $now);
    own_check(!$r['ok'] && $r['code'] === 'unreachable', 'an unreachable PayPal during a check changes nothing');
    own_check(($store->loadConnections($studioId, 'live')['paypal']['lifecycle_state'] ?? '') === 'enabled', 'an unreachable PayPal leaves the connection as it was');
    $transport = new OwnTransport([$refused]);
    $r = payment_paypal_recheck($pdo, $transport, $user, $now);
    $messages[] = $r['message'];
    own_check(!$r['ok'] && $r['code'] === 'codes_gone', 'refused saved codes are reported');
    own_check(($store->loadConnections($studioId, 'live')['paypal']['lifecycle_state'] ?? '') === 'restricted', 'refused saved codes stop checkout');
    // Reconnect works from the restricted state, and a working check then says so.
    $transport = new OwnTransport([$tokenOk]);
    own_check(payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now)['ok'], 'connecting again works after a refusal');
    $transport = new OwnTransport([$tokenOk]);
    $r = payment_paypal_recheck($pdo, $transport, $user, $now);
    own_check($r['ok'] && $r['code'] === 'checked', 'a working connection passes the check');

    // 8. Only the owner can do any of it.
    $transport = new OwnTransport([$tokenOk]);
    $r = payment_paypal_connect($pdo, $cipher, $transport, ['studio_role' => 'member'] + $user, $clientId, $secret, $now);
    own_check(!$r['ok'] && $transport->requests === [], 'a non-owner cannot connect');

    // 9. Disconnect: the codes are removed and the card is "not connected".
    $r = payment_paypal_disconnect($pdo, $user, $now);
    $messages[] = $r['message'];
    own_check($r['ok'] && $creds() === 0, 'disconnect removes the stored codes');
    $after = $store->loadConnections($studioId, 'live')['paypal'] ?? null;
    own_check(is_array($after) && $after['lifecycle_state'] === 'disconnected' && (int) $store->loadPreference($studioId)['checkout_enabled'] === 0, 'disconnect leaves PayPal not connected with checkout off');
    $context['preference'] = $store->loadPreference($studioId);
    $context['connections'] = $store->loadConnections($studioId, 'live');
    ob_start();
    render_getting_paid_page($user, $context);
    $page = (string) ob_get_clean();
    own_check(str_contains($page, 'name="paypal_secret"') && !str_contains($page, 'Disconnect PayPal</button>'), 'after disconnect the code boxes are back');
    $loadFailed = false;
    try { payment_recovery_hydrate_connection($store, $after, false); } catch (Throwable) { $loadFailed = true; }
    own_check($loadFailed, 'no codes can be loaded after disconnect');

    // 10. No Cards still works and is stored explicitly.
    payment_department_select_provider($store, $studioId, $userId, 'no_checkout', 'live', $now);
    own_check($store->loadPreference($studioId)['selected_provider'] === 'no_checkout' && (int) $store->loadPreference($studioId)['checkout_enabled'] === 0, 'No Cards can be chosen and keeps checkout off');
    $notChosen = payment_paypal_connect($pdo, $cipher, new OwnTransport([]), $user, $clientId, $secret, $now);
    own_check(!$notChosen['ok'] && $notChosen['code'] === 'not_chosen', 'codes are not accepted while No Cards is chosen');
    payment_department_select_provider($store, $studioId, $userId, 'paypal', 'live', $now);

    // 11. Nothing said anywhere contains a code: messages, audit rows, error log.
    foreach ($messages as $message) own_check(!str_contains($message, $secret) && !str_contains($message, $clientId) && !str_contains($message, 'Client Authentication'), 'a message leaked a code or raw PayPal text');
    $audit = json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
    own_check(!str_contains((string) $audit, $secret) && !str_contains((string) $audit, $clientId), 'the audit log holds no code');
    $logged = (string) file_get_contents($errorLog);
    own_check(!str_contains($logged, $secret) && !str_contains($logged, $clientId), 'the error log holds no code');

    // 12. No environment variable is read anywhere in the payment code.
    $files = array_merge(glob($root . '/public/app/payment_*.php') ?: [], glob($root . '/public/app/payment_providers/*.php') ?: []);
    own_check(count($files) > 8, 'the payment files were found');
    foreach ($files as $file) {
        $code = (string) file_get_contents($file);
        own_check(!preg_match('/getenv\s*\(|\$_ENV|\$_SERVER\[\s*[\'"]STUDIO_|payment_provider_env/', $code), basename($file) . ' reads an environment variable');
        own_check(!preg_match('/merchant_id|PayPal-Partner|PayPal-Auth-Assertion|attribution_id|BN-Code/i', preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $code)), basename($file) . ' mentions a partner field');
    }
    own_check(!is_file($root . '/public/app/payment_providers/mollie.php') && !is_file($root . '/public/app/payment_providers/shopify.php'), 'Mollie and Shopify are gone');

    // 13. Pay-but-never-return: an approved order is captured on recovery; a never-approved one expires; a tampered amount pays nothing.
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,shipping_price_mode,shipping_charge_minor,shipping_cost_minor,created_at,updated_at) VALUES (:studio,:owner,'OWN-1','Quiet Signal','Painting',2026,'Oil',10000,'USD','published','available','active',1,'separate',1500,700,:c,:u)")
        ->execute(['studio' => $studioId, 'owner' => $userId, 'c' => $stamp, 'u' => $stamp]);
    $artworkId = (int) $pdo->lastInsertId();
    $transport = new OwnTransport([$tokenOk]);
    own_check(payment_paypal_connect($pdo, $cipher, $transport, $user, $clientId, $secret, $now)['ok'], 'reconnected for the recovery checks');
    $connection = $store->loadConnections($studioId, 'live')['paypal'];
    $address = ['address_line1' => '1 Main St', 'city' => 'Los Angeles', 'state_code' => 'CA', 'postal_code' => '90001', 'country_code' => 'US'];
    $fingerprint = government_tax_delivery_fingerprint(government_tax_normalize_delivery_address($address));
    $taxJson = json_encode(['snapshot_version' => 'government-tax-v1', 'tax_reason_code' => 'destination_not_registered', 'tax_minor' => 0, 'amount_minor' => 11500], JSON_THROW_ON_ERROR);
    $makeCheckout = static function (string $id, string $reference, string $created) use ($store, $studioId, $artworkId, $connection, $fingerprint, $taxJson): array {
        $checkout = ['checkout_id' => $id, 'studio_id' => $studioId, 'artwork_id' => $artworkId, 'connection_id' => (int) $connection['id'], 'sale_id' => null, 'provider' => 'paypal', 'environment' => 'live',
            'checkout_state' => 'pending', 'payment_state' => 'pending', 'refund_state' => 'not_started', 'dispute_state' => 'none', 'connection_evidence_hash' => (string) $connection['evidence_hash'],
            'inventory_id' => 'OWN-1', 'item_title' => 'Quiet Signal', 'artwork_minor' => 10000, 'shipping_minor' => 1500, 'shipping_price_mode' => 'separate', 'shipping_terms_note' => 'Insured', 'tax_minor' => 0,
            'buyer_country_code' => 'US', 'buyer_state_code' => 'CA', 'buyer_address_line1' => '1 Main St', 'buyer_city' => 'Los Angeles', 'buyer_postal_code' => '90001', 'buyer_postal_fingerprint' => $fingerprint,
            'artwork_tax_minor' => 0, 'shipping_tax_minor' => 0, 'tax_rate_millionths' => 0, 'tax_reason_code' => 'destination_not_registered', 'tax_rule_version' => 'government-tax-v1', 'tax_source_version_ids_json' => '[]',
            'tax_snapshot_json' => $taxJson, 'tax_snapshot_sha256' => hash('sha256', $taxJson), 'amount_minor' => 11500, 'currency_code' => 'USD', 'idempotency_key' => 'studio-checkout-' . $id,
            'provider_checkout_reference' => $reference, 'provider_redirect_url' => 'https://www.paypal.com/checkoutnow?token=' . $reference, 'provider_payment_reference' => null, 'provider_refund_reference' => null, 'failure_code' => null,
            'expires_at' => gmdate('Y-m-d H:i:s', strtotime($created) + 1800), 'paid_at' => null, 'refunded_at' => null, 'created_at' => $created, 'updated_at' => $created];
        $store->createCheckout($checkout);
        return $checkout;
    };
    $orderJson = static fn(string $id, string $checkoutId, string $amount, string $status, bool $captured = false): array => ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => $id, 'status' => $status,
        'purchase_units' => [['custom_id' => $checkoutId, 'invoice_id' => hash('sha256', $GLOBALS['taxJson']), 'amount' => ['value' => $amount, 'currency_code' => 'USD'],
            'shipping' => ['address' => ['address_line_1' => '1 Main St', 'admin_area_2' => 'Los Angeles', 'admin_area_1' => 'CA', 'postal_code' => '90001', 'country_code' => 'US']]]
            + ($captured ? ['payments' => ['captures' => [['id' => 'CAP-' . $id, 'status' => 'COMPLETED', 'amount' => ['value' => $amount, 'currency_code' => 'USD']]]]] : [])],
        'payer' => ['email_address' => 'buyer@example.test', 'name' => ['given_name' => 'Pat', 'surname' => 'Buyer']]])];
    $minutesAgo = static fn(int $m): string => gmdate('Y-m-d H:i:s', time() - $m * 60);
    $tamperedId = md5('tampered'); $approvedId = md5('approved'); $abandonedId = md5('abandoned'); $freshId = md5('fresh');
    $makeCheckout($tamperedId, 'ORD-TAMPER', $minutesAgo(10));
    $makeCheckout($approvedId, 'ORD-APPROVED', $minutesAgo(20));
    $makeCheckout($abandonedId, 'ORD-ABANDONED', $minutesAgo(400));
    $makeCheckout($freshId, 'ORD-FRESH', $minutesAgo(1));
    $stateOf = static fn(string $id): array => $pdo->query("SELECT checkout_state,payment_state,sale_id,failure_code FROM payment_checkouts WHERE checkout_id='" . $id . "'")->fetch(PDO::FETCH_ASSOC);
    // PayPal answers by order, whatever order the app asks in.
    $transport = new class($tokenOk, [
        'ORD-TAMPER' => [$orderJson('ORD-TAMPER', $tamperedId, '1.00', 'COMPLETED', true)],
        'ORD-APPROVED' => [$orderJson('ORD-APPROVED', $approvedId, '115.00', 'APPROVED'), $orderJson('ORD-APPROVED', $approvedId, '115.00', 'COMPLETED', true)],
    ]) implements PaymentHttpTransport {
        public array $requests = [];
        public function __construct(private array $token, private array $orders) {}
        public function request(string $method, string $url, array $headers, ?string $body): array
        {
            $this->requests[] = compact('method', 'url', 'headers', 'body');
            if (str_contains($url, '/v1/oauth2/token')) return $this->token;
            foreach ($this->orders as $id => $queue) {
                if (str_contains($url, '/' . $id)) { $reply = array_shift($this->orders[$id]); if ($reply === null) throw new RuntimeException('Unexpected extra request for ' . $id); return $reply; }
            }
            throw new RuntimeException('PayPal was asked about an order it should not be asked about: ' . $url);
        }
    };
    $looked = payment_checkout_recover_pending($store, $studioId, null, new DateTimeImmutable('now', new DateTimeZone('UTC')), 10, $transport);
    own_check($looked === 2, 'recovery looks only at checkouts old enough to be abandoned and not yet too old: ' . $looked);
    $t = $stateOf($tamperedId);
    own_check(empty($t['sale_id']) && $t['payment_state'] !== 'confirmed', 'a tampered amount on return pays nothing');
    own_check((int) $pdo->query("SELECT COUNT(*) FROM sales")->fetchColumn() === 1, 'exactly one sale exists: the verified capture');
    $a = $stateOf($approvedId);
    own_check(!empty($a['sale_id']) && $a['payment_state'] === 'confirmed', 'an approved order is captured and recorded only after PayPal confirms the capture');
    own_check((string) $pdo->query("SELECT availability_status FROM artworks WHERE id=" . $artworkId)->fetchColumn() === 'sold', 'the work is sold only after the confirmed capture');
    $captureCall = null;
    foreach ($transport->requests as $request) if (str_ends_with($request['url'], '/capture')) $captureCall = $request;
    own_check($captureCall !== null && ($captureCall['headers']['PayPal-Request-Id'] ?? '') === 'studio-checkout-' . $approvedId . '-capture', 'capture carries its own idempotency key');
    $ab = $stateOf($abandonedId);
    own_check($ab['checkout_state'] === 'expired' && $ab['failure_code'] === 'never_approved' && empty($ab['sale_id']), 'a checkout nobody approved closes after three hours without a sale');
    own_check($stateOf($freshId)['checkout_state'] === 'pending', 'a checkout the buyer may still be completing is left alone');

    echo "PASS: PayPal connects with the artist's own codes, stores them encrypted, never shows them, refuses tampering and settles abandoned checkouts.\n";
} finally {
    if ($configBackup === null) @unlink($configPath); else file_put_contents($configPath, $configBackup);
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    if (isset($errorLog) && is_file($errorLog)) unlink($errorLog);
}
