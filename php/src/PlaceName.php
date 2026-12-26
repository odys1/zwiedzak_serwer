<?php
declare(strict_types=1);

final class PlaceName
{
    public static function normalize(string $name): string
    {
        $name = strtr($name, ['ł' => 'l', 'Ł' => 'L']);
        $normalized = function_exists('iconv')
            ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
            : false;
        if ($normalized === false) {
            $normalized = $name;
        }
        $normalized = strtolower($normalized);
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?? '';
        return trim($normalized);
    }
}
