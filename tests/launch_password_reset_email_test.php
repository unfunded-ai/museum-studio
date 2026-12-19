<?php
declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'launch-email-test';
function config(string $key, mixed $default = null): mixed
{
    return $key === 'mail.from_address' ? 'notifications@museum.studio' : $default;
}
function studio_setting(int $id, string $key, mixed $default = null): mixed
{
    return $key === 'time_zone' ? [41 => 'Europe/Copenhagen', 42 => 'Not/AZone'][$id] ?? $default : $default;
}
require dirname(__DIR__) . '/public/app/auth.php';
require dirname(__DIR__) . '/public/app/mail.php';

function expect_launch_email(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

expect_launch_email(function_exists('password_reset_email_content'), 'Password reset must compose the artist and studio identity for both email formats.');
$email = password_reset_email_content([
    'email' => 'mara@example.test',
    'display_name' => 'Mara <Vostrik>',
    'studio_name' => 'Mara & Co Studio',
], 'https://example.test/studio/?page=reset-password&token=example');
expect_launch_email(str_contains($email['text'], 'Mara <Vostrik>') && str_contains($email['text'], 'Mara & Co Studio'), 'Plain-text reset email must identify the artist and studio.');
expect_launch_email(str_contains($email['html'], 'Mara &lt;Vostrik&gt;') && str_contains($email['html'], 'Mara &amp; Co Studio'), 'HTML reset email must safely include both identities.');
expect_launch_email(!str_contains($email['html'], '{{') && !str_contains($email['html'], '<Vostrik>'), 'The delivered design must have no unresolved fields or unescaped artist markup.');
expect_launch_email(str_contains($email['html'], 'Set a new<br>password.') && str_contains($email['html'], 'token=example'), 'Preserve the approved heading and usable reset link.');
expect_launch_email(mail_from_address() === 'noreply@localhost.localdomain', 'The software author\'s own museum.studio sender setting must fall back to the install\'s own no-reply sender, never a company address.');
expect_launch_email(!str_contains($email['html'], 'tell us') && !str_contains($email['html'], 'This wasn') && !str_contains($email['html'], 'All rights reserved'), 'A self-hosted copy has no support desk: the reset email must not ask the artist to tell us, and its footer is the unfunded.ai line only.');
expect_launch_email(!preg_match('/\[TEST\]|100 Sample Street/i', $email['text'] . $email['html']), 'Account mail must not contain a test label or postal address.');
// The request time is the studio's own time, UTC when the studio has none or an invalid one.
$stamp = static fn(int $studioId): string => password_reset_request_time($studioId);
$offset = static fn(string $zone): string => (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('T');
$copenhagen = password_reset_email_content(['email' => 'a@example.test', 'display_name' => 'A', 'studio_name' => 'S', 'studio_id' => 41], 'https://example.test/x');
expect_launch_email(str_contains($stamp(41), $offset('Europe/Copenhagen')) && in_array($offset('Europe/Copenhagen'), ['CET', 'CEST'], true), 'A Copenhagen studio gets Copenhagen time.');
expect_launch_email(preg_match('/\b(CET|CEST)\b/', $copenhagen['html']) === 1 && !str_contains($copenhagen['html'], 'PST') && !str_contains($copenhagen['html'], 'PDT'), 'The reset email shows the studio time zone, not Los Angeles.');
expect_launch_email(str_ends_with($stamp(0), 'UTC') && str_ends_with($stamp(7), 'UTC') && str_ends_with($stamp(42), 'UTC'), 'No studio, no setting or an invalid setting falls back to UTC.');
echo "Launch password-reset identity and no-reply checks passed.\n";
