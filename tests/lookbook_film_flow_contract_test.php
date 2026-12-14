<?php
declare(strict_types=1);

// The lookbook path shown in the "Build a lookbook" film (25 Oct 2026):
// a new lookbook opens straight away, newest first, Is it live? comes first
// on Send it, the switch's words follow the switch, and private links stay
// out of search engines on both the app and the artist's own website.
$root = dirname(__DIR__);
$modules = (string) file_get_contents($root.'/public/app/modules.php');
$gallery = (string) file_get_contents($root.'/public/app/public_gallery.php');
$microsite = (string) file_get_contents($root.'/public/app/microsite_public.php');
$js = (string) file_get_contents($root.'/public/assets/lookbook-actions.js');
function check(bool $ok, string $label): void { if (!$ok) { echo "FAIL: $label\n"; exit(1); } echo "PASS: $label\n"; }

check(str_contains($modules, "\$_POST['lookbook_id'] = (int) db()->lastInsertId();"), 'Create lookbook opens the new lookbook');
check(str_contains($modules, "'closing'=>nullable_text(\$_POST['closing_line']??null)??'Happy to arrange a studio visit.'"), 'A new lookbook keeps the closing line the form shows');
check(str_contains($modules, 'FROM lookbooks l WHERE l.studio_id=:s ORDER BY l.created_at DESC,l.id DESC'), 'Lookbooks list newest first');
check(str_contains($modules, 'AND a.deleted_at IS NULL ORDER BY a.created_at DESC,a.id DESC'), 'The works picker lists newest works first');
$share = substr($modules, (int) strpos($modules, '<div class="lb-share">'));
check(strpos($share, 'Is it live?') !== false && strpos($share, 'Is it live?') < strpos($share, 'A private link'), 'Is it live? comes first on Send it');
check(str_contains($modules, 'data-on="The link is live" data-off="The link is off"') && str_contains($js, 'words.dataset.on : words.dataset.off'), 'The switch words follow the switch');
$head = substr($gallery, (int) strpos($gallery, "render_public_head(\$book['name']"), 400);
check(str_contains($head, "'private'=>true"), 'A private lookbook asks search engines to stay away');
check(str_contains($microsite, "\$robots=(\$private||!empty(\$share['private']))?'noindex,nofollow,noarchive'"), 'The artist website honours a private page');
check(str_contains((string) file_get_contents($root.'/public/assets/lookbook-actions.css'), '.lb-page .lb-add, .lb-page .lb-add:hover { width: auto; min-width: 110px; white-space: nowrap; text-decoration: none; }'), 'Choose works is one clean line, no underline');
check(str_contains((string) file_get_contents($root.'/public/assets/lookbook-actions.css'), '.lb-share .set-toggle + .lb-save { margin-top: 18px; }'), 'Room between the live switch and Save');
echo "Lookbook film flow contract passed.\n";
