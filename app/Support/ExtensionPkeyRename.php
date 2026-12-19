<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Rewrite same-tenant references after an extension dial number (ipphone.pkey) changes.
 * SIP identity stays on shortuid; dialplan, destinations, and mailboxes still use pkey.
 */
final class ExtensionPkeyRename
{
    /**
     * @param  list<string>  $clusterAliases  tenant pkey / shortuid / id
     */
    public function rewriteReferences(string $oldPkey, string $newPkey, array $clusterAliases, ?string $tenantShortuid): void
    {
        $oldPkey = trim($oldPkey);
        $newPkey = trim($newPkey);
        if ($oldPkey === '' || $newPkey === '' || $oldPkey === $newPkey) {
            return;
        }
        if ($clusterAliases === []) {
            return;
        }

        $this->rewriteExactColumn('ipphone', 'dvrvmail', $oldPkey, $newPkey, $clusterAliases);
        $this->rewriteDestColumn('inroutes', ['openroute', 'closeroute', 'entry_dest'], $oldPkey, $newPkey, $clusterAliases);
        $this->rewriteIvrDestinations($oldPkey, $newPkey, $clusterAliases);
        $this->rewriteQueueMembersAndOutcome($oldPkey, $newPkey, $clusterAliases);
        $this->rewriteDestColumn('holiday', ['route', 'force_dest'], $oldPkey, $newPkey, $clusterAliases);
        $this->rewriteDestColumn('route_profile_line', ['destination'], $oldPkey, $newPkey, $clusterAliases);
        $this->rewriteClusterOperatorFields($oldPkey, $newPkey, $clusterAliases);
        $this->rewriteCosJunctions($oldPkey, $newPkey, $clusterAliases);
        $this->rewriteUserEndpoints($oldPkey, $newPkey, $clusterAliases);
        $this->moveVoicemailSpool($oldPkey, $newPkey, $tenantShortuid);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $clusterAliases
     */
    private function rewriteDestColumn(string $table, array $columns, string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }
            $rows = DB::table($table)->whereIn('cluster', $clusterAliases)->whereIn($column, [$oldPkey, '*'.$oldPkey])->get(['id', $column]);
            foreach ($rows as $row) {
                $rewritten = $this->rewriteDestValue((string) ($row->{$column} ?? ''), $oldPkey, $newPkey);
                if ($rewritten !== (string) ($row->{$column} ?? '')) {
                    DB::table($table)->where('id', $row->id)->update([$column => $rewritten]);
                }
            }
        }
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteExactColumn(string $table, string $column, string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $query = DB::table($table)->where($column, $oldPkey);
        if (Schema::hasColumn($table, 'cluster')) {
            $query->whereIn('cluster', $clusterAliases);
        }
        $query->update([$column => $newPkey]);
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteIvrDestinations(string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable('ivrmenu')) {
            return;
        }
        $columns = ['timeout'];
        for ($i = 0; $i <= 11; $i++) {
            $columns[] = 'option'.$i;
        }
        $this->rewriteDestColumn('ivrmenu', $columns, $oldPkey, $newPkey, $clusterAliases);
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteQueueMembersAndOutcome(string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable('queue')) {
            return;
        }
        $this->rewriteDestColumn('queue', ['outcome'], $oldPkey, $newPkey, $clusterAliases);
        if (! Schema::hasColumn('queue', 'members')) {
            return;
        }
        $rows = DB::table('queue')->whereIn('cluster', $clusterAliases)->get(['id', 'members']);
        foreach ($rows as $row) {
            $members = trim((string) ($row->members ?? ''));
            if ($members === '') {
                continue;
            }
            $tokens = preg_split('/\s+/', $members) ?: [];
            $changed = false;
            foreach ($tokens as $i => $token) {
                if ($token === $oldPkey) {
                    $tokens[$i] = $newPkey;
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('queue')->where('id', $row->id)->update(['members' => implode(' ', $tokens)]);
            }
        }
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteClusterOperatorFields(string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable('cluster')) {
            return;
        }
        foreach (['operator', 'sysop', 'blind_busy', 'holiday_force_dest', 'routeoverride'] as $column) {
            if (! Schema::hasColumn('cluster', $column)) {
                continue;
            }
            $rows = DB::table('cluster')
                ->where(function ($q) use ($clusterAliases) {
                    $q->whereIn('pkey', $clusterAliases)
                        ->orWhereIn('shortuid', $clusterAliases)
                        ->orWhereIn('id', $clusterAliases);
                })
                ->get(['id', $column]);
            foreach ($rows as $row) {
                $current = trim((string) ($row->{$column} ?? ''));
                $rewritten = $this->rewriteDestValue($current, $oldPkey, $newPkey);
                if ($rewritten !== $current) {
                    $value = in_array($column, ['operator', 'sysop'], true) && ctype_digit($rewritten)
                        ? (int) $rewritten
                        : $rewritten;
                    DB::table('cluster')->where('id', $row->id)->update([$column => $value]);
                }
            }
        }
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteCosJunctions(string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        foreach (['ipphonecosopen', 'ipphonecosclosed'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'ipphone_pkey')) {
                continue;
            }
            DB::table($table)
                ->where('ipphone_pkey', $oldPkey)
                ->whereIn('cluster', $clusterAliases)
                ->update(['ipphone_pkey' => $newPkey]);
        }
    }

    /**
     * @param  list<string>  $clusterAliases
     */
    private function rewriteUserEndpoints(string $oldPkey, string $newPkey, array $clusterAliases): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'endpoint')) {
            return;
        }
        $query = DB::table('users')->where('endpoint', $oldPkey);
        if (Schema::hasColumn('users', 'cluster') && $clusterAliases !== []) {
            $query->whereIn('cluster', $clusterAliases);
        }
        $query->update(['endpoint' => $newPkey]);
    }

    private function moveVoicemailSpool(string $oldPkey, string $newPkey, ?string $tenantShortuid): void
    {
        $base = '/var/spool/asterisk/voicemail';
        $contexts = ['default'];
        if ($tenantShortuid !== null && trim($tenantShortuid) !== '') {
            $contexts[] = trim($tenantShortuid);
        }
        foreach (array_unique($contexts) as $context) {
            $from = $base.'/'.$context.'/'.$oldPkey;
            $to = $base.'/'.$context.'/'.$newPkey;
            if (! is_dir($from) || file_exists($to)) {
                continue;
            }
            if (! @rename($from, $to)) {
                Log::warning('Extension pkey rename: could not move voicemail spool', [
                    'from' => $from,
                    'to' => $to,
                ]);
            }
        }
    }

    private function rewriteDestValue(string $value, string $oldPkey, string $newPkey): string
    {
        $trimmed = trim($value);
        if ($trimmed === $oldPkey) {
            return $newPkey;
        }
        if ($trimmed === '*'.$oldPkey) {
            return '*'.$newPkey;
        }

        return $value;
    }
}
