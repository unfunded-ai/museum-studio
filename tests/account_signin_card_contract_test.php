<?php

declare(strict_types=1);

// Settings > Account > Signing in: the browser must not fill saved sign-in details into the
// two boxes that are only for typing something new, the password box must offer Show/Hide,
// and the form field names the save handler reads must stay exactly as they were.
$root = dirname(__DIR__);
$settings = (string) file_get_contents($root . '/public/app/settings_approved.php');
$core = (string) file_get_contents($root . '/public/assets/app-core.js');
$css = (string) file_get_contents($root . '/public/assets/app.css');
function signin_check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

signin_check(preg_match('/<input type="email" name="new_account_email"[^>]*autocomplete="off"[^>]*data-no-autofill/', $settings) === 1, 'New sign-in email must ask the browser not to autofill.');
signin_check(preg_match('/<input id="set-current-password" type="password" name="current_password" autocomplete="new-password" data-no-autofill/', $settings) === 1, 'Current password must not take a saved password from the browser.');
signin_check(preg_match('/data-password-toggle="set-current-password"[^>]*>Show<\/button>/', $settings) === 1, 'Current password needs a Show/Hide control.');
signin_check(!str_contains($settings, 'autocomplete="current-password"'), 'The Account tab must not invite the browser to fill the current password.');
signin_check(str_contains($core, '[data-no-autofill]') && str_contains($core, 'field.readOnly = true'), 'The no-autofill script must keep those boxes read-only until the person focuses them.');
signin_check(str_contains($core, "btn.setAttribute('aria-pressed'"), 'Show/Hide must report its state to assistive technology.');
signin_check(str_contains($css, '.set-signin-block{padding:18px 0;border-top:1px solid #f0ede9}'), 'Signing in must stay laid out as one clear column.');
signin_check(str_contains($settings, 'class="text-link" href="<?=h(drawer_current_url([\'settings\'=>1,\'section\'=>\'shipping\']))?>">Edit in Shipping'), 'Edit in Shipping must use the same link style as the rest of Settings.');

// The public gallery starts at 1440 px; widths a studio already saved still work.
$gallery = (string) file_get_contents($root . '/public/app/public_gallery.php');
signin_check(str_contains($gallery, "'1440 px'=>'1440px','1200 px'=>'1200px','1000 px'=>'1000px','Full width'=>'none'") && str_contains($gallery, "'maximum_width','1440 px')]??'1440px'"), 'The public gallery must understand 1440 px and use it by default, while 1200 px stays valid.');

echo "Account signing-in card contract passed.\n";
