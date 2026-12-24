<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Same-tenant destinations that point at an extension or custom app.
 */
final class DestinationXref
{
    /**
     * @return list<array{kind: string, pkey: string, shortuid: string|null, label: string, field: string, route: string|null, route_id: string|null}>
     */
    public function forExtension(string $pkey, string $cluster): array
    {
        $aliases = cluster_identifier_aliases($cluster);
        if ($aliases === []) {
            $aliases = [$cluster];
        }
        $refs = [];
        $this->collectMailboxUsers($refs, $pkey, $aliases);
        $this->collectSharedDestinations($refs, $pkey, $aliases, true);
        $this->collectClusterFields($refs, $pkey, $aliases);
        $this->collectUsers($refs, $pkey, $aliases);

        return $refs;
    }

    /**
     * @return list<array{kind: string, pkey: string, shortuid: string|null, label: string, field: string, route: string|null, route_id: string|null}>
     */
    public function forCustomApp(string $pkey, string $cluster): array
    {
        $aliases = cluster_identifier_aliases($cluster);
        if ($aliases === []) {
            $aliases = [$cluster];
        }
        $refs = [];
        $this->collectSharedDestinations($refs, $pkey, $aliases, false);

        return $refs;
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectMailboxUsers(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('ipphone')) {
            return;
        }
        $rows = DB::table('ipphone')
            ->whereIn('cluster', $aliases)
            ->where('dvrvmail', $pkey)
            ->where('pkey', '!=', $pkey)
            ->orderBy('pkey')
            ->get(['pkey', 'shortuid', 'description', 'desc']);
        foreach ($rows as $row) {
            $refs[] = $this->ref(
                'extension',
                (string) $row->pkey,
                $row->shortuid ?? null,
                'Extension '.$row->pkey.' uses this voicemail box',
                'dvrvmail',
                'extension-detail',
                $row->shortuid ?? $row->pkey
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectSharedDestinations(array &$refs, string $pkey, array $aliases, bool $includeQueueMembers): void
    {
        $this->collectDestTable($refs, 'inroutes', $aliases, $pkey, ['openroute', 'closeroute', 'entry_dest'], 'inbound', 'Inbound', 'inbound-route-detail');
        $this->collectDestTable($refs, 'queue', $aliases, $pkey, ['outcome'], 'queue', 'Queue', 'queue-detail');
        if ($includeQueueMembers) {
            $this->collectQueueMembers($refs, $pkey, $aliases);
        }
        $this->collectIvr($refs, $pkey, $aliases);
        $this->collectDestTable($refs, 'holiday', $aliases, $pkey, ['route', 'force_dest'], 'holiday', 'Holiday', 'holidaytimer-detail');
        $this->collectRouteProfiles($refs, $pkey, $aliases);
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     * @param  list<string>  $columns
     */
    private function collectDestTable(
        array &$refs,
        string $table,
        array $aliases,
        string $pkey,
        array $columns,
        string $kind,
        string $kindLabel,
        string $route
    ): void {
        if (! Schema::hasTable($table)) {
            return;
        }
        $select = ['pkey'];
        if (Schema::hasColumn($table, 'shortuid')) {
            $select[] = 'shortuid';
        }
        if (Schema::hasColumn($table, 'cname')) {
            $select[] = 'cname';
        }
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }
            $select[] = $column;
        }
        $rows = DB::table($table)->whereIn('cluster', $aliases)->orderBy('pkey')->get($select);
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                if (! isset($row->{$column}) || ! $this->destMatches((string) $row->{$column}, $pkey)) {
                    continue;
                }
                $id = $row->shortuid ?? $row->pkey;
                $name = trim((string) ($row->cname ?? '')) !== '' ? (string) $row->cname : (string) $row->pkey;
                $refs[] = $this->ref(
                    $kind,
                    (string) $row->pkey,
                    $row->shortuid ?? null,
                    $kindLabel.' '.$name.' ('.$column.')',
                    $column,
                    $route,
                    $id
                );
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectQueueMembers(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('queue') || ! Schema::hasColumn('queue', 'members')) {
            return;
        }
        $rows = DB::table('queue')->whereIn('cluster', $aliases)->orderBy('pkey')->get(['pkey', 'shortuid', 'cname', 'members']);
        foreach ($rows as $row) {
            $tokens = preg_split('/\s+/', trim((string) ($row->members ?? ''))) ?: [];
            if (! in_array($pkey, $tokens, true)) {
                continue;
            }
            $name = trim((string) ($row->cname ?? '')) !== '' ? (string) $row->cname : (string) $row->pkey;
            $refs[] = $this->ref(
                'queue',
                (string) $row->pkey,
                $row->shortuid ?? null,
                'Queue '.$name.' (members)',
                'members',
                'queue-detail',
                $row->shortuid ?? $row->pkey
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectIvr(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('ivrmenu')) {
            return;
        }
        $columns = ['timeout'];
        for ($i = 0; $i <= 11; $i++) {
            $columns[] = 'option'.$i;
        }
        $select = array_merge(['pkey', 'shortuid', 'cname'], $columns);
        $rows = DB::table('ivrmenu')->whereIn('cluster', $aliases)->orderBy('pkey')->get($select);
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $value = trim((string) ($row->{$column} ?? ''));
                if ($column === 'timeout' && preg_match('/^\d+$/', $value)) {
                    continue;
                }
                if (! $this->destMatches($value, $pkey)) {
                    continue;
                }
                $name = trim((string) ($row->cname ?? '')) !== '' ? (string) $row->cname : (string) $row->pkey;
                $refs[] = $this->ref(
                    'ivr',
                    (string) $row->pkey,
                    $row->shortuid ?? null,
                    'IVR '.$name.' ('.$column.')',
                    $column,
                    'ivr-detail',
                    $row->shortuid ?? $row->pkey
                );
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectRouteProfiles(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('route_profile_line') || ! Schema::hasTable('route_profile')) {
            return;
        }
        $lines = DB::table('route_profile_line')
            ->whereIn('cluster', $aliases)
            ->get(['profile', 'mode', 'destination']);
        foreach ($lines as $line) {
            if (! $this->destMatches((string) ($line->destination ?? ''), $pkey)) {
                continue;
            }
            $profile = DB::table('route_profile')
                ->whereIn('cluster', $aliases)
                ->where(function ($q) use ($line) {
                    $q->where('shortuid', $line->profile)
                        ->orWhere('pkey', $line->profile);
                })
                ->first(['pkey', 'shortuid', 'cname', 'name']);
            if (! $profile) {
                continue;
            }
            $name = trim((string) ($profile->cname ?? $profile->name ?? '')) !== ''
                ? (string) ($profile->cname ?? $profile->name)
                : (string) $profile->pkey;
            $refs[] = $this->ref(
                'route_profile',
                (string) $profile->pkey,
                $profile->shortuid ?? null,
                'Route profile '.$name.' ('.$line->mode.')',
                'destination',
                'routeprofile-detail',
                $profile->shortuid ?? $profile->pkey
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectClusterFields(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('cluster')) {
            return;
        }
        $columns = [];
        foreach (['operator', 'sysop', 'blind_busy', 'holiday_force_dest', 'routeoverride'] as $column) {
            if (Schema::hasColumn('cluster', $column)) {
                $columns[] = $column;
            }
        }
        if ($columns === []) {
            return;
        }
        $rows = DB::table('cluster')
            ->where(function ($q) use ($aliases) {
                $q->whereIn('pkey', $aliases)
                    ->orWhereIn('shortuid', $aliases)
                    ->orWhereIn('id', $aliases);
            })
            ->get(array_merge(['pkey', 'shortuid'], $columns));
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                if (! $this->destMatches((string) ($row->{$column} ?? ''), $pkey)) {
                    continue;
                }
                $refs[] = $this->ref(
                    'tenant',
                    (string) $row->pkey,
                    $row->shortuid ?? null,
                    'Tenant '.$row->pkey.' ('.$column.')',
                    $column,
                    'tenant-detail',
                    $row->pkey
                );
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $refs
     * @param  list<string>  $aliases
     */
    private function collectUsers(array &$refs, string $pkey, array $aliases): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'endpoint')) {
            return;
        }
        $query = DB::table('users')->where('endpoint', $pkey);
        if (Schema::hasColumn('users', 'cluster')) {
            $query->whereIn('cluster', $aliases);
        }
        $rows = $query->get(['id', 'email', 'name']);
        foreach ($rows as $row) {
            $label = trim((string) ($row->email ?? $row->name ?? '')) !== ''
                ? (string) ($row->email ?? $row->name)
                : 'User '.$row->id;
            $refs[] = $this->ref(
                'user',
                (string) $row->id,
                null,
                'User '.$label.' (endpoint)',
                'endpoint',
                'user-edit',
                (string) $row->id
            );
        }
    }

    private function destMatches(string $value, string $pkey): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '' || strcasecmp($trimmed, 'None') === 0) {
            return false;
        }

        return $trimmed === $pkey || $trimmed === '*'.$pkey;
    }

    /**
     * @return array{kind: string, pkey: string, shortuid: string|null, label: string, field: string, route: string|null, route_id: string|null}
     */
    private function ref(
        string $kind,
        string $pkey,
        mixed $shortuid,
        string $label,
        string $field,
        ?string $route,
        mixed $routeId
    ): array {
        return [
            'kind' => $kind,
            'pkey' => $pkey,
            'shortuid' => $shortuid !== null && $shortuid !== '' ? (string) $shortuid : null,
            'label' => $label,
            'field' => $field,
            'route' => $route,
            'route_id' => $routeId !== null && $routeId !== '' ? (string) $routeId : null,
        ];
    }
}
