<?php

namespace App\Services;

/**
 * Compact per-carrier From / PAID / Diversion policy.
 * Empty policy uses the default identity recipe.
 */
class IdentityPolicy
{
    public const CHOICES = ['original', 'pbx', 'tenant', 'trunk', 'explicit'];

    public const DIVERSION = ['omit', 'original', 'pbx', 'tenant', 'trunk', 'explicit'];

    public const FORMATS = ['plus', 'e164', 'national'];

    public const KEYS = [
        'direct_from', 'direct_pai',
        'same_from', 'same_pai',
        'cross_from', 'cross_pai',
        'diversion',
        'from_number', 'pai_number', 'carrier_clid',
        'from_format', 'pai_format', 'diversion_format',
        'carrier_group',
    ];

    public static function parse(?string $raw): array
    {
        $out = [];
        foreach (explode(';', (string) $raw) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $part, 2));
            if ($k !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    public static function format(array $pairs): string
    {
        $parts = [];
        foreach (self::KEYS as $key) {
            $value = trim((string) ($pairs[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $key.'='.$value;
            }
        }

        return implode(';', $parts);
    }

    public static function validationError(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        if (strlen($raw) > 1024) {
            return 'Identity policy is too long.';
        }
        $pairs = self::parse($raw);
        foreach ($pairs as $key => $value) {
            if (! in_array($key, self::KEYS, true)) {
                return "Unknown identity setting: {$key}.";
            }
            if (in_array($key, ['direct_from', 'direct_pai', 'same_from', 'same_pai', 'cross_from', 'cross_pai'], true)
                && ! in_array($value, self::CHOICES, true)) {
                return "Invalid identity choice for {$key}.";
            }
            if ($key === 'diversion' && ! in_array($value, self::DIVERSION, true)) {
                return 'Invalid Diversion choice.';
            }
            if (in_array($key, ['from_format', 'pai_format', 'diversion_format'], true)
                && ! in_array($value, self::FORMATS, true)) {
                return "Invalid number format for {$key}.";
            }
            if (in_array($key, ['from_number', 'pai_number', 'carrier_clid'], true)
                && ! preg_match('/^\+?[0-9]{6,16}$/', $value)) {
                return "Invalid identity number for {$key}.";
            }
            if ($key === 'carrier_group' && ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value)) {
                return 'Carrier group may use letters, digits, dot, underscore, or hyphen.';
            }
        }

        return null;
    }
}
