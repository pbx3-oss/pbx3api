<?php

namespace App\Support;

/**
 * Primary LAN IPv4 for Network / Home display.
 * Static IPv4 is a secondary /32; Local IP must stay the iface LAN address.
 */
class PrimaryLanIpv4
{
    public static function detect(?string $staticIpv4 = null): ?string
    {
        $iface = self::iface();
        if ($iface === null) {
            return null;
        }
        $out = shell_exec('ip -4 -o addr show dev ' . escapeshellarg($iface) . ' 2>/dev/null');
        if (! is_string($out) || trim($out) === '') {
            return null;
        }

        return self::fromIpOutput($out, $staticIpv4);
    }

    public static function fromIpOutput(string $ipOutput, ?string $staticIpv4 = null): ?string
    {
        $static = trim((string) $staticIpv4);
        $candidates = [];
        foreach (preg_split('/\R/', $ipOutput) as $line) {
            if (! preg_match('/\binet\s+(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})\b/', $line, $m)) {
                continue;
            }
            $ip = $m[1];
            $prefix = (int) $m[2];
            if (str_starts_with($ip, '127.')) {
                continue;
            }
            $candidates[] = ['ip' => $ip, 'prefix' => $prefix];
        }
        if ($candidates === []) {
            return null;
        }

        $lan = array_values(array_filter(
            $candidates,
            fn (array $row) => $static === '' || $row['ip'] !== $static
        ));
        if ($lan === []) {
            $lan = $candidates;
        }

        foreach ($lan as $row) {
            if ($row['prefix'] < 32) {
                return $row['ip'];
            }
        }

        return $lan[0]['ip'];
    }

    private static function iface(): ?string
    {
        $route = trim(shell_exec('ip route show default 2>/dev/null') ?: '');
        if (preg_match('/\bdev\s+([A-Za-z0-9._-]+)/', $route, $m)) {
            return $m[1];
        }
        $links = shell_exec('ip -o link show up 2>/dev/null') ?: '';
        foreach (preg_split('/\R/', $links) as $line) {
            if (preg_match('/^\d+:\s+([^:]+):/', $line, $m)) {
                $name = trim($m[1]);
                if ($name !== '' && $name !== 'lo' && preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                    return $name;
                }
            }
        }

        return null;
    }
}
