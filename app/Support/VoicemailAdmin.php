<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Delete mailbox messages or reset the voicemail PIN via voicemail-admin.sh.
 *
 * Asterisk voicemail context is the tenant shortuid (GenAst / dialplan).
 * Mailbox id is the extension pkey.
 */
final class VoicemailAdmin
{
    private const CTL = '/opt/pbx3/scripts/voicemail-admin.sh';

    /**
     * @return array{0: bool, 1: string|null} [ok, error]
     */
    public function deleteMessages(string $cluster, string $mailbox): array
    {
        return $this->run('delete', $cluster, $mailbox);
    }

    /**
     * @return array{0: bool, 1: string|null} [ok, error]
     */
    public function resetPin(string $cluster, string $mailbox): array
    {
        return $this->run('reset-pin', $cluster, $mailbox);
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    public function setPin(string $cluster, string $mailbox, string $pin): array
    {
        $pin = trim($pin);
        if (! preg_match('/^[0-9]{3,10}$/', $pin)) {
            return [false, 'PIN must be 3 to 10 digits'];
        }

        return $this->run('set-pin', $cluster, $mailbox, $pin);
    }

    /**
     * Tenant shortuid used as the voicemail context.
     */
    public function tenantContext(string $cluster): ?string
    {
        $row = DB::table('cluster')
            ->where('pkey', $cluster)
            ->orWhere('shortuid', $cluster)
            ->orWhere('id', $cluster)
            ->first(['shortuid', 'pkey']);

        $short = trim((string) ($row->shortuid ?? ''));
        if ($short !== '') {
            return $short;
        }
        $pkey = trim((string) ($row->pkey ?? $cluster));

        return $pkey !== '' ? $pkey : null;
    }

    /**
     * @return list<string>
     */
    public function contextCandidates(string $cluster): array
    {
        $out = [];
        $primary = $this->tenantContext($cluster);
        if ($primary !== null) {
            $out[] = $primary;
        }
        foreach (cluster_identifier_aliases($cluster) as $alias) {
            $alias = trim((string) $alias);
            if ($alias !== '' && ! in_array($alias, $out, true)) {
                $out[] = $alias;
            }
        }
        $stored = trim($cluster);
        if ($stored !== '' && ! in_array($stored, $out, true)) {
            $out[] = $stored;
        }

        return $out;
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private function run(string $action, string $cluster, string $mailbox, ?string $extra = null): array
    {
        $mailbox = trim($mailbox);
        $contexts = $this->contextCandidates($cluster);
        if ($contexts === [] || ! $this->safeToken($mailbox)) {
            return [false, 'Invalid voicemail context or mailbox'];
        }
        foreach ($contexts as $context) {
            if (! $this->safeToken($context)) {
                return [false, 'Invalid voicemail context or mailbox'];
            }
        }

        $script = self::CTL;
        [$exists] = pbx3_request_syscmd('test -x '.escapeshellarg($script).' && echo yes');
        if (trim((string) $exists) !== 'yes') {
            return [false, 'voicemail-admin.sh is not installed on this node'];
        }

        $lastErr = 'Voicemail admin command failed';
        foreach ($contexts as $context) {
            $cmd = escapeshellarg($script).' '.escapeshellarg($action).' '.escapeshellarg($context).' '.escapeshellarg($mailbox);
            if ($extra !== null) {
                $cmd .= ' '.escapeshellarg($extra);
            }
            $cmd .= ' 2>&1';
            [$out, $err] = pbx3_request_syscmd($cmd, 15);
            if ($err !== null) {
                return [false, $err];
            }
            $text = trim((string) $out);
            if ($text === 'deleted' || $text === 'reset' || $text === 'pin-set') {
                return [true, null];
            }
            $lastErr = $text !== '' ? $text : $lastErr;
            if (($action === 'reset-pin' || $action === 'set-pin') && ! str_contains($text, 'Commit first')) {
                return [false, $lastErr];
            }
        }

        return [false, $lastErr];
    }

    private function safeToken(string $value): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]+$/', $value);
    }
}
