<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$record = (string) file_get_contents($root . '/public/app/record.php');
$help = (string) file_get_contents($root . '/public/assets/studio-page-purpose.js');

function artwork_action_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

artwork_action_check(!str_contains($record, '<details>') && !str_contains($record, 'More actions'), 'The hidden More actions drawer must be removed from artwork records.');
artwork_action_check(str_contains($record, 'class="record-preview-actions"') && str_contains($record, '>Copy the link</button>'), 'Copy the link must be visible beside the artwork preview.');
artwork_action_check(str_contains($record, 'record-duplicate-action') && str_contains($record, 'Make a copy of this work'), 'Make a copy must be visible in History.');
artwork_action_check(str_contains($record, "'interest' => 'Who wants it'") && str_contains($record, 'Right now it is') && str_contains($record, 'Certificate of Authenticity'), 'The former drawer jobs must remain available in their named tabs.');
artwork_action_check(!str_contains($help, 'More actions → Remove this work'), 'Page help must not direct artists to the removed drawer.');
artwork_action_check(str_contains($help, 'Recently deleted in the left sidebar'), 'Page help must state where Recently deleted is located.');
artwork_action_check(!str_contains($help, 'Recently deleted under Settings') && !str_contains($help, 'Recently deleted is under Settings'), 'Recently deleted is its own sidebar item, not part of Settings (issue 816).');

echo "PASS artwork actions are visible in their natural locations\n";
