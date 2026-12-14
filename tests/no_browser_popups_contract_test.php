<?php

declare(strict_types=1);

// Owner rule, 24 October 2026: Studio never shows the browser's own pop-ups
// (alert, confirm, prompt, or the "Leave site?" box from beforeunload). Every
// question uses Studio's own popup: museumConfirm, museumNotice or
// museumInput in public/assets/destructive-alert-dialog.js.
//
// This check reads every script in public/assets, the website editor's source
// in frontend/microsite, and every PHP and HTML page anywhere under public/
// (except uploaded files), including inline onclick/onsubmit handlers.
//
// One exception, named here and nowhere else: public/assets/record-tabs.js
// listens to beforeunload only to keep unsent typing on this computer. It never
// cancels the event, so no box appears (tests/no_browser_popups_browser_test.cjs
// proves it in a browser). The bundled React and Puck code in
// microsite-editor.js contains no native pop-up call, so it needs no exception.

$root = dirname(__DIR__);
$failures = [];
$fail = static function (string $message) use (&$failures): void { $failures[] = $message; };

// A call to the browser's own box: alert(, confirm(, prompt(, window.confirm( ...
// Not a method on another object (dialog.confirm(), $obj->confirm()), not a
// longer name (museumConfirm(), reconfirm()), not text inside quotes.
$nativeCall = '/(?:\b(?:window|self|globalThis|top|parent)\s*\.\s*|(?<![\w$.\'"`\\\\])(?<!->)(?<!::))(?:alert|confirm|prompt)\s*\(/';

// An inline handler: onclick="confirm('x')", onsubmit='return alert(1)', or a
// script writing one with setAttribute('onsubmit', "return confirm(...)").
$inlineHandler = '/\bon[a-z]+\s*=\s*\\\\?["\'][^"\'<>]*?\b(?:alert|confirm|prompt)\s*\(|setAttribute\(\s*[\'"]on[a-z]+[\'"]\s*,\s*[\'"`][^\'"`]*?\b(?:alert|confirm|prompt)\s*\(/i';

$scan = static function (string $path, string $text) use ($nativeCall, $inlineHandler): array {
    $found = [];
    foreach ([$nativeCall, $inlineHandler] as $pattern) {
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $m) $found[$m[1]] = [$m[0], substr_count(substr($text, 0, $m[1]), "\n") + 1];
    }
    ksort($found);
    return array_values($found);
};

$scripts = glob($root . '/public/assets/*.js') ?: [];
if (count($scripts) < 24) $fail('Expected the Studio scripts in public/assets; found ' . count($scripts) . '.');
foreach (glob($root . '/frontend/microsite/*.{jsx,mjs,js}', GLOB_BRACE) ?: [] as $source) $scripts[] = $source;

$allowedBeforeUnload = ['public/assets/record-tabs.js' => 1];

foreach ($scripts as $file) {
    $relative = substr($file, strlen($root) + 1);
    $text = (string) file_get_contents($file);
    foreach ($scan($relative, $text) as [$call, $line]) $fail("$relative:$line uses the browser's own pop-up ($call). Use window.museumConfirm, museumNotice or museumInput.");
    if (preg_match('/onbeforeunload/i', $text)) $fail("$relative sets onbeforeunload, which shows the browser's Leave site? box.");
    $unloads = preg_match_all('/beforeunload/', $text);
    if ($unloads > ($allowedBeforeUnload[$relative] ?? 0)) $fail("$relative listens to beforeunload. That shows the browser's Leave site? box; ask in Studio's popup on Studio links instead.");
}

// The Website editor asks only through Studio's popup, and without it does nothing.
$editor = (string) file_get_contents($root . '/frontend/microsite/editor.jsx');
if (!str_contains($editor, "const askStudio=(title,line,action,yes)=>{const ask=window.museumConfirm;if(typeof ask!=='function')return;")) {
    $fail('frontend/microsite/editor.jsx: askStudio must ask in Studio\'s popup and do nothing without it.');
}
if (substr_count($editor, 'askStudio(') < 4) $fail('frontend/microsite/editor.jsx: every editor question (link, section, image, works) goes through askStudio.');
foreach (['studio-unsent|', 'keep_scope', 'You have unsaved changes from earlier.', 'Restore them'] as $needle) {
    if (!str_contains($editor, $needle)) $fail("frontend/microsite/editor.jsx must keep unsaved edits and offer them back (missing: $needle).");
}

// The artwork page keeps unsent typing and never cancels beforeunload.
$tabs = (string) file_get_contents($root . '/public/assets/record-tabs.js');
if (!str_contains($tabs, "window.addEventListener('beforeunload', keepUnsentWork);")) $fail('record-tabs.js: beforeunload may only keep unsent typing (keepUnsentWork).');
if (!str_contains($tabs, 'const keepUnsentWork = () => keepNow();')) $fail('record-tabs.js: keepUnsentWork only keeps the typing.');
if (str_contains($tabs, 'returnValue')) $fail('record-tabs.js must never set returnValue: that is the Leave site? box.');
foreach (['localStorage', 'You have unsaved changes from earlier.', 'Restore them', 'museumConfirm'] as $needle) {
    if (!str_contains($tabs, $needle)) $fail("record-tabs.js must offer kept typing back in Studio's popup (missing: $needle).");
}

// Studio's popup can hold a text box, so nothing needs the browser's prompt box.
$dialog = (string) file_get_contents($root . '/public/assets/destructive-alert-dialog.js');
foreach (['window.museumConfirm = ask;', 'window.museumNotice = notice;', 'window.museumInput = askText;', 'data-alert-input'] as $needle) {
    if (!str_contains($dialog, $needle)) $fail("destructive-alert-dialog.js is missing $needle.");
}
$wallPage = (string) file_get_contents($root . '/public/app/wall_views.php');
if (!str_contains($wallPage, "asset_url('assets/destructive-alert-dialog.js')")) $fail('The wall view page must load Studio\'s popup for its one question.');

// The kept artwork typing is private-safe: per studio and person, never the
// private notes, prices or AI forms, and cleared on sign out.
foreach (["const keptSections = ['facts', 'words', 'selling'];", 'dataset.keepScope', 'privateField', 'originals'] as $needle) {
    if (!str_contains($tabs, $needle)) $fail("record-tabs.js must keep only safe, changed fields per studio and person (missing: $needle).");
}
$core = (string) file_get_contents($root . '/public/assets/app-core.js');
foreach (["get('page') !== 'logout') return;", 'studioSigningOut', "forgetUnsentWork(7 * 864e5);", "classList.contains('auth-page')"] as $needle) {
    if (!str_contains($core, $needle)) $fail("app-core.js must clear kept typing on sign out, on the sign-in page and after a week (missing: $needle).");
}

// Every PHP and HTML page under public/, at any depth: no native box, no inline
// handler with one, no Leave site? warning. Uploaded files are not pages.
$pages = [];
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS));
foreach ($walk as $item) {
    $path = str_replace('\\', '/', $item->getPathname());
    if (!$item->isFile() || !preg_match('/\.(php|html?)$/i', $path) || preg_match('#/public/(storage|uploads)/#', $path)) continue;
    $pages[] = $path;
}
sort($pages);
if (count($pages) < 145) $fail('Expected the Studio PHP pages; found ' . count($pages) . '.');
foreach (['/public/app/tax/', '/public/app/email_templates/'] as $folder) {
    if (is_dir($root . $folder) && !array_filter($pages, static fn(string $page): bool => str_contains($page, $folder))) $fail("The scan must reach $folder.");
}
foreach ($pages as $file) {
    $relative = substr($file, strlen($root) + 1);
    $text = (string) file_get_contents($file);
    foreach ($scan($relative, $text) as [$call, $line]) $fail("$relative:$line uses the browser's own pop-up ($call).");
    if (preg_match('/beforeunload/i', $text)) $fail("$relative uses beforeunload, which shows the browser's Leave site? box.");
}

// The scan itself must catch the shapes that slipped past before.
foreach (['<button onclick="confirm(\'x\')">', "<form onsubmit='return alert(1)'>", "form.setAttribute('onsubmit', \"return confirm('Delete?')\")", 'id=>confirm(`x`)', 'window.prompt("Copy")'] as $sample) {
    if (!$scan('sample', $sample)) $fail("The scan misses: $sample");
}
foreach (["inlineConfirm.includes('confirm(')", 'window.museumConfirm({', 'dialog.confirm(x)', '$form->confirm($x)'] as $sample) {
    if ($scan('sample', $sample)) $fail("The scan wrongly flags: $sample");
}

if ($failures) {
    fwrite(STDERR, "Browser pop-ups found:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo 'No browser pop-ups: ' . count($scripts) . ' scripts and ' . count($pages) . " PHP pages checked.\n";
