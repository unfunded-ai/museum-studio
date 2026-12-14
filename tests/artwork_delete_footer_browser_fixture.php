<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $page, array $params = []): string
{
    return '/' . $page . ($params === [] ? '' : '?' . http_build_query($params));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="test">';
}

require dirname(__DIR__) . '/public/app/record.php';

if (!function_exists('render_artwork_delete_footer')) {
    fwrite(STDERR, "The artwork record has no dedicated bottom-of-page deletion control.\n");
    exit(1);
}

?><!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body class="app-page studio-purpose-enabled">
  <a id="add-artwork-geometry" class="button button--primary" href="#" style="position:absolute;left:-9999px">Add artwork</a>
  <main class="workspace-main workspace-main--record">
    <div class="record-editor">
      <aside class="record-rail" aria-label="Artwork summary"><h1>A Letter Left Open</h1></aside>
      <section class="record-body">
        <header class="record-command"><div class="record-actions-panel"><strong>What would you like to do with this work?</strong></div></header>
        <div class="record-tab-content"><form class="record-tab-form"><section class="record-panel"><h2>The basics</h2><p>Saved artwork fields appear here.</p></section><button class="record-save" type="button">Save facts</button></form></div>
        <?php render_artwork_delete_footer(['title' => 'A Letter Left Open'], 42, 'facts'); ?>
      </section>
    </div>
  </main>
</body>
</html>
