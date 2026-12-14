<?php
declare(strict_types=1);

// Status line for artists (issue #769): shown on the sign-in page and in Studio
// while the self-repair runbook has switched it on, never otherwise.
define('STUDIO_OPS', true);
function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function config(string $key, mixed $default = null): mixed { return $default; }
require dirname(__DIR__) . '/public/app/ui_text.php';
require dirname(__DIR__) . '/public/app/status_notice.php';

function check_status(bool $ok, string $message): void
{
    if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
    echo "PASS: $message\n";
}

$dir = sys_get_temp_dir() . '/status-notice-' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . '/status-notice.txt';
$line = 'Sign-in is having trouble. We are fixing it.';

check_status(studio_status_notice_html($file) === '', 'no file, no status line');

file_put_contents($file, "signin\n");
$html = studio_status_notice_html($file);
check_status(str_contains($html, $line), 'the runbook\'s file shows the status line');
check_status(str_contains($html, 'role="status"') && str_contains($html, 'alert alert--notice'), 'it uses the existing notice look and is announced');

file_put_contents($file, '<script>alert(1)</script>');
check_status(studio_status_notice_html($file) === '', 'the file only switches the line on; other words in it never show');

file_put_contents($file, "signin\n");
check_status(studio_status_notice_html($file, time() + STUDIO_STATUS_NOTICE_MAX_AGE + 60) === '', 'a line left on for over a day turns itself off');

unlink($file);
symlink('/etc/hostname', $file);
check_status(studio_status_notice_html($file) === '', 'a link in place of the file is ignored');
unlink($file);

$index = (string) file_get_contents(dirname(__DIR__) . '/public/studio/index.php');
check_status(substr_count($index, 'studio_status_notice_html()') === 2, 'the sign-in page and the Studio workspace both show it');
check_status(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/app/bootstrap.php'), "require_once app_path('status_notice.php');"), 'it is loaded with the app');

rmdir($dir);
echo "All status line checks passed.\n";
