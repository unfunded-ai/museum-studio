<?php
declare(strict_types=1);

// All messages inside Studio (owner decision, 16 October 2026). Guards the wiring
// without a database: where each email is sent, and that Messages replies in place.
$root = dirname(__DIR__);
$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: {$message}\n"; };
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$threads = $read('public/app/message_threads.php');
$modules = $read('public/app/modules.php');
$schema = $read('public/app/schema.php');
$webhook = $read('public/app/email_delivery_webhook.php');
$gallery = $read('public/app/public_gallery.php');
$microsite = $read('public/app/microsite_contact.php');
$checkout = $read('public/app/payment_checkout.php');
$record = $read('public/app/record.php');
$bootstrap = $read('public/app/bootstrap.php');

$start = strpos($schema, 'function apply_message_threads_migration');
$migration = substr($schema, (int) $start, (int) strpos($schema, "\n}\n", (int) $start) - (int) $start);
$check($start !== false && substr_count($migration, 'CREATE TABLE IF NOT EXISTS') === 2 && !preg_match('/\b(DROP|TRUNCATE|ALTER)\b|DELETE FROM/i', $migration), 'The migration only adds two tables');
$check(str_contains($schema, "    apply_message_threads_migration(\$pdo);\n"), 'The migration runs with the others');
$check(str_contains($bootstrap, "require_once app_path('message_threads.php');"), 'The message code is loaded');

$check(str_contains($modules, "\$action === 'inquiry-reply'") && str_contains($modules, 'message_artist_reply(') && str_contains($modules, 'name="module_action" value="inquiry-reply"'), 'Messages has a reply form that sends and keeps the answer');
$check(!str_contains($modules, "Reply in email</a>"), 'Messages no longer sends the artist to their own mail program');
$check(str_contains($modules, 'message_replies_note()') && str_contains($threads, 'no receiving address connected'), 'Messages says honestly when replies cannot come back');
$check(str_contains($modules, 'csrf_field()?><input type="hidden" name="module_action" value="inquiry-reply"') && str_contains($modules, "verify_csrf();\n    \$studioId = (int) \$user['studio_id'];"), 'The reply form carries the CSRF token and the handler checks it');
$check(str_contains($modules, 'data-delete-label="<?=h($edit[\'name\'])?> from People"') && !str_contains($modules, 'data-delete-label=""'), 'Removing a person still names them in the confirmation');
$check(str_contains($modules, 'message_person_threads(') && str_contains($record, 'message_artwork_counts('), 'The conversation shows on the person and on Who wants it');

$check(str_contains($gallery, 'message_on_inquiry_saved(') && str_contains($microsite, 'message_on_inquiry_saved('), 'Both inquiry forms send the collector a copy');
$check(str_contains($modules, 'message_on_sale_paid(') && str_contains($checkout, 'message_on_sale_paid('), 'A recorded sale and an online purchase both send the thank you');
$check(str_contains($modules, 'message_on_sale_shipped('), 'Marking a sale shipped sends the shipped note');
$check(str_contains($webhook, 'message_record_inbound_email($event)') && str_contains($webhook, "=== 'not for a commission'"), 'Replies arrive through the same signed webhook as commission replies');
$check(str_contains($threads, 'message_token_from_address($address)') && str_contains($threads, "'/^m-([a-f0-9]{48})@([a-z0-9.-]+)$/i'") && str_contains($threads, 'commission_strip_quoted_reply(') && str_contains($threads, 'commission_fetch_received_email('), 'Inbound mail reuses the commission handling');

// Words are translation-ready, spelled in US English, with no em dashes.
$check(substr_count($threads, "t('messages.") >= 30, 'Visible words go through t()');
$check(!str_contains($threads, '—') && !str_contains($threads, '–'), 'No em dashes in the emails or screens');
$check(!preg_match('/\b(colour|favourite|organis|cheque)/i', $threads), 'US spelling');
// Picture review (16 October 2026): no promised email when sending is off, one notice at the top, newest line in the inbox, heading follows the conversation.
$check(str_contains($modules, 'message_reply_how(') && !str_contains($modules, "t('messages.reply.how',"), 'The line under the reply box only promises an email when sending works');
$check(str_contains($modules, '<div class="msg-setup" role="status">') && str_contains($modules, 'message_sending_note()'), 'Messages has one notice at the top when sending or receiving is not set up');
$check(str_contains($modules, 'message_latest_lines(') && str_contains($modules, 'message_preview_text('), 'The inbox shows the newest line and who wrote it');
$check(str_contains($modules, 'message_conversation_stage(') && !str_contains($modules, "'NEW INQUIRY'"), 'The conversation heading follows where it is now');
// The writing toolbar (issue #668): both reply boxes, the server keeps only a few formats, words through t().
$format = $read('public/app/reply_format.php');
$commission = $read('public/app/commission_page.php');
$core = $read('public/assets/app-core.js');
$check(str_contains($modules, "<?=reply_format_toolbar()?>") && str_contains($commission, "<?= reply_format_toolbar() ?>") && substr_count($commission, 'reply_format_toolbar()') === 1, 'Messages and the artist\'s commission reply have the toolbar; the collector\'s box does not');
$check(str_contains($modules, "(string) (\$_POST['message_html'] ?? '')") && str_contains($commission, "(string) (\$_POST['message_html'] ?? '')"), 'Both replies send their formatting to the server');
$check(str_contains($threads, "require_once __DIR__ . '/reply_format.php';") && str_contains($commission, "require_once __DIR__ . '/reply_format.php';"), 'Both use the one formatting cleaner');
$check(str_contains($threads, 'reply_format_clean($bodyHtml)') && str_contains($commission, 'reply_format_clean($bodyHtml)') && str_contains($threads, 'reply_format_display(') && str_contains($commission, 'reply_format_display('), 'Formatting is cleaned when saved and again when shown');
$check(str_contains($threads, "if (\$formatted !== '' && (string) \$line['sender'] === 'artist') {") &&str_contains($commission, "\$sender === 'artist' && (string) (\$message['body_html']"), 'Only the artist\'s own lines are shown formatted; a collector\'s reply stays plain text');
foreach (['bold', 'italic', 'bullets', 'numbers', 'link'] as $button) $check(str_contains($format, "\$button('{$button}', t('reply_format."), "The toolbar has {$button}, labelled through t()");
$check(str_contains($core, "getData('text/plain')") && str_contains($core, "key === 'b' ? 'bold' : key === 'i' ? 'italic'") && str_contains($core, 'event.ctrlKey || event.metaKey'), 'Pasting gives plain words; Ctrl or Cmd with B and I work');
$check(!preg_match('/[\x{2014}\x{2013}]/u', $format) && !preg_match('/\b(colour|favourite|organis)/i', $format), 'Toolbar words: no em dashes, US spelling');
$check(str_contains($schema, "'0067_formatted_replies'") && preg_match("/'0067_formatted_replies', \[\s*\"ALTER TABLE message_thread_messages ADD COLUMN IF NOT EXISTS body_html TEXT NULL\",\s*\"ALTER TABLE commission_messages ADD COLUMN IF NOT EXISTS body_html TEXT NULL\",\s*\]/", $schema) === 1, 'The formatting migration only adds one optional column to each conversation');
// The toolbar stays out of the way (owner instruction, 16 October 2026): an "Aa" beside Send opens a slim row, closed by default.
$css = $read('public/assets/app.css');
$check(str_contains($format, "role=\"toolbar\" aria-label=\"' . h(t('reply_format.toolbar', 'Formatting')) . '\" hidden>'"), 'The row of formatting buttons is closed when the page opens');
$check(str_contains($format, 'data-reply-format-toggle aria-expanded="false"') && str_contains($format, '<span aria-hidden="true">Aa</span>') && str_contains($format, "t('reply_format.toggle', 'Formatting')"), 'An "Aa" button opens and closes the row, labelled through t()');
$check(str_contains($modules, '<div class="msg-reply-send"><?=reply_format_toggle()?><button class="people-save" type="submit">'), 'In Messages the Aa button sits beside Reply in email');
$check(str_contains($commission, '<div class="msg-reply-send"><?= reply_format_toggle() ?><button class="people-save" type="submit"><?= h(t(\'messages.reply.send\', \'Reply in email\')) ?></button></div>') && substr_count($commission, 'reply_format_toggle()') === 1, 'On the artist\'s commission reply the Aa button sits beside Reply in email, as in Messages; the collector\'s box has none');
$check(str_contains($core, "const open = bar.hidden;") && str_contains($core, "toggle.setAttribute('aria-expanded', open ? 'true' : 'false');"), 'Pressing Aa opens and closes the row');
$check(strpos($core, "box.addEventListener('keydown'") > strpos($core, "const open = bar.hidden;") && !str_contains($core, 'if (bar.hidden) return'), 'Ctrl or Cmd with B, I and K work while the row is closed');
$check(!str_contains($css, '.reply-format-toggle{display:none'), 'The Aa button is not hidden by the stylesheet');
// Photos in replies (owner decision, 16 October 2026): a photo button beside Aa, two choices, 4 at most, private.
$photosPhp = $read('public/app/reply_photos.php');
$index = $read('public/studio/index.php');
$media = $read('public/app/media.php');
$mail = $read('public/app/mail.php');
$check(str_contains($modules, '<div class="msg-reply-actions"><?=reply_photos_button()?><div class="msg-reply-send"><?=reply_format_toggle()?>'), 'In Messages the photo button sits next to Aa, beside Reply in email');
$check(str_contains($commission, '<div class="msg-reply-actions"><?= reply_photos_button() ?><div class="msg-reply-send"><?= reply_format_toggle() ?>') && substr_count($commission, 'reply_photos_button()') === 1 && substr_count($commission, 'reply_photos_picker(') === 1, 'On the artist\'s commission reply the photo button sits next to Aa; the collector\'s box has none');
$check(str_contains($modules, '<form class="msg-reply" method="post" enctype="multipart/form-data"') && str_contains($commission, '<form class="cjob-reply" method="post" enctype="multipart/form-data"'), 'Both reply forms can carry photos');
$check(str_contains($modules, 'reply_photos_from_request())') && str_contains($commission, 'reply_photos_prepare($studioId, (int) $sale[\'artwork_id\'], reply_photos_from_request())'), 'Both replies send their chosen photos to the server');
$check(str_contains($photosPhp, "t('reply_photos.work', 'This work\\'s photos')") && str_contains($photosPhp, "t('reply_photos.device', 'Add from your computer or phone')") && str_contains($photosPhp, "t('reply_photos.button', 'Add photos')") && str_contains($photosPhp, "icon('image')") && !str_contains($photosPhp, 'paperclip'), 'The photo button (a photo icon) offers the two choices, words through t()');
$check(str_contains($photosPhp, 'const REPLY_PHOTOS_MAX = 4;') && str_contains($photosPhp, 'const REPLY_PHOTO_LONG_SIDE = 1600;') && str_contains($photosPhp, "media_private_relative_path(\$studioId, 'replies', 'webp')") && str_contains($photosPhp, 'imagewebp($canvas, $partial, 82)'), 'Up to 4 photos, resized to 1600 px, kept as WebP in the private folder');
$check(str_contains($photosPhp, "'content_type' => 'image/jpeg'") && str_contains($photosPhp, 'imagejpeg($image, null, 86)') && str_contains($photosPhp, '<img src="cid:'), 'The email gets JPG photos shown inside it');
$check(str_contains($mail, "\$payload['attachments'][] = ['filename'") && str_contains($mail, "['content_id' => (string) \$file['content_id']]") && str_contains($mail, "['ContentID' => 'cid:' . (string) \$file['content_id']]"), 'The mail provider gets the photos as inline attachments');
$check(str_contains($index, "if (\$page === 'reply-photo') reply_photo_handle_route();") && str_contains($photosPhp, "if (!is_array(\$viewer)) media_route_not_found();") && str_contains($photosPhp, "media_send_file((string) \$photo['storage_path'], false);"), 'A reply photo is served only to a signed-in owner, never cached publicly');
$check(str_contains($media, '|replies)/[a-f0-9]{40}\.(?:jpg|png|webp)$~D') && !str_contains($photosPhp, 'public_path('), 'Reply photos live in private storage only, never in the public folder');
$check(str_contains($threads, '[$photos, $leftOut] = reply_photos_from_email($studioId, $event);') && str_contains($commission, '[$photos, $leftOut] = reply_photos_from_email($studioId, $event);') && str_contains($photosPhp, '/emails/receiving/'), 'Photos in a collector\'s emailed answer are kept, in Messages and on commissions');
$check(str_contains($commission, "\$viewer === 'artist' ? reply_photos_html(") && str_contains($commission, 'reply_photos_count_line('), 'The collector\'s commission page never shows the photos, only that they were sent by email');
$check(str_contains($commission, 'reply_photos_for_commission($studioId, $saleId)') && str_contains($commission, '<div class="cjob-photos">'), 'A commission\'s photos are also kept on its Progress timeline');
$check(str_contains($core, 'new DataTransfer()') && str_contains($core, "if (chosen.length >= max) { say(words.tooMany); break; }") && str_contains($core, 'if (file.size > maxBytes) { say(words.tooLarge); continue; }') && str_contains($core, "remove.textContent = '×';"), 'The page keeps at most 4 photos, shows thumbnails with ×, and refuses calmly');
$check(str_contains($schema, "'0068_reply_photos'") && preg_match("/'0068_reply_photos', \[\s*\"CREATE TABLE IF NOT EXISTS reply_photos \(/", $schema) === 1, 'The photo migration only adds one table');
$check(!preg_match('/[\x{2014}\x{2013}]/u', $photosPhp) && !preg_match('/\b(colour|favourite|organis)/i', $photosPhp), 'Photo words: no em dashes, US spelling');
echo "All message thread contract checks passed.\n";
