<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/*
 * Every visible word goes through t() (owner instruction, 14 October 2026).
 * Today it returns the English text with {name} placeholders filled in. The
 * language setting planned for later swaps the English text for the studio's
 * language by key, here and nowhere else. Output still goes through h().
 */
if (!function_exists('t')) {
    function t(string $key, string $english, array $values = []): string
    {
        if ($values === []) {
            return $english;
        }
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs['{'.$name.'}'] = (string) $value;
        }
        return strtr($english, $pairs);
    }
}
