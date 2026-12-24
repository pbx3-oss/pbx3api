<?php

namespace App\Support;

/**
 * PJSIP NOTIFY to a desk phone via phone-notify.sh.
 */
final class PhoneNotify
{
    private const CTL = '/opt/pbx3/scripts/phone-notify.sh';

    /**
     * @return array{0: bool, 1: string|null, 2: string|null} [ok, error, output]
     */
    public function send(string $action, string $endpoint, string $device): array
    {
        $action = strtolower(trim($action));
        $endpoint = trim($endpoint);
        if (! in_array($action, ['notify', 'sync'], true)) {
            return [false, 'Invalid phone action', null];
        }
        if ($endpoint === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $endpoint)) {
            return [false, 'Invalid endpoint', null];
        }

        $script = self::CTL;
        [$exists] = pbx3_request_syscmd('test -x '.escapeshellarg($script).' && echo yes');
        if (trim((string) $exists) !== 'yes') {
            return [false, 'phone-notify.sh is not installed on this node', null];
        }

        $cmd = escapeshellarg($script).' '.escapeshellarg($action).' '.escapeshellarg($endpoint).' '.escapeshellarg($device).' 2>&1';
        [$out, $err] = pbx3_request_syscmd($cmd, 15);
        if ($err !== null) {
            return [false, $err, null];
        }
        $text = trim((string) $out);
        if ($text === '' || ! preg_match('/Sending NOTIFY/i', $text)) {
            return [false, $text !== '' ? $text : 'Phone notify failed', $text];
        }

        return [true, null, $text];
    }
}
