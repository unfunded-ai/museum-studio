<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/public/studio/index.php');
$artworkAi = file_get_contents($root . '/public/app/artwork_ai.php');
$record = file_get_contents($root . '/public/app/record.php');
$settings = file_get_contents($root . '/public/app/settings_approved.php');
$client = file_get_contents($root . '/public/assets/artwork-ai.js');
$help = file_get_contents($root . '/public/assets/studio-page-purpose.js');
$styles = file_get_contents($root . '/public/assets/artwork-ai.css');

foreach (compact('index', 'artworkAi', 'record', 'settings', 'client', 'help', 'styles') as $name => $contents) {
    if ($contents === false) throw new RuntimeException('Could not read ' . $name . '.');
}

if (!str_contains($styles, 'color:#808080;')) {
    throw new RuntimeException('The OPERATIONS wordmark text must use exact 50% gray.');
}
if (!str_contains($styles, 'font-size:1.04em;')) {
    throw new RuntimeException('The inline wordmark must be slightly larger than the surrounding heading text.');
}
if (!str_contains($styles, 'font-size:15px; font-weight:700;')) {
    throw new RuntimeException('The edit reassurance must match the standard explanatory copy size and stay bold.');
}
if (!str_contains($styles, 'grid-template-columns:minmax(0,1fr) minmax(0,1fr);')) {
    throw new RuntimeException('The final Add Work step must split the note and decision into equal halves.');
}
if (!str_contains($styles, '.artwork-finish-choice-buttons { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:16px;')) {
    throw new RuntimeException('The two final Add Work choices must sit beside each other.');
}
foreach (['class="artwork-finish-choice-buttons"', 'class="button button--secondary artwork-save-draft"', 'class="button button--secondary artwork-gallery-preview-button"'] as $layoutHook) {
    if (!str_contains($index, $layoutHook)) {
        throw new RuntimeException('The final decision controls are missing their approved layout hook: ' . $layoutHook);
    }
}
foreach (['background:#808080;', 'color:#fff;', 'min-height:120px;', 'padding-top:47px;', 'margin-top:56px;', '> .button:only-of-type { grid-column:1 / -1; }', 'opacity:.68;'] as $visualRule) {
    if (!str_contains($styles, $visualRule)) {
        throw new RuntimeException('The final decision panel is missing an approved visual rule: ' . $visualRule);
    }
}
if (preg_match('/\.artwork-finish-section\s*\{[^}]*margin-top/s', $styles)) {
    throw new RuntimeException('The final decision panel must use the standard spacing between form sections.');
}
if (!str_contains($styles, '.artwork-form > .artwork-gallery-preview-row { order:5; }')) {
    throw new RuntimeException('The gallery preview must remain after step four in the reordered mobile form.');
}
if (preg_match('/\.artwork-finish-choice\s*\{[^}]*border-top/s', $styles)) {
    throw new RuntimeException('The Museum.Studio action panel still contains the retired horizontal rule.');
}
foreach (['Museum.Studio AI', 'You can edit this at any time.'] as $copy) {
    if (!str_contains($index . $artworkAi, $copy)) {
        throw new RuntimeException('Artwork writing is missing approved copy: ' . $copy);
    }
}

foreach (['No, save as draft', 'Yes, finish my entry', 'Preview this entry in gallery', 'class="artwork-finish-grid"'] as $copy) {
    if (!str_contains($index . $artworkAi, $copy)) {
        throw new RuntimeException('Artwork writing is missing the approved action treatment: ' . $copy);
    }
}

// Owner decision 24 Sep 2026: before saving, the preview explains itself in a popup instead of sitting greyed out.
if (!str_contains($index, 'type="button" data-artwork-preview-needs-save>Preview this entry in gallery</button>')
    || !str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/destructive-alert-dialog.js'), "'Save the artwork first'")) {
    throw new RuntimeException('Before saving, the gallery preview must open the Save the artwork first popup.');
}

if (!str_contains($record, "url('public-artwork',['id'=>\$id,'preview'=>1])")) {
    throw new RuntimeException('A reviewed AI entry must offer its private gallery preview.');
}

foreach (['Needed for Museum.Studio to finish your entry', 'In only a few words, describe what inspired the work, what it shows or means, the mood you intended, and any material, process, or detail the image cannot explain.', 'Write at least 10 words about the work so Museum.Studio can finish your entry.'] as $requiredNoteCopy) {
    if (!str_contains($index . $artworkAi . $record . $client, $requiredNoteCopy)) {
        throw new RuntimeException('Conditional Museum.Studio note requirement is incomplete: ' . $requiredNoteCopy);
    }
}

if (!str_contains($client, "match(/[\\p{L}\\p{N}]+/gu)") || !str_contains($index . $record, "preg_match_all('/[\\p{L}\\p{N}]+/u'")) {
    throw new RuntimeException('The 10-word AI note rule must be enforced in both the browser and server.');
}
if (!str_contains($client, 'noteWordCount < 10') || substr_count($index . $record, '<10') < 2) {
    throw new RuntimeException('The browser and both server entry points must require 10 actual words.');
}
if (!str_contains($client, "event.submitter?.value === 'ai'") || !str_contains($index, '$useAi&&preg_match_all')) {
    throw new RuntimeException('The note minimum must apply only when Museum.Studio is asked to finish the entry.');
}
if (substr_count($index . $artworkAi, 'data-artwork-note-error') < 2 || !str_contains($client, "error.textContent = message")) {
    throw new RuntimeException('The 10-word rule must show a persistent inline prompt at both AI entry points.');
}

foreach (['Your data is private and is never resold.', 'Saved as a private draft. Only the title is needed now, the rest can wait.', 'Save without a description', 'Write first draft'] as $removedActionCopy) {
    if (str_contains($index . $artworkAi, $removedActionCopy)) {
        throw new RuntimeException('Artwork writing still contains retired copy: ' . $removedActionCopy);
    }
}

if (str_contains($index . $artworkAi, 'type="checkbox" name="ai_consent"')) {
    throw new RuntimeException('Artwork writing still shows a redundant consent checkbox.');
}

foreach (['OpenAI', 'API data policy', 'up to 30 days', 'powered by'] as $removedProviderCopy) {
    if (str_contains($index . $artworkAi . $record . $help, $removedProviderCopy)) {
        throw new RuntimeException('Customer-facing artwork writing still exposes provider copy: ' . $removedProviderCopy);
    }
}

// Owner decision 10 Dec 2026: AI writing is off in the first release, so the Add Work step promises nothing.
if (str_contains($index, 'to finish your entry!') || str_contains($index, 'artwork-finish-heading')) {
    throw new RuntimeException('The Add Work step must not promise that Museum.Studio will finish the entry.');
}
if (str_contains($index, '<div class="form-section__intro artwork-finish-heading"><span>04</span>')) {
    throw new RuntimeException('The final decision panel still shows the retired step-four circle.');
}
if (str_contains($index, 'artwork-finish-required-note') || str_contains($index, 'Private notes used to prepare your writing')) {
    throw new RuntimeException('The Add Work note must not say it is needed or used to prepare writing.');
}
foreach (['data-artwork-gallery-preview', 'artwork-gallery-preview-dialog', 'Desktop', 'Phone', 'Back to artwork'] as $previewTreatment) {
    if (!str_contains($record . $client, $previewTreatment)) {
        throw new RuntimeException('Artwork gallery preview is missing the microsite-style preview treatment: ' . $previewTreatment);
    }
}

foreach (['Let Museum write the first draft', 'What is shared with AI?', 'I agree to send my main image and artwork notes to OpenAI'] as $oldCopy) {
    if (str_contains($index . $artworkAi, $oldCopy)) {
        throw new RuntimeException('Artwork writing still exposes old copy: ' . $oldCopy);
    }
}

foreach (['Prefer to use your own AI instead', 'name="own_ai_provider"', "save_studio_setting(\$pdo,\$studioId,'own_ai_provider'", "save_studio_setting(\$pdo, \$studioId, 'own_ai_provider'"] as $removed) {
    if (str_contains($settings, $removed)) {
        throw new RuntimeException('Personal AI provider setting still exists: ' . $removed);
    }
}

if (str_contains($client . $help, 'Fill in the rest')) {
    throw new RuntimeException('Supporting artwork guidance still uses the old feature name.');
}

if (!str_contains($artworkAi, "if(!\$enabled)return;")) {
    throw new RuntimeException('With AI writing off and no draft waiting, the Words tab must show no AI panel.');
}

echo "Museum.Studio AI copy contract test passed.\n";
