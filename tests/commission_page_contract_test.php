<?php
declare(strict_types=1);

// One page per commission with the conversation kept in Studio (owner decision,
// 15 October 2026). This guards the feature without a database.
define('STUDIO_OPS', true);
$root = dirname(__DIR__);
require $root . '/public/app/commission_page.php';

$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: {$message}\n"; };
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$page = $read('public/app/commission_page.php');
$schema = $read('public/app/schema.php');
$index = $read('public/studio/index.php');
$modules = $read('public/app/modules.php');
$jobs = $read('public/app/commission_jobs.php');
$mail = $read('public/app/mail.php');
$webhook = $read('public/app/email_delivery_webhook.php');

$start = strpos($schema, 'function apply_commission_threads_migration');
$migration = substr($schema, (int) $start, (int) strpos($schema, "\n}\n", (int) $start) - (int) $start);
$check($start !== false && str_contains($migration, "'0064_commission_threads'") && substr_count($migration, 'CREATE TABLE IF NOT EXISTS') === 2 && !preg_match('/\b(DROP|TRUNCATE|ALTER)\b|DELETE FROM/i', $migration), 'The migration only adds two tables');
$check(str_contains($schema, "    apply_commission_threads_migration(\$pdo);\n"), 'The migration runs with the others');

$check(str_contains($index, "if (\$page === 'commission') {") && str_contains($index, "if (\$page === 'collector-commission') {"), 'The artist page and the collector page are routed');
$check(!str_contains($index, 'public-commission') && !is_file($root . '/public/app/commissions.php'), 'The retired Commission Requests feature stays retired');
$check(str_contains($modules, "url('commission',['id'=>(int)\$sale['id']])") && str_contains($modules, 'sale-pill--news'), 'A commission on Sales opens its page and shows new messages');
$check(str_contains($jobs, "url('commission', ['id' => \$id]) . '#conversation'") && !str_contains($jobs, "'Write to them', false, 'mailto:'"), 'Write to them goes through the commission so every message is kept');
$check(str_contains($jobs, 'commission_log_event($studioId, $saleId,'), 'Payments are written into the conversation with their date');

// The collector page never shows private fields, and is never indexed. Since issue #693 it is
// the read-only commission journal, so it takes no messages at all: nothing to forge, flood or spam.
$journalFile = $read('public/app/commission_journal.php');
$collector = substr($journalFile, (int) strpos($journalFile, 'function commission_journal_render_page'));
$check(str_contains($page, 'commission_journal_render_page();') && !str_contains($collector, 'private_note') && !str_contains($collector, 'provider_reference') && str_contains($collector, "header('X-Robots-Tag: noindex, nofollow, noarchive');") && str_contains($collector, '<meta name="robots" content="noindex,nofollow,noarchive">'), 'The collector page shows nothing private and is not indexed');
$check(str_contains($collector, "header('Allow: GET, HEAD');") && !str_contains($collector, '$_POST') && !str_contains($collector, '<form'), 'The collector page takes no messages: nothing on it can be posted');
$check(str_contains($collector, "preg_match('/^[a-f0-9]{48}\$/', \$token)"), 'Only a well-formed private link opens a collector page');

// Email both ways, and replies kept.
$check(str_contains($mail, 'string $fromName = \'\'') && str_contains($page, "'commission:' . (int) \$sale['id'], \$reply !== '' ? \$reply : \$artistEmail, \$bodyHtml, \$studioName, \$attachments)"), 'Emails to collectors carry the studio name, never ours');
$check(str_contains($webhook, "=== 'email.received'") && str_contains($webhook, 'commission_record_inbound_email($event)'), 'Email replies arrive through the signed provider webhook');
$check(commission_strip_quoted_reply("Thanks, perfect.\n\nOn Thu, Oct 15, 2026 at 6:30 PM Studio <a@b.c> wrote:\n> old") === 'Thanks, perfect.', 'A reply keeps what was written and drops the quoted email');
$check(commission_strip_quoted_reply("Yes\n-----Original Message-----\nFrom: x") === 'Yes' && commission_strip_quoted_reply("> only quoted") === '', 'Outlook-style and fully quoted replies are handled');

echo "Commission page contract passed.\n";
