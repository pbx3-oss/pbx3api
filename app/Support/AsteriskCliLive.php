<?php

namespace App\Support;

/**
 * Best-effort live PBX reads via syshelper. List views stay usable when Asterisk
 * or syshelper is down (unlike get_ami_handle(), which 503s the request).
 */
final class AsteriskCliLive
{
    /**
     * Agent pkey → logged-in extension, keyed by tenant shortuid then agent pkey.
     *
     * @return array{available: bool, logins: array<string, array<string, string>>}
     */
    public static function agentLogins(): array
    {
        [$out, $err] = pbx3_request_syscmd("/usr/sbin/asterisk -rx 'database show' 2>/dev/null");
        if ($err !== null || $out === null || $out === '') {
            return ['available' => false, 'logins' => []];
        }

        $logins = [];
        foreach (preg_split("/\r\n|\n|\r/", $out) as $line) {
            if (! preg_match('#^/([^/]+)/dAgent/(\d+)\s*:\s*(\S+)#', trim($line), $m)) {
                continue;
            }
            $logins[$m[1]][$m[2]] = $m[3];
        }

        return ['available' => true, 'logins' => $logins];
    }

    /**
     * ConfBridge room (conference pkey) → party count.
     *
     * @return array{available: bool, rooms: array<string, int>}
     */
    public static function confbridgeRooms(): array
    {
        [$out, $err] = pbx3_request_syscmd("/usr/sbin/asterisk -rx 'confbridge list' 2>/dev/null");
        if ($err !== null || $out === null) {
            return ['available' => false, 'rooms' => []];
        }

        $rooms = [];
        foreach (preg_split("/\r\n|\n|\r/", $out) as $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, '=') || stripos($trim, 'Conference') !== false) {
                continue;
            }
            if (preg_match('/^(\S+)\s+(\d+)\b/', $trim, $m)) {
                $rooms[(string) $m[1]] = (int) $m[2];
            }
        }

        return ['available' => true, 'rooms' => $rooms];
    }
}
