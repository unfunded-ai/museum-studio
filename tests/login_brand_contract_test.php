<?php

declare(strict_types=1);

// The dark side panel on every account page (sign in, reset, confirm email, choose workspace) carries the
// approved Museum.Studio brand block from one place, and its measurements stay as approved on
// 3 October 2026: 56px white mark, "Museum." white + "Studio" #a2a2a0, no product line beneath (public version is just Museum.Studio).
$root = dirname(__DIR__);
$bootstrap = (string) file_get_contents($root . '/public/app/bootstrap.php');
$index = (string) file_get_contents($root . '/public/studio/index.php');
$css = (string) file_get_contents($root . '/public/assets/app.css');
function login_brand_check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

login_brand_check(str_contains($bootstrap, 'function login_brand(string $copy): string'), 'The shared sign-in brand block must exist.');
login_brand_check(str_contains($bootstrap, 'M0 85H754.3V1000H577.5V449A200.35 217.7 0 0 0 176.8 449V1000H0Z') && str_contains($bootstrap, 'M837.2 81.6L1000 0V1000H837.2Z'), 'The mark must be the approved Museum.Studio mark.');
login_brand_check(str_contains($bootstrap, '<p class="login-wordmark">Museum.<span>Studio</span></p>'), 'The wordmark and the product name must stay in the brand block.');

login_brand_check(substr_count($index, 'login_brand(') >= 5, 'Every account page in index.php must use the shared brand block.');
foreach ([$index] as $page) {
    login_brand_check(!str_contains($page, 'class="login-logo"') && !str_contains($page, '<section class="login-brand">'), 'No account page may carry its own copy of the old brand block.');
}

login_brand_check(str_contains($css, 'padding: 51px clamp(36px, 6vw, 88px) 54px;'), 'The brand panel keeps its approved top and side spacing.');
login_brand_check(str_contains($css, '.login-brand-head { margin-left: -1px; font-optical-sizing: none; }'), 'The brand block keeps its approved left edge and its plain lettering.');
login_brand_check(str_contains($css, '.login-mark { display: block; width: 56px; height: 56px; fill: #fff; }'), 'The mark stays 56 pixels and white.');
login_brand_check(str_contains($css, '.login-wordmark span { color: #a2a2a0; }'), 'Studio in the wordmark stays #a2a2a0.');
login_brand_check(preg_match('/\.login-wordmark \{ margin: 19px 0 0 -1px; color: #fff; font-family: "MuseumStudioWordmark", Inter, [^;]+; font-size: 23\.4px; font-weight: 800; line-height: 24px; letter-spacing: -\.013em; \}/', $css) === 1, 'The wordmark keeps its approved size, weight, tracking and gap under the mark.');
login_brand_check(preg_match('/\.login-product \{ margin: 11px 0 0; color: #fff; font-size: 17\.1px; font-weight: 500; line-height: 18px; letter-spacing: 0; \}/', $css) === 1, 'The product name keeps its approved size, weight and gap under the wordmark.');

// The wordmark's ExtraBold lettering ships with the site (a few kilobytes), so it never depends on an outside font service.
login_brand_check(str_contains($css, '@font-face { font-family: "MuseumStudioWordmark"; src: url("fonts/museum-studio-wordmark.woff2") format("woff2"); font-weight: 800;'), 'The wordmark font must be declared in the stylesheet.');
$font = $root . '/public/assets/fonts/museum-studio-wordmark.woff2';
login_brand_check(is_file($font) && filesize($font) > 1000 && filesize($font) < 20000, 'The wordmark font file must ship with the site and stay small.');
login_brand_check(substr((string) file_get_contents($font, false, null, 0, 4), 0, 4) === 'wOF2', 'The wordmark font file must be a real web font.');

// The install screen and the subscription card in Settings carry the same mark, never the old picture.
$modules = (string) file_get_contents($root . '/public/app/modules.php');
login_brand_check(!str_contains($modules, 'assets/images/'), 'The Settings subscription card must not show the old logo picture.');
login_brand_check(substr_count($index, 'assets/images/') === 0, 'The install screen must not show the old logo picture.');
login_brand_check(str_contains($css, '.acct-sub-mark{') && str_contains($css, '.setup-mark {'), 'The mark needs its sizes on the install screen and the Settings card.');

echo "Sign-in brand block contract passed.\n";
