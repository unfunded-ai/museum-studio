<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/request_security.php';

function security_header_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$cloudflareRanges = cloudflare_proxy_cidrs();
security_header_check(in_array('173.245.48.0/20', $cloudflareRanges, true), 'The bundled trusted-proxy list must include Cloudflare IPv4 origins.');
security_header_check(in_array('2606:4700::/32', $cloudflareRanges, true), 'The bundled trusted-proxy list must include Cloudflare IPv6 origins.');

$trustedProxy = request_security_policy([
    'REMOTE_ADDR' => '173.245.48.10',
    'HTTP_HOST' => 'studio.example.com',
    'REQUEST_URI' => '/',
    'HTTP_X_FORWARDED_PROTO' => 'https',
], ['173.245.48.0/20']);
security_header_check($trustedProxy['redirect'] === null && $trustedProxy['start_session'] === true, 'A trusted HTTPS proxy request must reach the application.');
security_header_check(isset($trustedProxy['headers']['Strict-Transport-Security']), 'HTTPS responses must include HSTS.');
security_header_check(!str_contains($trustedProxy['headers']['Content-Security-Policy'], "script-src 'self' 'unsafe-inline'"), 'Authenticated CSP must not allow arbitrary inline scripts.');
security_header_check(str_contains($trustedProxy['headers']['Content-Security-Policy'], "script-src-attr 'none'"), 'Inline event-handler attributes must be blocked.');
security_header_check(str_contains($trustedProxy['headers']['Content-Security-Policy'], "'nonce-" . $trustedProxy['nonce'] . "'"), 'Authenticated CSP must authorize only the request nonce for inline scripts.');
$publicRoot = dirname(__DIR__) . '/public';
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($publicRoot, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $sourceFile) {
    if (!$sourceFile->isFile() || !in_array(strtolower($sourceFile->getExtension()), ['php', 'html'], true)) continue;
    $relative = str_replace('\\', '/', substr($sourceFile->getPathname(), strlen($publicRoot) + 1));
    $source = (string) file_get_contents($sourceFile->getPathname());
    security_header_check(preg_match('/\son(?:click|submit|change|input|load|error|close)\s*=/i', $source) !== 1, 'Inline event handler remains in ' . $sourceFile->getPathname());
}
security_header_check(str_contains((string) file_get_contents($publicRoot . '/studio/index.php'), "asset_url('assets/csp-actions.js')"), 'The external CSP-safe interaction runtime must be loaded.');

$local = request_security_policy([
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_HOST' => '127.0.0.1:8099',
    'REQUEST_URI' => '/?page=public-gallery',
], []);
security_header_check($local['redirect'] === null && $local['secure_cookie'] === false, 'Local development must remain usable without TLS.');
security_header_check(str_contains($local['headers']['Content-Security-Policy'], "frame-ancestors 'self'") && ($local['headers']['X-Frame-Options'] ?? '') === 'SAMEORIGIN', 'No page may be framed by another website.');
security_header_check(($local['headers']['X-Content-Type-Options'] ?? '') === 'nosniff', 'Pages still require content-type protection.');

echo "Studio security header policy test passed.\n";
