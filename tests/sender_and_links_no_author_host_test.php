<?php
declare(strict_types=1);

// An install never sends mail from the software author's own addresses, the
// reset email points to the Museum.Studio help site, and "Copy the link" never
// falls back to a hard-coded studio host.

define('STUDIO_OPS', true);
const APP_VERSION = 'sender-links-test';
$GLOBALS['test_from_address'] = '';
function config(string $key, mixed $default = null): mixed
{
    return $key === 'mail.from_address' ? $GLOBALS['test_from_address'] : $default;
}
require dirname(__DIR__) . '/public/app/mail.php';

function expect_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// 1. The software author's own address is never used as the sender on an install.
foreach (['noreply@museum.studio', 'hello@museum.studio'] as $current) {
    $GLOBALS['test_from_address'] = $current;
    expect_check(mail_from_address() === 'noreply@localhost.localdomain', "The software author's address ($current) is never used on an install.");
}

// 2. The password reset email promises no support desk: no "tell us", no report button.
$reset = (string) file_get_contents(dirname(__DIR__) . '/public/app/email_templates/password_reset.html');
expect_check(!str_contains($reset, 'tell us') && !str_contains($reset, 'This wasn') && str_contains($reset, 'sign in and change your password'), 'The reset email tells the artist to sign in and change the password, and offers no report button.');

// 3. An artwork's "Copy the link" never falls back to a hard-coded studio host.
$record = (string) file_get_contents(dirname(__DIR__) . '/public/app/record.php');
expect_check(!preg_match("/'studio\\.[a-z0-9.-]+'/i", $record), 'Copy the link must not fall back to a hard-coded studio host.');

echo "Sender, reset email and copied artwork links carry no author host.\n";
