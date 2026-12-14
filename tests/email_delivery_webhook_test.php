<?php
declare(strict_types=1);
// Delivery reports from the mail provider: only signed events are accepted, and each is recorded once.
define('STUDIO_OPS', true);
function config(string $key, $default = null) { return $default; }
require_once dirname(__DIR__) . '/public/app/email_delivery_webhook.php';
function check(bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, "FAIL: $label\n"); exit(1); } echo "PASS: $label\n"; }

$rawKey = random_bytes(24);
$secret = 'whsec_' . base64_encode($rawKey);
$now = 1_800_000_000;
$id = 'msg_2abc';
$body = '{"type":"email.bounced","created_at":"2026-09-29T15:00:00.000Z","data":{"email_id":"49a3999c-0ce1-4ea6-ab68-afcd6dc2e794","to":["artist@example.test"],"subject":"Welcome","bounce":{"type":"hard","message":"Mailbox does not exist"}}}';
$sig = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $now . '.' . $body, $rawKey, true));

check(email_delivery_webhook_signature_valid($secret, $id, (string) $now, $sig, $body, $now), 'a correctly signed event is accepted');
check(email_delivery_webhook_signature_valid($secret, $id, (string) $now, 'v1,garbage ' . $sig, $body, $now), 'the matching entry is found among several signatures');
check(!email_delivery_webhook_signature_valid($secret, $id, (string) $now, $sig, $body . ' ', $now), 'a changed body is refused');
check(!email_delivery_webhook_signature_valid($secret, $id, (string) ($now - 301), 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . ($now - 301) . '.' . $body, $rawKey, true)), $body, $now), 'an event older than five minutes is refused');
check(!email_delivery_webhook_signature_valid('whsec_' . base64_encode(random_bytes(24)), $id, (string) $now, $sig, $body, $now), 'another secret is refused');
check(!email_delivery_webhook_signature_valid('', $id, (string) $now, $sig, $body, $now), 'no secret means nothing is accepted');
check(!email_delivery_webhook_signature_valid($secret, $id, 'now', $sig, $body, $now), 'a non-numeric timestamp is refused');

$facts = email_delivery_event_facts(json_decode($body, true));
check($facts['event_type'] === 'email.bounced' && $facts['to_address'] === 'artist@example.test' && $facts['provider_email_id'] === '49a3999c-0ce1-4ea6-ab68-afcd6dc2e794', 'the event facts are read');
check($facts['reason'] === 'Mailbox does not exist' && $facts['occurred_at'] === '2026-09-29 15:00:00', 'bounce reason and time are kept');
check(email_delivery_status_for_event('email.bounced') === 'bounced' && email_delivery_status_for_event('email.opened') === '', 'only outcome events change the send record');

$index = (string) file_get_contents(dirname(__DIR__) . '/public/studio/index.php');
check(str_contains($index, "\$page === 'message-webhook'") && strpos($index, "'message-webhook'") < strpos($index, "\$page === 'public-gallery'"), 'the webhook address is routed before the signed-in pages');
$mail = (string) file_get_contents(dirname(__DIR__) . '/public/app/mail.php');
check(str_contains($mail, "', id ' . \$providerId"), 'accepted sends keep the provider message id for later matching');
$schema = (string) file_get_contents(dirname(__DIR__) . '/public/app/schema.php');
check(str_contains($schema, "'0035_email_delivery_events'") && str_contains($schema, 'CREATE TABLE IF NOT EXISTS email_delivery_events'), 'the events table has a versioned migration');
echo "Email delivery webhook checks passed.\n";
