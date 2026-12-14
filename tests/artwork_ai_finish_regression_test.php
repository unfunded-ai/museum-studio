<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
function public_path(string $path = ''): string { return dirname(__DIR__).'/public/'.ltrim($path, '/'); }
function config(string $key, mixed $default = null): mixed { return $default; }
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/artwork_ai.php';

$artwork = ['id'=>25, 'studio_id'=>25, 'title'=>'Mara test work', 'row_version'=>1, 'images'=>[]];
$original = artwork_ai_fingerprint($artwork);
$artwork['row_version']++;
if (!hash_equals($original, artwork_ai_fingerprint($artwork))) throw new RuntimeException('A form version increment made an untouched AI draft stale.');
$artwork['title']='Artist edit';
if (hash_equals($original, artwork_ai_fingerprint($artwork))) throw new RuntimeException('A real artist edit was not detected.');

$sample = ['id'=>25, 'studio_id'=>25, 'images'=>[['storage_path'=>'assets/signup-samples/ashen-circle.webp']]];
$image = artwork_ai_primary_image($sample);
if ($image['sha256'] !== hash_file('sha256', public_path('assets/signup-samples/ashen-circle.webp'))) throw new RuntimeException('The sample main image was not read.');
if ($image['width'] > 1024 || $image['height'] > 1024) throw new RuntimeException('The AI image preview was not bounded.');
echo "PASS: unchanged AI draft survives form version claim; artist edit stays protected; sample image is safely prepared.\n";
