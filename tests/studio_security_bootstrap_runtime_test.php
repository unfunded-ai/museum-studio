<?php

declare(strict_types=1);

function bootstrap_runtime_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function bootstrap_runtime_request(int $port, string $host, string $path = '/'): array
{
    $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorMessage, 3);
    if (!is_resource($socket)) throw new RuntimeException("Could not reach local test server: {$errorMessage}");
    stream_set_timeout($socket, 3);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\n\r\n");
    $response = stream_get_contents($socket);
    fclose($socket);
    if (!is_string($response) || $response === '') throw new RuntimeException('Local test server returned an empty response.');
    [$headerBlock, $body] = array_pad(preg_split("/\r?\n\r?\n/", $response, 2), 2, '');
    $lines = preg_split('/\r?\n/', $headerBlock) ?: [];
    $statusLine = array_shift($lines) ?: '';
    preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})/', $statusLine, $match);
    $headers = [];
    foreach ($lines as $line) {
        if (!str_contains($line, ':')) continue;
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))][] = trim($value);
    }
    return ['status' => (int) ($match[1] ?? 0), 'headers' => $headers, 'body' => $body];
}

$port = random_int(18100, 18999);
$command = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg(dirname(__DIR__) . '/public');
$pipes = [];
$process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
if (!is_resource($process)) throw new RuntimeException('Could not start the local Studio server.');
try {
    foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
    $ready = false;
    for ($attempt = 0; $attempt < 20; $attempt++) {
        usleep(100_000);
        try {
            bootstrap_runtime_request($port, '127.0.0.1:' . $port, '/?page=login');
            $ready = true;
            break;
        } catch (RuntimeException) {
        }
    }
    if (!$ready) throw new RuntimeException('Local Studio server did not become ready.');

    // A copy with no recorded address, asked for on a plain-http name, is never sent anywhere else.
    $plainHttp = bootstrap_runtime_request($port, 'studio.example.test', '/?page=login');
    $where = $plainHttp['headers']['location'][0] ?? '';
    bootstrap_runtime_check($where === '' || preg_match('#^https?://#i', $where) !== 1 || str_starts_with(strtolower($where), 'http://studio.example.test'), 'A plain-http request must never be redirected to another host.');
    bootstrap_runtime_check(!str_starts_with(strtolower($where), 'https://'), 'A copy with no recorded address must not guess an https address.');
    foreach ($plainHttp['headers']['set-cookie'] ?? [] as $cookie) {
        bootstrap_runtime_check(stripos($cookie, 'secure') === false, 'A plain-http session cookie must not be marked Secure, or nobody could sign in.');
    }

    $local = bootstrap_runtime_request($port, '127.0.0.1:' . $port, '/?page=login');
    bootstrap_runtime_check(isset($local['headers']['content-security-policy']), 'The real bootstrap must emit the enforced CSP.');
    bootstrap_runtime_check(($local['headers']['x-content-type-options'][0] ?? '') === 'nosniff', 'The real bootstrap must emit nosniff.');
    bootstrap_runtime_check(!isset($local['headers']['x-powered-by']), 'The real bootstrap must remove PHP version disclosure.');
} finally {
    proc_terminate($process);
    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    proc_close($process);
}

echo "Studio security bootstrap runtime test passed.\n";
