<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$index = (string) file_get_contents($root . '/public/studio/index.php');
$auth = (string) file_get_contents($root . '/public/app/auth.php');
$modules = (string) file_get_contents($root . '/public/app/modules.php');
function step_up_check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

step_up_check(str_contains($auth, 'function require_recent_sensitive_action') && str_contains($auth, 'security_step_up_is_recent($_SESSION)'), 'Sensitive payment actions need a reusable recent-authentication gate.');
step_up_check(substr_count($index, 'require_recent_sensitive_action($user)') >= 2, 'The PayPal connect and disconnect routes must require fresh authentication.');
step_up_check(str_contains($modules, 'name="current_password"') && str_contains($modules, 'Confirm with your Studio password'), 'Getting Paid must provide a plain-language step-up field when the session is no longer fresh.');

echo "Payment step-up contract passed.\n";
