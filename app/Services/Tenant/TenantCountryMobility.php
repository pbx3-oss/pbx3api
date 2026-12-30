<?php

namespace App\Services\Tenant;

use App\Services\Fleet\FleetPostureService;

/** Portable country settings for tenant exports, imports, and move preflight. */
final class TenantCountryMobility
{
    public const COLUMNS = [
        'serving_country', 'serving_country_config', 'serving_country_prefixes',
        'serving_country_transform', 'countrycode', 'emergency',
    ];

    public function __construct()
    {
        require_once resource_path('pbx3/serving-country.php');
    }

    public function open(): \PDO
    {
        if (config('database.connections.sqlite.database') === ':memory:') {
            return \Illuminate\Support\Facades\DB::connection()->getPdo();
        }
        $pdo = new \PDO('sqlite:'.config('database.connections.sqlite.database'));
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 30000');

        return $pdo;
    }

    public function fleet(): bool
    {
        return app(FleetPostureService::class)->isFleetNode();
    }

    public function ensureExportSchema(\PDO $source, \PDO $mini): void
    {
        $have = \Pbx3ServingCountry::columns($mini, 'cluster');
        $src = \Pbx3ServingCountry::columns($source, 'cluster');
        foreach (self::COLUMNS as $c) {
            if (in_array($c, $src, true) && ! in_array($c, $have, true)) {
                $mini->exec('ALTER TABLE cluster ADD COLUMN "'.$c.'" TEXT');
            }
        }
    }

    public function snapshot(\PDO $db, string $clusterId, bool $withHistory = true, ?bool $sourceFleet = null): ?array
    {
        $q = $db->prepare('SELECT * FROM cluster WHERE id=?');
        $q->execute([$clusterId]);
        $t = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (! $t || trim((string) ($t['serving_country'] ?? '')) === '') {
            return null;
        }
        $config = json_decode((string) ($t['serving_country_config'] ?? ''), true);
        $g = \Pbx3ServingCountry::hasTable($db, 'globals')
            ? ($db->query('SELECT * FROM globals LIMIT 1')->fetch(\PDO::FETCH_ASSOC) ?: []) : [];
        $fleet = $sourceFleet ?? $this->fleet();
        $override = trim((string) ($t['serving_country_transform'] ?? ''));
        $trunks = TenantCountryChange::trunksFor($db, $t, $fleet);

        // Prefer the primary trunk on the tenant's routes.
        $order = [];
        if ($fleet) {
            $order = ['Egress', 'EgressFailover'];
        } elseif (\Pbx3ServingCountry::hasTable($db, 'route')) {
            $aliases = TenantCountryChange::aliases($t);
            $routes = $db->query('SELECT * FROM route')->fetchAll(\PDO::FETCH_ASSOC);
            usort($routes, fn ($a, $b) => ((string) $b['pkey'] === 'MainOut') <=> ((string) $a['pkey'] === 'MainOut'));
            foreach (['path1', 'path2', 'path3', 'path4'] as $p) {
                foreach ($routes as $r) {
                    if (in_array((string) $r['cluster'], $aliases, true) && ! empty($r[$p])) {
                        $order[] = (string) $r[$p];
                    }
                }
            }
        }
        $rank = function (array $tr) use ($order): int {
            $i = array_search((string) $tr['pkey'], $order, true);

            return ($i === false ? 1000 : $i) + (strtoupper((string) ($tr['active'] ?? 'YES')) === 'YES' ? 0 : 2000);
        };
        usort($trunks, fn ($a, $b) => $rank($a) <=> $rank($b));

        $portable = [];
        $effective = $override !== '' ? $override : null;
        foreach ($trunks as $tr) {
            $transform = (string) ($tr['transform'] ?? '');
            $key = (string) $tr['pkey'];
            $applied = $transform;
            if ($override !== '' && ($fleet || TenantCountryChange::producesE164($transform))) {
                $applied = $override;
            }
            $portable[] = [
                'pkey' => $key,
                'transform' => $transform,
                'effective_transform' => $applied,
                'inbound_transform' => (string) ($tr['inbound_transform'] ?? ''),
                'cos_map' => (string) ($tr['cos_map'] ?? ''),
            ];
            if ($effective === null && $transform !== '' && TenantCountryChange::producesE164($transform)) {
                $effective = $transform;
            }
        }
        if ($effective === null && is_array($config) && ! empty($config['transform'])) {
            $effective = (string) $config['transform'];
        }

        $id = (string) (($t['shortuid'] ?? '') !== '' ? $t['shortuid'] : $t['pkey']);
        $out = [
            'version' => 1,
            'country' => (string) $t['serving_country'],
            'config' => is_array($config) ? $config : null,
            'prefixes' => $t['serving_country_prefixes'] ?? null,
            'dial_code' => \Pbx3ServingCountry::dialCode($t['countrycode'] ?? ''),
            'emergency' => $t['emergency'] ?? ($g['emergency'] ?? null),
            'tenant_transform' => $override !== '' ? $override : null,
            'outbound_transform' => $effective,
            'trunks' => $portable,
        ];
        if ($withHistory && \Pbx3ServingCountry::hasTable($db, 'serving_country_audit')) {
            $q = $db->prepare('SELECT created_at,actor,tenant,action,from_country,to_country,details FROM serving_country_audit WHERE tenant=? ORDER BY id');
            $q->execute([$id]);
            $out['history'] = $q->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $out;
    }

    /** Check whether this instance can receive a tenant with the given country. */
    public function check(\PDO $db, array $country, ?array $tenant = null): array
    {
        $errors = [];
        $warnings = [];
        $code = strtoupper(trim((string) ($country['country'] ?? '')));
        if (! in_array($code, array_merge(array_keys(\Pbx3ServingCountry::presets()), ['CUSTOM']), true)) {
            return ['ok' => false, 'errors' => ['Unsupported serving country: '.$code], 'warnings' => [], 'tenant_transform' => null];
        }
        $have = \Pbx3ServingCountry::columns($db, 'cluster');
        $missing = array_values(array_diff(self::COLUMNS, $have));
        if ($missing !== []) {
            return [
                'ok' => false,
                'errors' => ['Destination database cannot store the tenant country. Upgrade the destination instance.'],
                'warnings' => [],
                'tenant_transform' => null,
            ];
        }
        $state = \Pbx3ServingCountry::state($db);
        if ($state['state'] === 'pending') {
            $errors[] = 'Choose the destination instance serving country before importing this tenant.';
        }
        $config = $country['config'] ?? null;
        if (! is_array($config) || (string) ($config['country'] ?? '') !== $code) {
            $errors[] = 'The tenant serving country configuration is missing or invalid.';
        }

        $fleet = $this->fleet();
        $desired = trim((string) ($country['outbound_transform'] ?? ''));
        $override = trim((string) ($country['tenant_transform'] ?? ''));
        if ($desired === '' && is_array($config)) {
            $desired = trim((string) ($config['transform'] ?? ''));
        }

        $trunks = [];
        if (\Pbx3ServingCountry::hasTable($db, 'trunks')) {
            foreach ($db->query('SELECT * FROM trunks')->fetchAll(\PDO::FETCH_ASSOC) as $tr) {
                if (TenantCountryChange::intersite($tr) || strtoupper((string) ($tr['active'] ?? 'YES')) !== 'YES') {
                    continue;
                }
                if ($fleet && ! in_array((string) $tr['pkey'], ['Egress', 'EgressFailover'], true)) {
                    continue;
                }
                $trunks[] = $tr;
            }
        }

        $paths = [];
        foreach ((array) ($country['route_paths'] ?? []) as $p) {
            if (is_string($p) && $p !== '' && $p !== 'None') {
                $paths[] = $p;
            }
        }
        if (! $fleet && $paths !== []) {
            $matching = array_values(array_filter($trunks, fn ($tr) => in_array((string) $tr['pkey'], $paths, true)));
            if ($matching === []) {
                $errors[] = 'Destination has no active trunk matching the tenant routes ('.implode(', ', array_unique($paths)).').';
            }
            $trunks = $matching;
        } elseif (! $fleet) {
            // A tenant without routes can use an unowned trunk or one belonging to it.
            $aliases = $tenant !== null ? TenantCountryChange::aliases($tenant) : [];
            $trunks = array_values(array_filter($trunks, function ($tr) use ($aliases) {
                $owner = (string) ($tr['cluster'] ?? '');

                return $owner === '' || $owner === 'default' || in_array($owner, $aliases, true);
            }));
        }

        if ($trunks === [] && $errors === []) {
            $errors[] = "Destination has no active carrier trunk for {$code}.";
        }

        $usable = 0;
        $differs = false;
        foreach ($trunks as $tr) {
            $key = (string) $tr['pkey'];
            $transform = trim((string) ($tr['transform'] ?? ''));
            $e164 = TenantCountryChange::producesE164($transform);
            if ($fleet) {
                if ($key === 'Egress') {
                    if ($e164 || ($desired !== '' && TenantCountryChange::producesE164($desired))) {
                        $usable++;
                    }
                }
                if (! TenantCountryChange::same($transform, $desired)) {
                    $differs = true;
                }
            } elseif ($e164) {
                $usable++;
                if (! TenantCountryChange::same($transform, $desired)) {
                    $differs = true;
                }
            } else {
                // Solo carriers may require a national or carrier-specific format.
                // Accept a trunk that already serves another tenant in the same country,
                // or an instance whose default country is the same.
                if ($this->soloCarrierMatches($db, $tr, $code, $state)) {
                    $usable++;
                    $warnings[] = "Destination trunk {$key} sends a carrier-specific number format. Verify that this carrier supports {$code}.";
                }
            }
        }
        if ($trunks !== [] && $usable === 0) {
            $errors[] = "Destination carriers do not support serving country {$code}. Configure an active trunk that sends +E.164 or serves this country.";
        }

        $tenantTransform = $override !== '' ? $override : null;
        if ($differs && $desired !== '') {
            if (TenantCountryChange::producesE164($desired)) {
                $tenantTransform = $desired;
            } elseif ($fleet) {
                $errors[] = 'The tenant outbound transform does not produce +E.164 for fleet routing.';
            }
        }

        $sourceTransforms = [];
        foreach ((array) ($country['trunks'] ?? []) as $src) {
            if (! is_array($src)) {
                continue;
            }
            $eff = trim((string) ($src['effective_transform'] ?? $src['transform'] ?? ''));
            if ($eff !== '') {
                $sourceTransforms[implode(' ', TenantCountryChange::tokens($eff))] = true;
            }
            if (! $fleet) {
                foreach ($trunks as $tr) {
                    if ((string) $tr['pkey'] !== (string) ($src['pkey'] ?? '')) {
                        continue;
                    }
                    if (! TenantCountryChange::same($tr['inbound_transform'] ?? '', $src['inbound_transform'] ?? '')) {
                        $warnings[] = 'Inbound transform on destination trunk '.$tr['pkey'].' differs from the source trunk.';
                    }
                    if (trim((string) ($src['cos_map'] ?? '')) !== ''
                        && (string) ($tr['cos_map'] ?? '') !== (string) $src['cos_map']) {
                        $warnings[] = 'Check CoS mappings and service codes on destination trunk '.$tr['pkey'].'.';
                    }
                }
            }
        }
        if (count($sourceTransforms) > 1) {
            $warnings[] = 'The source tenant used different outbound transforms on different trunks. Check the destination trunks after moving.';
        }

        return [
            'ok' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'tenant_transform' => $tenantTransform,
        ];
    }

    private function soloCarrierMatches(\PDO $db, array $trunk, string $code, array $state): bool
    {
        $key = (string) $trunk['pkey'];
        $used = false;
        $same = false;
        if (\Pbx3ServingCountry::hasTable($db, 'route')) {
            $tenants = $db->query('SELECT * FROM cluster')->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($db->query('SELECT * FROM route')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $paths = array_map(fn ($p) => (string) ($r[$p] ?? ''), ['path1', 'path2', 'path3', 'path4']);
                if (! in_array($key, $paths, true)) {
                    continue;
                }
                foreach ($tenants as $t) {
                    if (in_array((string) $r['cluster'], TenantCountryChange::aliases($t), true)) {
                        $used = true;
                        if ((string) ($t['serving_country'] ?? '') === $code) {
                            $same = true;
                        }
                    }
                }
            }
        }
        if ($used) {
            return $same;
        }

        return ($state['country'] ?? null) === $code;
    }

    /** @return list<string> */
    public function routePaths(\PDO $db, array $tenant): array
    {
        if (! \Pbx3ServingCountry::hasTable($db, 'route')) {
            return [];
        }
        $aliases = TenantCountryChange::aliases($tenant);
        $paths = [];
        foreach ($db->query('SELECT * FROM route')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (! in_array((string) $r['cluster'], $aliases, true)
                || strtoupper((string) ($r['active'] ?? 'YES')) !== 'YES') {
                continue;
            }
            foreach (['path1', 'path2', 'path3', 'path4'] as $p) {
                $v = (string) ($r[$p] ?? '');
                if ($v !== '' && $v !== 'None') {
                    $paths[] = $v;
                }
            }
        }

        // Intersite routes are not carrier routes.
        if (\Pbx3ServingCountry::hasTable($db, 'trunks')) {
            foreach ($db->query('SELECT * FROM trunks')->fetchAll(\PDO::FETCH_ASSOC) as $tr) {
                if (TenantCountryChange::intersite($tr)) {
                    $paths = array_values(array_filter($paths, fn ($p) => $p !== (string) $tr['pkey']));
                }
            }
        }
        $paths = array_values(array_filter($paths, fn ($p) => ! str_starts_with($p, 'SbcSiteOut') && $p !== 'SiteRing'));

        return array_values(array_unique($paths));
    }

    /** Read the exported database itself, which is authoritative for the tenant row. */
    public function fromExport(\PDO $mini, array $manifest): ?array
    {
        if (! \Pbx3ServingCountry::hasTable($mini, 'cluster')) {
            return null;
        }
        $t = $mini->query('SELECT * FROM cluster LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        if (! $t) {
            return null;
        }
        $code = trim((string) ($t['serving_country'] ?? ''));
        $meta = $manifest['serving_country'] ?? null;
        if ($code === '') {
            if (is_array($meta) && ! empty($meta['country'])) {
                throw new \RuntimeException('Export serving country does not match the tenant database.');
            }

            return null;
        }
        $config = json_decode((string) ($t['serving_country_config'] ?? ''), true);
        $data = is_array($meta) ? $meta : [];
        if ($data !== [] && (string) ($data['country'] ?? '') !== $code) {
            throw new \RuntimeException('Export serving country does not match the tenant database.');
        }
        $data['country'] = $code;
        $data['config'] = is_array($config) ? $config : null;
        $data['prefixes'] = $t['serving_country_prefixes'] ?? null;
        $data['tenant_transform'] = $t['serving_country_transform'] ?? null;
        if (! empty($data['tenant_transform'])) {
            $data['outbound_transform'] = $data['tenant_transform'];
        } elseif (empty($data['outbound_transform'])) {
            $data['outbound_transform'] = is_array($config) ? ($config['transform'] ?? '') : '';
        }
        $data['emergency'] = $t['emergency'] ?? ($data['emergency'] ?? null);
        $data['route_paths'] = $this->routePaths($mini, $t);
        $data['_tenant'] = $t;

        return $data;
    }

    public function finishImport(\PDO $db, array $country, array $check, ?string $source): void
    {
        $t = $country['_tenant'];
        $id = (string) (($t['shortuid'] ?? '') !== '' ? $t['shortuid'] : $t['pkey']);
        $q = $db->prepare('UPDATE cluster SET serving_country_transform=?, emergency=? WHERE id=?');
        $q->execute([$check['tenant_transform'], $country['emergency'], $t['id']]);

        if (! empty($country['history']) && is_array($country['history'])) {
            $db->exec(\Pbx3ServingCountry::auditSchema());
            $exists = $db->prepare('SELECT 1 FROM serving_country_audit WHERE tenant=? AND created_at=? AND actor=? AND action=? AND details=?');
            $insert = $db->prepare('INSERT INTO serving_country_audit(created_at,actor,tenant,action,from_country,to_country,details) VALUES (?,?,?,?,?,?,?)');
            foreach ($country['history'] as $h) {
                if (! is_array($h)) {
                    continue;
                }
                $valid = true;
                foreach (['created_at', 'actor', 'action', 'details'] as $k) {
                    if (! isset($h[$k]) || ! is_string($h[$k])) {
                        $valid = false;
                    }
                }
                foreach (['from_country', 'to_country'] as $k) {
                    if (isset($h[$k]) && ! is_string($h[$k])) {
                        $valid = false;
                    }
                }
                if (! $valid) {
                    continue;
                }
                $exists->execute([$id, $h['created_at'], $h['actor'], $h['action'], $h['details']]);
                $found = $exists->fetchColumn();
                $exists->closeCursor();
                if (! $found) {
                    $insert->execute([$h['created_at'], $h['actor'], $id, $h['action'], $h['from_country'] ?? null, $h['to_country'] ?? null, $h['details']]);
                }
            }
        }
        \Pbx3ServingCountry::record($db, 'import', $id, 'import', null, (string) $country['country'], [
            'source_instance_id' => $source,
            'outbound_transform' => $check['tenant_transform'],
            'warnings' => $check['warnings'],
        ]);
    }
}
