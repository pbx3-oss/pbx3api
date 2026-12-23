<?php

namespace App\Support;

/** IPv4 host or CIDR for instance Fail2ban unban / whitelist. */
final class Fail2banIp
{
    public static function isIpv4(string $value): bool
    {
        $value = trim($value);

        return $value !== '' && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public static function isIpv4OrCidr(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (! str_contains($value, '/')) {
            return self::isIpv4($value);
        }
        [$net, $bits] = explode('/', $value, 2);
        if (! self::isIpv4($net) || ! ctype_digit($bits)) {
            return false;
        }
        $n = (int) $bits;

        return $n >= 0 && $n <= 32;
    }
}
