<?php

declare(strict_types=1);

// Removed on 28 Oct 2026: the getting started link and its video. The sidebar link, the first-login welcome video and its search entry
// stay gone.

$root = dirname(__DIR__);
function gone(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }

$index = (string) file_get_contents($root . '/public/studio/index.php');
gone(!str_contains($index, '<span>Getting started</span>'), 'No Getting started link in the sidebar');
gone(!str_contains($index, 'first_value_onboarding'), 'The welcome video no longer opens on first sign-in');
gone(!str_contains((string) file_get_contents($root . '/public/app/search_places.php'), 'Sidebar › Getting started'), 'Search no longer offers Getting started');
gone(!is_file($root . '/public/assets/onboarding/welcome-tour.mp4'), 'The welcome video file is removed');
