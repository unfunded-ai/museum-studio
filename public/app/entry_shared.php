<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Small helpers that both entry points need: the website (index.php) and the studio
 * (studio/index.php). They used to sit in the one index.php.
 */

function asset_url(string $path): string
{
    return site_asset_url($path);
}

function render_flashes(): void
{
    foreach (take_flashes() as $message) {
        $type = in_array($message['type'] ?? '', ['success', 'error', 'notice'], true) ? $message['type'] : 'notice';
        ?>
        <div class="alert alert--<?= h($type) ?>" role="status"><?= h($message['message'] ?? '') ?></div>
        <?php
    }
}

function decimal_display(mixed $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
}

