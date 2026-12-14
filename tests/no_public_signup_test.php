<?php
declare(strict_types=1);
// A self-hosted copy belongs to one artist: nobody can create an account from the outside.
$root = dirname(__DIR__);
function nosignup_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

foreach (['public/studio/signup', 'public/app/signup_view.php', 'public/app/signup_ad.php', 'public/app/signup_ad_view.php', 'public/assets/signup.js'] as $gone) {
    nosignup_check(!file_exists("$root/$gone"), "$gone is gone");
}
$index = (string) file_get_contents("$root/public/studio/index.php");
nosignup_check(!str_contains($index, 'Create an account') && !str_contains($index, 'New here'), 'The sign-in page has no sign-up invitation');
nosignup_check(!str_contains($index, 'signup_route') && !str_contains($index, 'function render_signup'), 'The studio has no sign-up route');
nosignup_check(str_contains($index, "['signup', 'verify-email']") && str_contains($index, "studio_base_path() . '/?page=login'"), 'Old sign-up addresses open the sign-in page');
$front = (string) file_get_contents("$root/public/index.php");
nosignup_check(str_contains($front, "['studio', 'signup']") && str_contains($front, '?page=login'), 'The /signup and /studio/signup addresses open the sign-in page');
$setup = substr($index, (int) strpos($index, 'function handle_setup'));
nosignup_check(str_contains($setup, 'if ($_SERVER[\'REQUEST_METHOD\'] !== \'POST\' || installed())'), 'Setup closes once the copy is installed');
