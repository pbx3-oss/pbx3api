<?php

namespace App\Support;

/**
 * Own-mailbox list / play / download / delete via voicemail-admin.sh.
 */
final class DeskMailbox
{
    public function __construct(private readonly VoicemailAdmin $admin) {}

    /**
     * @return array{0: list<array<string, mixed>>, 1: string|null}
     */
    public function list(string $cluster, string $mailbox): array
    {
        [$ok, $out, $err] = $this->run('list', $cluster, $mailbox);
        if (! $ok) {
            return [[], $err];
        }
        $decoded = json_decode(trim($out), true);

        return [is_array($decoded) ? $decoded : [], null];
    }

    /**
     * Copy message audio to a www-data-readable temp file.
     *
     * @return array{0: string|null, 1: string|null} [path, error]
     */
    public function stageAudio(string $cluster, string $mailbox, string $folder, string $msgid): array
    {
        [$ok, $out, $err] = $this->run('stage-audio', $cluster, $mailbox, [$folder, $msgid]);
        if (! $ok) {
            return [null, $err];
        }
        $path = trim($out);
        if ($path === '' || ! is_file($path)) {
            return [null, 'Staged voicemail audio is missing'];
        }

        return [$path, null];
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    public function markOld(string $cluster, string $mailbox, string $msgid): array
    {
        [$ok, , $err] = $this->run('mark-old', $cluster, $mailbox, [$msgid]);

        return [$ok, $err];
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    public function deleteMessage(string $cluster, string $mailbox, string $folder, string $msgid): array
    {
        [$ok, , $err] = $this->run('delete-msg', $cluster, $mailbox, [$folder, $msgid]);

        return [$ok, $err];
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    public function setPin(string $cluster, string $mailbox, string $pin): array
    {
        [$ok, , $err] = $this->run('set-pin', $cluster, $mailbox, [$pin]);

        return [$ok, $err];
    }

    /**
     * @param  list<string>  $extra
     * @return array{0: bool, 1: string, 2: string|null}
     */
    private function run(string $action, string $cluster, string $mailbox, array $extra = []): array
    {
        $mailbox = trim($mailbox);
        $contexts = $this->admin->contextCandidates($cluster);
        if ($contexts === [] || ! preg_match('/^[A-Za-z0-9_-]+$/', $mailbox)) {
            return [false, '', 'Invalid voicemail context or mailbox'];
        }

        $script = '/opt/pbx3/scripts/voicemail-admin.sh';
        [$exists] = pbx3_request_syscmd('test -x '.escapeshellarg($script).' && echo yes');
        if (trim((string) $exists) !== 'yes') {
            return [false, '', 'voicemail-admin.sh is not installed on this node'];
        }

        $lastErr = 'Voicemail mailbox command failed';
        foreach ($contexts as $context) {
            if (! preg_match('/^[A-Za-z0-9_-]+$/', $context)) {
                return [false, '', 'Invalid voicemail context or mailbox'];
            }
            $parts = [escapeshellarg($script), escapeshellarg($action), escapeshellarg($context), escapeshellarg($mailbox)];
            foreach ($extra as $arg) {
                $parts[] = escapeshellarg((string) $arg);
            }
            $cmd = implode(' ', $parts).' 2>&1';
            [$out, $err] = pbx3_request_syscmd($cmd, 20);
            if ($err !== null) {
                return [false, '', $err];
            }
            $text = trim((string) $out);
            if ($action === 'list' && str_starts_with($text, '[')) {
                return [true, $text, null];
            }
            if ($action === 'stage-audio' && $text !== '' && ! str_contains($text, 'not found')) {
                return [true, $text, null];
            }
            if (in_array($text, ['marked-old', 'msg-deleted', 'pin-set'], true)) {
                return [true, $text, null];
            }
            $lastErr = $text !== '' ? $text : $lastErr;
        }

        return [false, '', $lastErr];
    }
}
