<?php

declare(strict_types=1);

// PayPal with the artist's own codes, tested only through a fake transport. No network.

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_providers/provider.php';
require dirname(__DIR__) . '/public/app/payment_http.php';
require dirname(__DIR__) . '/public/app/payment_providers/paypal.php';

function paypal_adapter_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "PayPal adapter test failed: {$message}\n");
    exit(1);
}

final class PayPalAdapterTransport implements PaymentHttpTransport
{
    public array $requests = [];
    public function __construct(public array $responses) {}
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        $next = array_shift($this->responses);
        if ($next === null) throw new RuntimeException('Unexpected extra request to ' . $url);
        return $next;
    }
}

$ok = static fn(array|string $body): array => ['status' => 200, 'headers' => [], 'body' => is_array($body) ? json_encode($body) : $body];
$tokenOk = $ok('{"access_token":"ACCESS_TOKEN_abcdefghijklmnopqrstuvwxyz"}');
$clientId = 'AbCdEfGhIjKlMnOpQrStUvWx';
$secret = 'SECRET_VALUE_never_shown_1234567890';

// 1. Codes check: Basic auth to the live host, nothing else.
$transport = new PayPalAdapterTransport([$tokenOk, $tokenOk]);
$adapter = new PayPalPaymentAdapter($transport, $clientId, $secret);
paypal_adapter_check($adapter->checkCodes() === true, 'good codes must pass the check');
paypal_adapter_check($transport->requests[0]['url'] === 'https://api-m.paypal.com/v1/oauth2/token', 'live codes are checked on the live host');
paypal_adapter_check(($transport->requests[0]['headers']['Authorization'] ?? '') === 'Basic ' . base64_encode($clientId . ':' . $secret), 'the codes travel as Basic authorization');
paypal_adapter_check($adapter->refreshReadiness([])['lifecycle_state'] === 'ready', 'a token check is the readiness check');

// 2. Refused codes surface as a provider failure code, never raw text.
$transport = new PayPalAdapterTransport([['status' => 401, 'headers' => [], 'body' => '{"error":"invalid_client","error_description":"Client Authentication failed"}']]);
$refused = null;
try { (new PayPalPaymentAdapter($transport, $clientId, $secret))->checkCodes(); } catch (PaymentProviderRequestException $e) { $refused = $e; }
paypal_adapter_check($refused !== null && $refused->providerCode() === 'provider_http_401', 'refused codes must give a safe 401 code');
paypal_adapter_check(!str_contains($refused->getMessage(), 'Client Authentication') && !str_contains($refused->getMessage(), $secret), 'PayPal text and the Secret must not leak through the error');

// 3. Checkout creation: the artist's account only. No partner, no payee, no attribution.
$taxAddress = ['address_line1' => '1 Main St', 'city' => 'Los Angeles', 'state_code' => 'CA', 'postal_code' => '90001', 'country_code' => 'US'];
$fingerprint = government_tax_delivery_fingerprint(government_tax_normalize_delivery_address($taxAddress));
$checkout = [
    'checkout_id' => str_repeat('a', 32), 'idempotency_key' => 'idem-1234', 'tax_snapshot_sha256' => str_repeat('b', 64),
    'currency_code' => 'USD', 'amount_minor' => 12345, 'artwork_minor' => 10000, 'shipping_minor' => 1500, 'tax_minor' => 845,
    'artwork_tax_minor' => 0, 'shipping_tax_minor' => 0, 'item_title' => 'Blue Field', 'buyer_name' => 'Pat Buyer',
    'buyer_address_line1' => '1 Main St', 'buyer_city' => 'Los Angeles', 'buyer_state_code' => 'CA', 'buyer_postal_code' => '90001', 'buyer_country_code' => 'US',
    'buyer_postal_fingerprint' => $fingerprint,
    'success_url' => 'https://studio.example.test/return', 'cancel_url' => 'https://studio.example.test/cancel',
    'provider_checkout_reference' => 'ORDER12345',
];
$transport = new PayPalAdapterTransport([$tokenOk, $ok('{"id":"ORDER12345","status":"PAYER_ACTION_REQUIRED","links":[{"rel":"payer-action","href":"https://www.paypal.com/checkoutnow?token=ORDER12345"}]}')]);
$created = (new PayPalPaymentAdapter($transport, $clientId, $secret))->createCheckout(['environment' => 'live'], $checkout);
paypal_adapter_check($created['provider_checkout_reference'] === 'ORDER12345' && str_starts_with($created['redirect_url'], 'https://www.paypal.com/'), 'the buyer is sent to www.paypal.com');
$orderRequest = $transport->requests[1];
paypal_adapter_check($orderRequest['url'] === 'https://api-m.paypal.com/v2/checkout/orders', 'the order is created on the live host');
paypal_adapter_check(($orderRequest['headers']['PayPal-Request-Id'] ?? '') === 'idem-1234', 'order creation carries the stable idempotency key');
$sent = json_decode((string) $orderRequest['body'], true);
paypal_adapter_check($sent['purchase_units'][0]['amount']['value'] === '123.45' && $sent['purchase_units'][0]['amount']['currency_code'] === 'USD', 'the order carries the frozen total');
paypal_adapter_check(!str_contains(strtolower((string) $orderRequest['body']), 'payee') && !str_contains(strtolower((string) $orderRequest['body']), 'merchant_id') && !str_contains(strtolower((string) $orderRequest['body']), 'partner'), 'the order names no payee, merchant or partner');
foreach ($orderRequest['headers'] as $name => $value) {
    paypal_adapter_check(!preg_match('/partner|attribution|auth-assertion|bn-code/i', (string) $name), 'no partner, attribution or assertion header: ' . $name);
}
paypal_adapter_check(!str_contains(json_encode($transport->requests[1]), $secret), 'the Secret is only ever sent in the token request');

// 4. Return: PayPal is asked for the truth; a tampered amount or currency is refused and nothing is confirmed.
$order = static fn(string $value, string $currency, string $status, array $extra = []): array => [
    'id' => 'ORDER12345', 'status' => $status,
    'purchase_units' => [[
        'custom_id' => str_repeat('a', 32), 'invoice_id' => str_repeat('b', 64),
        'amount' => ['value' => $value, 'currency_code' => $currency],
        'shipping' => ['address' => ['address_line_1' => '1 Main St', 'admin_area_2' => 'Los Angeles', 'admin_area_1' => 'CA', 'postal_code' => '90001', 'country_code' => 'US']],
    ] + $extra],
    'payer' => ['email_address' => 'pat@example.test', 'name' => ['given_name' => 'Pat', 'surname' => 'Buyer']],
];
foreach ([['100.00', 'USD'], ['123.45', 'EUR']] as [$value, $currency]) {
    $transport = new PayPalAdapterTransport([$tokenOk, $ok($order($value, $currency, 'COMPLETED'))]);
    $threw = false;
    try { (new PayPalPaymentAdapter($transport, $clientId, $secret))->refreshCheckout(['environment' => 'live'], $checkout); } catch (RuntimeException) { $threw = true; }
    paypal_adapter_check($threw, "a tampered {$value} {$currency} order must be refused");
}
$tamperedId = $order('123.45', 'USD', 'COMPLETED');
$tamperedId['purchase_units'][0]['custom_id'] = str_repeat('c', 32);
$transport = new PayPalAdapterTransport([$tokenOk, $ok($tamperedId)]);
$threw = false;
try { (new PayPalPaymentAdapter($transport, $clientId, $secret))->refreshCheckout(['environment' => 'live'], $checkout); } catch (RuntimeException) { $threw = true; }
paypal_adapter_check($threw, 'an order for a different checkout must be refused');

// 5. Approved order is captured with its own idempotency key; only a completed capture counts as paid.
$captured = $order('123.45', 'USD', 'COMPLETED', ['payments' => ['captures' => [['id' => 'CAP1', 'status' => 'COMPLETED', 'amount' => ['value' => '123.45', 'currency_code' => 'USD']]]]]);
$transport = new PayPalAdapterTransport([$tokenOk, $ok($order('123.45', 'USD', 'APPROVED')), $tokenOk, $ok($captured)]);
$truth = (new PayPalPaymentAdapter($transport, $clientId, $secret))->refreshCheckout(['environment' => 'live'] , $checkout);
paypal_adapter_check($truth['payment_state'] === 'confirmed' && $truth['provider_payment_reference'] === 'CAP1' && $truth['amount_minor'] === 12345, 'a completed capture confirms the payment');
$captureRequest = end($transport->requests);
paypal_adapter_check(str_ends_with($captureRequest['url'], '/ORDER12345/capture') && ($captureRequest['headers']['PayPal-Request-Id'] ?? '') === 'idem-1234-capture', 'capture uses its own stable idempotency key');
$transport = new PayPalAdapterTransport([$tokenOk, $ok($order('123.45', 'USD', 'CREATED'))]);
$pending = (new PayPalPaymentAdapter($transport, $clientId, $secret))->refreshCheckout(['environment' => 'live'], $checkout);
paypal_adapter_check($pending['payment_state'] === 'pending' && count($transport->requests) === 2, 'an order the buyer has not approved stays pending and is never captured');

// 6. Disconnect is local; nothing is sent to PayPal.
$transport = new PayPalAdapterTransport([]);
$revoked = (new PayPalPaymentAdapter($transport, $clientId, $secret))->revoke([]);
paypal_adapter_check(!empty($revoked['remote_revoked']) && $transport->requests === [], 'disconnect needs no call to PayPal');

// 7. Hosts: the adapter may only talk to the PayPal API host it was built for.
paypal_adapter_check(!preg_match('/getenv|payment_provider_env/', (string) file_get_contents(dirname(__DIR__) . '/public/app/payment_providers/paypal.php')), 'the adapter reads no environment variable');

fwrite(STDOUT, "PASS: PayPal adapter uses the artist's own codes, sends no partner fields, verifies every return and refuses tampering.\n");
