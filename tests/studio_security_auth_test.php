<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/request_security.php';

function security_auth_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function config(string $key, mixed $default = null): mixed { return $key === 'app.public_origin' ? 'https://mariapaints.example' : $default; }
$_SERVER['HTTP_HOST'] = 'evil.example';
security_auth_check(canonical_studio_url('./?page=reset-password&token=abc') === 'https://mariapaints.example/studio/?page=reset-password&token=abc', 'Security links must ignore the request Host and use the install\'s own recorded address.');

$subjectHash = security_attempt_hash(str_repeat('k', 64), 'login', ' Artist@Example.COM ');
security_auth_check(strlen($subjectHash) === 64 && ctype_xdigit($subjectHash), 'Abuse-limit subjects must be stored as opaque hashes.');
security_auth_check($subjectHash === security_attempt_hash(str_repeat('k', 64), 'login', ' artist@example.com '), 'Login subject hashing must normalize email case and whitespace.');
security_auth_check(!str_contains($subjectHash, 'artist'), 'The durable abuse ledger must not contain the raw account address.');

$trustedRequester = security_requester_address([
    'REMOTE_ADDR' => '173.245.48.10',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
], ['173.245.48.0/20']);
security_auth_check($trustedRequester === '203.0.113.9', 'A trusted Cloudflare request should use the validated visitor address.');
$spoofedRequester = security_requester_address([
    'REMOTE_ADDR' => '198.51.100.7',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
], ['173.245.48.0/20']);
security_auth_check($spoofedRequester === '198.51.100.7', 'An untrusted requester must not spoof the abuse-limit identity.');

$limits = ['subject' => 5, 'requester' => 20, 'global' => 200];
security_auth_check(security_attempt_window_allows(4, 19, 199, $limits), 'A request inside every abuse budget should be allowed.');
security_auth_check(!security_attempt_window_allows(5, 0, 0, $limits), 'The account budget must be enforced independently of the browser session.');
security_auth_check(!security_attempt_window_allows(0, 20, 0, $limits), 'The requester budget must stop account spraying.');
security_auth_check(!security_attempt_window_allows(0, 0, 200, $limits), 'The global circuit breaker must stop distributed floods.');

// Sign-in: a flood must not lock out artists who have not failed.
$loginLimits = security_attempt_limits('login');
security_auth_check(!empty($loginLimits['global_spares_clean_requesters']), 'Sign-in must spare clean visitors when the site-wide breaker trips.');
security_auth_check(security_attempt_window_allows(0, 0, 10000, $loginLimits), 'An artist with no recent failures must still reach sign-in during a flood.');
security_auth_check(!security_attempt_window_allows(0, 1, 10000, $loginLimits), 'During a flood, a visitor who already failed must be stopped.');
security_auth_check(!security_attempt_window_allows(5, 0, 10000, $loginLimits), 'The per-account limit must still hold during a flood.');
security_auth_check(!security_attempt_window_allows(5, 0, 0, $loginLimits) && !security_attempt_window_allows(0, 25, 0, $loginLimits), 'Per-account and per-visitor sign-in limits are unchanged.');
foreach (['password_reset'] as $action) {
    security_auth_check(!security_attempt_window_allows(0, 0, 100000, security_attempt_limits($action)), "The site-wide breaker must still stop {$action} floods.");
}

security_auth_check(security_password_policy_is_valid('twelvechar$s'), 'Exactly twelve characters with a symbol is the shortest accepted password.');
security_auth_check(security_password_policy_is_valid('studiopassword!'), 'Lowercase letters alone with a symbol should pass.');
security_auth_check(security_password_policy_is_valid('STUDIOPASSWORD!'), 'Uppercase letters alone with a symbol should pass.');
security_auth_check(security_password_policy_is_valid('Studio1Pass!x'), 'Mixed case with digits and a symbol should pass.');
foreach (['onlytwelveaa', 'GeneratedBrowserPassword', 'a longish passphrase', 'short$pass', 'passwordpassword', '123456789012345', str_repeat('a', 73), "ValidLengthForPass\0"] as $invalid) {
    security_auth_check(!security_password_policy_is_valid($invalid), 'Reset and signup must reject the same weak or unsafe password.');
}

security_auth_check(security_session_is_current(['security_version' => 7], ['security_version' => 7]), 'A session issued at the current security version should remain valid.');
security_auth_check(!security_session_is_current(['security_version' => 6], ['security_version' => 7]), 'A password or email change must revoke older sessions.');
security_auth_check(!security_session_is_current([], ['security_version' => 1]), 'Legacy sessions without a security version must be reauthenticated.');

$issued = security_authenticated_session(['id' => 17, 'security_version' => 4], 1_800_000_000);
security_auth_check($issued === ['user_id' => 17, 'security_version' => 4, 'authenticated_at' => 1_800_000_000], 'Successful authentication must issue the complete revocable session identity.');

$now = 1_800_000_000;

security_auth_check(security_step_up_is_recent(['authenticated_at' => $now - 299], $now), 'A password confirmation inside five minutes should authorize a sensitive account change.');
security_auth_check(!security_step_up_is_recent(['authenticated_at' => $now - 301], $now), 'An old sign-in must not silently authorize a sensitive account change.');

$emailToken = str_repeat('b', 64);
security_auth_check(security_email_change_token_is_valid($emailToken), 'A full opaque email-change token should be accepted.');
security_auth_check(!security_email_change_token_is_valid('short-token'), 'A malformed email-change token must be rejected before any database lookup.');

echo "Studio security authentication-domain test passed.\n";
