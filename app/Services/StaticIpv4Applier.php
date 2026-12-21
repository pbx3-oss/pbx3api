<?php

namespace App\Services;

use RuntimeException;

/**
 * Apply globals.staticipv4 on the host via the pbx3 helper (syshelper).
 * Save uses --old/--new; Commit/boot use --sync.
 */
class StaticIpv4Applier
{
    public const SCRIPT = '/opt/pbx3/php/utilities/apply-staticipv4.php';

    public function apply(?string $oldIp, ?string $newIp): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $old = $this->normalize($oldIp);
        $new = $this->normalize($newIp);
        $script = env('PBX3_STATICIPV4_SCRIPT', self::SCRIPT);
        $cmd = '/usr/bin/php ' . escapeshellarg($script)
            . ' --old ' . escapeshellarg($old)
            . ' --new ' . escapeshellarg($new)
            . ' 2>&1';
        $this->run($cmd);
    }

    public function syncFromDb(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $script = env('PBX3_STATICIPV4_SCRIPT', self::SCRIPT);
        $cmd = '/usr/bin/php ' . escapeshellarg($script) . ' --sync 2>&1';
        $this->run($cmd);
    }

    public function normalize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        return trim((string) $value);
    }

    public function isValid(?string $value): bool
    {
        $ip = $this->normalize($value);
        return $ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private function run(string $cmd): void
    {
        [$out, $err] = pbx3_request_syscmd($cmd, 15);
        if ($err !== null) {
            throw new RuntimeException($err);
        }
        // apply-staticipv4.php prints errors on stderr; syshelper merges 2>&1.
        if (is_string($out) && $out !== '' && preg_match('/failed to|must be a valid|no UP interface|could not/i', $out)) {
            throw new RuntimeException(trim($out));
        }
    }
}
