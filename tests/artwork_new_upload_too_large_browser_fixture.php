<?php

declare(strict_types=1);

// The Add an artwork form attributes and fields that app-core.js reads, with a
// 1 MB whole-upload limit, so the check before sending can be tried in a real
// browser. ?returned=1 is the form as it comes back after a too-large upload.
$message = 'Your pictures were too large to send together. Add them in smaller groups or use smaller files.';
$returned = isset($_GET['returned']);
$studio = (int) ($_GET['studio'] ?? 1);
// A successful save lands on another Studio page (Your works, or the record),
// which loads the same scripts but has no Add an artwork form. ?plain=1 is any
// such page.
// ?refuse=1: the server refuses the upload and sends the artist back to the
// form, as Studio does after a too-large upload (303 to the returned form).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_GET['refuse'])) {
    header('Location: ?returned=1&studio=' . $studio, true, 303);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || isset($_GET['plain'])) {
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Your works</title></head><body><p>SENT</p><script src="/public/assets/app-core.js"></script></body></html>';
    exit;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Add an artwork fixture</title></head><body>
<form method="post" enctype="multipart/form-data" data-artwork-form data-studio="<?= $studio ?>" data-post-bytes="1048576" data-file-bytes="1048576" data-too-large-together="<?= htmlspecialchars($message, ENT_QUOTES) ?>"<?= $returned ? ' data-upload-too-large' : '' ?>>
  <input type="hidden" name="csrf_token" value="fixture">
  <label><input type="radio" name="category" value="Painting" checked> Painting</label>
  <label><input type="radio" name="category" value="Sculpture"> Sculpture</label>
  <input type="file" name="primary_image" data-image-input>
  <input type="file" name="additional_images[]" multiple data-image-input>
  <div data-image-error role="alert"></div>
  <input name="title" value="">
  <textarea name="concept_note"></textarea>
  <button type="submit" name="completion_mode" value="manual">Save artwork as draft</button>
</form>
<script src="/public/assets/app-core.js"></script>
</body></html>
