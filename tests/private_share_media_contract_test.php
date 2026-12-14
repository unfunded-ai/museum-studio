<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$media = (string) file_get_contents($root . '/public/app/media.php');
$lookbooks = (string) file_get_contents($root . '/public/app/public_gallery.php');
$wallViews = (string) file_get_contents($root . '/public/app/wall_views.php');
function private_share_check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

private_share_check(str_contains($media, 'media_lookbook_allows_artwork') && str_contains($media, "l.status='published'"), 'A published Lookbook capability must authorize only its selected artwork images.');
private_share_check(str_contains($lookbooks, "['lookbook'=>(string)\$book['public_token']]") && str_contains($lookbooks, 'public_versioned_image_url($coverImage'), 'Public Lookbook images must carry their unguessable capability.');
private_share_check(str_contains($media, "\$_GET['view']") && str_contains($media, "hash_equals((string) \$row['public_token']"), 'A wall-view room image must accept only its matching private-view capability.');
private_share_check(str_contains($wallViews, 'media_wall_view_url($view, true)'), 'The collector wall-view page must attach its capability to the room image.');

echo "Private share media contract passed.\n";
