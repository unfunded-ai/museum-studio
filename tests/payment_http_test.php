<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function http_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment HTTP test failed: {$message}\n");
    exit(1);
}

$source = dirname(__DIR__) . '/public/app/payment_http.php';
http_check(is_file($source), 'the allowlisted payment HTTP boundary is missing');
require $source;
http_check(class_exists('CurlPaymentHttpTransport'), 'the production cURL transport is missing');

final class ContractHttpTransport implements PaymentHttpTransport
{
    public int $calls = 0;
    public array $lastHeaders = [];

    public function __construct(private readonly array $response) {}

    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls++;
        $this->lastHeaders = $headers;
        return $this->response;
    }
}

$policy = [
    'hosts' => ['connect.squareupsandbox.com'],
    'methods' => ['POST'],
    'path_patterns' => ['#^/oauth2/token$#'],
];
$transport = new ContractHttpTransport([
    'status' => 200,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"merchant_id":"MLV123"}',
]);
$result = payment_http_json_request($transport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', ['Accept' => 'application/json'], ['code' => 'one-time-code']);
http_check($result === ['merchant_id' => 'MLV123'], 'a successful allowlisted JSON response must be decoded');
http_check($transport->calls === 1, 'the valid request must reach the injected transport exactly once');
http_check(($transport->lastHeaders['Content-Type'] ?? '') === 'application/json', 'JSON requests with a body must declare the application/json media type');

foreach ([
    ['GET', 'https://connect.squareupsandbox.com/oauth2/token'],
    ['POST', 'http://connect.squareupsandbox.com/oauth2/token'],
    ['POST', 'https://evil.example/oauth2/token'],
    ['POST', 'https://connect.squareupsandbox.com/other'],
] as [$method, $url]) {
    $rejected = false;
    try {
        payment_http_json_request($transport, $policy, $method, $url, [], null);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    http_check($rejected, "the request boundary must reject {$method} {$url}");
}
http_check($transport->calls === 1, 'rejected requests must never reach the network transport');

$failureTransport = new ContractHttpTransport([
    'status' => 401,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"access_token":"must-not-leak","message":"provider detail"}',
]);
$safeFailure = false;
try {
    payment_http_json_request($failureTransport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', [], null);
} catch (PaymentProviderRequestException $exception) {
    $safeFailure = $exception->providerCode() === 'provider_http_401'
        && !str_contains($exception->getMessage(), 'must-not-leak')
        && !str_contains($exception->getMessage(), 'provider detail');
}
http_check($safeFailure, 'provider failures must expose only a copy-safe normalized code');

$codedFailureTransport = new ContractHttpTransport([
    'status' => 422,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"name":"NOT_AUTHORIZED","details":[{"issue":"PAYEE_ACCOUNT_RESTRICTED","description":"must-not-leak"}],"debug_id":"private-debug-id"}',
]);
$codedFailure = '';
try {
    payment_http_json_request($codedFailureTransport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', [], null);
} catch (PaymentProviderRequestException $exception) {
    $codedFailure = $exception->providerCode();
}
http_check($codedFailure === 'provider_http_422_not_authorized_payee_account_restricted', 'provider failures must retain only allowlisted status/name/issue evidence');

$squareFailureTransport = new ContractHttpTransport([
    'status' => 400,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"errors":[{"category":"INVALID_REQUEST_ERROR","code":"BAD_REQUEST","field":"idempotency_key","detail":"must-not-leak"}]}',
]);
$squareFailure = '';
try {
    payment_http_json_request($squareFailureTransport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', [], null);
} catch (PaymentProviderRequestException $exception) {
    $squareFailure = $exception->providerCode();
}
http_check(str_starts_with($squareFailure, 'provider_http_400_invalid_request_error_bad_request'), 'Square failures must retain only the structured category and code');
http_check(!str_contains($squareFailure, 'must-not-leak'), 'Square provider details must not enter the copy-safe code');

$graphqlFailure=payment_http_safe_provider_code(200,'{"errors":[{"message":"must-not-leak","path":["draftOrders"],"extensions":{"code":"ACCESS_DENIED"}}]}');
http_check($graphqlFailure==='provider_http_200_access_denied_draftorders','GraphQL failures must retain only the structured extension code and field path');

$stripeFailureTransport = new ContractHttpTransport([
    'status' => 403,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"error":{"code":"oauth_not_supported","message":"must-not-leak","request_log_url":"https://dashboard.stripe.com/private"}}',
]);
$stripeFailure = '';
try {
    payment_http_json_request($stripeFailureTransport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', [], null);
} catch (PaymentProviderRequestException $exception) {
    $stripeFailure = $exception->providerCode();
}
http_check($stripeFailure === 'provider_http_403_oauth_not_supported', 'Stripe failures must retain only the nested copy-safe error code');

$stripeValidationTransport = new ContractHttpTransport([
    'status' => 400,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"error":{"type":"invalid_request_error","param":"payment_method","message":"must-not-leak","request_log_url":"https://dashboard.stripe.com/private"}}',
]);
$stripeValidationFailure = '';
try {
    payment_http_json_request($stripeValidationTransport, $policy, 'POST', 'https://connect.squareupsandbox.com/oauth2/token', [], null);
} catch (PaymentProviderRequestException $exception) {
    $stripeValidationFailure = $exception->providerCode();
}
http_check($stripeValidationFailure === 'provider_http_400_invalid_request_error_payment_method', 'Stripe validation failures must retain only nested copy-safe type and parameter identifiers');

$formTransport = new ContractHttpTransport([
    'status' => 200,
    'headers' => ['content-type' => 'application/json'],
    'body' => '{"id":"pi_test_17"}',
]);
$formResult = payment_http_form_request(
    $formTransport,
    ['hosts' => ['api.stripe.com'], 'methods' => ['POST'], 'path_patterns' => ['#^/v1/payment_intents$#']],
    'POST',
    'https://api.stripe.com/v1/payment_intents',
    ['Authorization' => 'Bearer test'],
    ['amount' => '100', 'currency' => 'usd']
);
http_check($formResult === ['id' => 'pi_test_17'], 'form-encoded provider APIs must use the same allowlisted response boundary');

fwrite(STDOUT, "PASS: payment HTTP requests are allowlisted, injectable, and copy-safe on failure.\n");
