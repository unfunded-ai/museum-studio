<?php

declare(strict_types=1);

// Chrome applies form-action to every redirect after a form is sent. Connect
// on Payments and the collector's Buy button both post to Studio, which then
// redirects to the payment company. Every host the payment code allows as a
// redirect target must therefore be allowed by the page's form policy, or the
// click silently does nothing (found live on 14 October 2026: Connect PayPal).

define('STUDIO_OPS', true);
$root = dirname(__DIR__);
require $root . '/public/app/request_security.php';

$policy = request_security_policy(['REMOTE_ADDR' => '198.51.100.42', 'HTTP_HOST' => 'app.museum.studio', 'REQUEST_URI' => '/?page=getting-paid', 'HTTPS' => 'on'], []);
preg_match('/(?:^|; )form-action ([^;]+)/', $policy['headers']['Content-Security-Policy'], $matches);
$allowed = explode(' ', $matches[1] ?? '');

// The connection and checkout hosts named in the payment code itself.
$sources = (string) file_get_contents($root . '/public/app/payment_providers/paypal.php') . (string) file_get_contents($root . '/public/app/payment_checkout.php');
preg_match_all("/'((?:connect|checkout|www|sandbox)\\.[a-z.]*(?:paypal)\\.(?:com))'/", $sources, $hosts);
$hosts = array_values(array_unique($hosts[1]));
foreach (['www.paypal.com'] as $expected) {
    if (!in_array($expected, $hosts, true) && !str_contains($sources, "'" . $expected . "'")) {
        throw new RuntimeException('The payment code no longer names ' . $expected . '; update this test with the new host.');
    }
    if (!in_array($expected, $hosts, true)) $hosts[] = $expected;
}
foreach ($hosts as $host) {
    if (!in_array('https://' . $host, $allowed, true)) {
        throw new RuntimeException('The form policy blocks the payment redirect to https://' . $host);
    }
}
// Nothing but PayPal may be a form target.
foreach ($allowed as $target) {
    if ($target !== "'self'" && !str_contains($target, 'paypal.com')) throw new RuntimeException('The form policy allows an unexpected host ' . $target);
}
if (in_array('https:', $allowed, true) || in_array('*', $allowed, true) || preg_grep('/\*/', $allowed)) {
    throw new RuntimeException('Forms must list exact payment hosts, never a wildcard.');
}
echo "PASS: every payment sign-in and checkout redirect is allowed by the form policy, with exact hosts only.\n";
