<?php

namespace App\Support;

use App\Services\Tenant\ForwardingDestination;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EmergencyNumbers
{
    /** @return list<string> */
    public static function split($value): array
    {
        return array_values(array_unique(array_map(
            'strval',
            preg_split('/[\s,]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: []
        )));
    }

    public static function error($value): ?string
    {
        if ($value !== null && ! is_string($value)) {
            return 'Emergency numbers must be 2 to 6 digits, separated by spaces.';
        }
        $numbers = self::split($value);
        if ($numbers === [] || strlen(implode(' ', $numbers)) > 120) {
            return 'Enter emergency numbers separated by spaces (up to 120 characters).';
        }
        foreach ($numbers as $n) {
            if (! preg_match('/^[0-9]{2,6}$/D', $n)) {
                return 'Emergency numbers must be 2 to 6 digits, separated by spaces.';
            }
        }

        return null;
    }

    public static function normalize($value): string
    {
        return implode(' ', self::split($value));
    }

    /** @return list<string> */
    public static function forTenant(?object $tenant): array
    {
        if ($tenant === null || (string) ($tenant->serving_country ?? '') === '') {
            return [];
        }
        $value = $tenant->emergency ?? null;
        if ($value === null && Schema::hasTable('globals') && Schema::hasColumn('globals', 'emergency')) {
            $value = DB::table('globals')->value('emergency');
        }

        return array_values(array_filter(
            self::split($value),
            fn ($n) => preg_match('/^[0-9]{2,6}$/D', $n) === 1
        ));
    }

    public static function dialplanError(?string $dialplan, int $extLen, $cluster): ?string
    {
        $tenant = ForwardingDestination::tenant($cluster);
        $allowed = self::forTenant($tenant);
        if ($allowed !== []) {
            $tokens = preg_split('/\s+/', trim((string) $dialplan), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $tokens = array_filter($tokens, fn ($t) => ! (preg_match('/^[0-9]{2}$/D', $t) === 1 && in_array($t, $allowed, true)));
            $dialplan = implode(' ', $tokens);
        }

        return ExtLenPolicy::dialplanError($dialplan, $extLen);
    }

    public static function collisions(object $tenant, array $numbers): array
    {
        $warnings = [];
        $aliases = ForwardingDestination::aliases($tenant);
        $tables = [
            'ipphone' => 'extension',
            'queue' => 'queue or call group',
            'ivrmenu' => 'auto-attendant',
            'meetme' => 'conference',
            'greeting' => 'greeting',
        ];
        $hits = [];
        foreach ($tables as $table => $label) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'cluster') || ! Schema::hasColumn($table, 'pkey')) {
                continue;
            }
            foreach (DB::table($table)->whereIn('cluster', $aliases)->get() as $row) {
                $values = [(string) $row->pkey];
                if ($table === 'ipphone' && isset($row->shortuid)) {
                    $values[] = (string) $row->shortuid;
                }
                foreach (array_unique($values) as $v) {
                    if (in_array($v, $numbers, true)) {
                        $hits[] = "{$v} ({$label})";
                    }
                }
            }
        }
        if (in_array((string) $tenant->pkey, $numbers, true)) {
            $hits[] = $tenant->pkey.' (tenant open/close control)';
        }
        if ($hits !== []) {
            $warnings[] = [
                'type' => 'emergency_collision',
                'message' => 'Emergency numbers overlap internal numbers: '.implode(', ', array_unique($hits))
                    .'. After Commit, dialing these numbers places an emergency call. Change the internal numbers to avoid the conflict.',
            ];
        }

        return $warnings;
    }
}
