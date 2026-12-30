<?php

namespace App\Services\Tenant;

use App\Services\Fleet\FleetPostureService;
use App\Support\EmergencyNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Preview and apply a tenant's serving-country change. */
final class TenantCountryChange
{
    public function __construct()
    {
        require_once resource_path('pbx3/serving-country.php');
    }

    public static function available(): bool
    {
        foreach (['serving_country', 'serving_country_config', 'serving_country_prefixes', 'serving_country_transform'] as $c) {
            if (! Schema::hasColumn('cluster', $c)) {
                return false;
            }
        }

        return Schema::hasColumn('globals', 'serving_country_state');
    }

    public static function tokens($value): array
    {
        return preg_split('/\s+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function same($a, $b): bool
    {
        return self::tokens($a) === self::tokens($b);
    }

    public static function aliases(object|array $tenant): array
    {
        $t = (array) $tenant;

        return array_values(array_unique(array_filter([
            (string) ($t['shortuid'] ?? ''),
            (string) ($t['pkey'] ?? ''),
        ], fn ($v) => $v !== '')));
    }

    public static function intersite(array $trunk): bool
    {
        $key = (string) ($trunk['pkey'] ?? '');
        $peer = (string) (($trunk['peername'] ?? '') ?: ($trunk['description'] ?? ''));

        return in_array((string) ($trunk['technology'] ?? ''), ['SailToSail', 'InterSARK'], true)
            || str_starts_with($key, 'SbcSiteOut') || $key === 'SiteRing'
            || str_starts_with($peer, 'SbcSiteOut') || $peer === 'SiteRing';
    }

    public static function producesE164($transform): bool
    {
        foreach (self::tokens($transform) as $pair) {
            $parts = explode(':', $pair, 2);
            if (isset($parts[1]) && str_starts_with($parts[1], '+')) {
                return true;
            }
        }

        return false;
    }

    /** Trunks used by a tenant, with whether other tenants also use them. */
    public static function trunksFor(\PDO $db, array $tenant, bool $fleet): array
    {
        if (! \Pbx3ServingCountry::hasTable($db, 'trunks')) {
            return [];
        }
        $aliases = self::aliases($tenant);
        $routes = \Pbx3ServingCountry::hasTable($db, 'route')
            ? $db->query('SELECT * FROM route')->fetchAll(\PDO::FETCH_ASSOC) : [];
        $tenants = $db->query('SELECT * FROM cluster')->fetchAll(\PDO::FETCH_ASSOC);
        $inbound = \Pbx3ServingCountry::hasTable($db, 'inroutes')
            ? $db->query('SELECT * FROM inroutes')->fetchAll(\PDO::FETCH_ASSOC) : [];
        $mine = [];
        $others = [];
        foreach ($routes as $r) {
            foreach (['path1', 'path2', 'path3', 'path4'] as $p) {
                $path = (string) ($r[$p] ?? '');
                if ($path === '' || $path === 'None') {
                    continue;
                }
                if (in_array((string) $r['cluster'], $aliases, true)) {
                    $mine[$path] = true;
                } else {
                    $others[$path] = true;
                }
            }
        }
        $out = [];
        foreach ($db->query('SELECT rowid AS _rowid, * FROM trunks')->fetchAll(\PDO::FETCH_ASSOC) as $t) {
            if (self::intersite($t)) {
                continue;
            }
            $key = (string) $t['pkey'];
            $owner = (string) ($t['cluster'] ?? '');
            $egress = $fleet && in_array($key, ['Egress', 'EgressFailover'], true);
            if ($fleet) {
                if (! $egress) {
                    continue;
                }
            } elseif (! isset($mine[$key]) && ! in_array($owner, $aliases, true)) {
                continue;
            }
            $shared = isset($others[$key]);
            if ($egress && count($tenants) > 1) {
                $shared = true;
            }
            if (! $egress && $owner !== '' && ! in_array($owner, $aliases, true)) {
                $shared = true;
            }
            foreach ($inbound as $in) {
                if ((string) ($in['trunkname'] ?? '') === $key
                    && ! in_array((string) ($in['cluster'] ?? ''), $aliases, true)) {
                    $shared = true;
                }
            }
            $t['_shared'] = $shared;
            $out[] = $t;
        }

        return $out;
    }

    private function rows(string $table, array $aliases): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'cluster')) {
            return [];
        }

        return DB::table($table)->whereIn('cluster', $aliases)->selectRaw('rowid AS _rowid, *')->get()
            ->map(fn ($r) => (array) $r)->all();
    }

    private function add(array &$changes, string $id, string $category, string $label, string $table, $rowid, array $before, array $after, bool $customized, string $note = ''): void
    {
        $displayField = array_key_first($after);
        $b = $before[$displayField] ?? null;
        $a = $after[$displayField] ?? null;
        if ($table === 'cos' && isset($after['active']) && $displayField === 'active') {
            $b = strtoupper((string) $b) === 'YES' ? 'Active' : 'Inactive';
            $a = strtoupper((string) $a) === 'YES' ? 'Active' : 'Inactive';
        }
        $equal = true;
        foreach ($after as $k => $v) {
            if ((string) ($before[$k] ?? '') !== (string) ($v ?? '')) {
                $equal = false;
            }
        }
        if ($equal) {
            return;
        }
        $changes[] = [
            'id' => $id,
            'category' => $category,
            'label' => $label,
            'before' => $b,
            'after' => $a,
            'customized' => $customized,
            'default_apply' => ! $customized,
            'note' => $note,
            '_table' => $table,
            '_rowid' => $rowid,
            '_values' => $after,
        ];
    }

    private function oldConfig(array $t): ?array
    {
        $c = json_decode((string) ($t['serving_country_config'] ?? ''), true);
        if (is_array($c) && isset($c['dialplan'], $c['transform'], $c['emergency'])) {
            return $c;
        }
        $code = \Pbx3ServingCountry::inferCountry($t['countrycode'] ?? '');

        return $code !== null ? \Pbx3ServingCountry::presets()[$code] : null;
    }

    public function plan(string $tenantId, array $new): array
    {
        if (! self::available()) {
            throw new \DomainException('Upgrade the instance database before changing a tenant country.');
        }
        $pdo = DB::connection()->getPdo();
        $state = app(ServingCountry::class)->state();
        if ($state['state'] === 'pending') {
            throw new \DomainException('Choose the instance serving country before changing a tenant country.');
        }
        $row = DB::table('cluster')->where('id', $tenantId)->selectRaw('rowid AS _rowid, *')->first();
        if ($row === null) {
            throw new \DomainException('Tenant not found.');
        }
        $t = (array) $row;
        $aliases = self::aliases($t);
        $legacy = trim((string) ($t['serving_country'] ?? '')) === '';
        $old = $this->oldConfig($t);
        if (! $legacy && (string) $t['serving_country'] === $new['country']) {
            $different = false;
            if ($new['country'] === 'CUSTOM' && $old !== null) {
                foreach (['name', 'dial_code', 'national_prefix', 'international_prefix'] as $k) {
                    if ((string) ($old[$k] ?? '') !== (string) ($new[$k] ?? '')) {
                        $different = true;
                    }
                }
            }
            if (! $different) {
                throw new \InvalidArgumentException('Choose a different serving country.');
            }
        }

        $fleet = app(FleetPostureService::class)->isFleetNode();
        $g = (array) DB::table('globals')->selectRaw('rowid AS _rowid, *')->first();
        $changes = [];
        $warnings = [];
        $initial = $legacy && \Pbx3ServingCountry::dialCode($t['countrycode'] ?? '') === (string) $new['dial_code'];

        // Legacy tenants on a shared dial code may already use the selected country's defaults.
        if ($old === null && $initial) {
            $old = $new;
        }

        $oldDial = $old['dialplan'] ?? '';
        $oldPatterns = self::tokens($oldDial);
        $oldEmergency = EmergencyNumbers::split($t['emergency'] ?? ($g['emergency'] ?? ''));
        $newEmergency = EmergencyNumbers::split($new['emergency']);

        foreach ($this->rows('route', $aliases) as $r) {
            $tokens = self::tokens($r['dialplan'] ?? '');
            $name = (string) (($r['cname'] ?? '') ?: $r['pkey']);
            $proposed = $tokens;
            $customized = false;

            $emergencyRoute = $tokens !== [] && array_diff($tokens, $oldEmergency) === [];
            if ($emergencyRoute) {
                $proposed = array_values(array_filter($tokens, fn ($n) => in_array($n, $newEmergency, true)));
                // Keep the route usable by replacing a dedicated emergency route with the new list.
                if ($proposed === [] || count($proposed) !== count($tokens)) {
                    $proposed = $newEmergency;
                }
                $customized = ! self::same($r['dialplan'] ?? '', $old['emergency'] ?? '');
            } elseif ($old !== null && self::same($r['dialplan'] ?? '', $oldDial)) {
                $proposed = self::tokens($new['dialplan']);
            } else {
                $hasOld = array_intersect($tokens, $oldPatterns) !== [];
                if ($hasOld) {
                    $proposed = [];
                    $inserted = false;
                    foreach ($tokens as $token) {
                        if (in_array($token, $oldPatterns, true)) {
                            if (! $inserted) {
                                foreach (self::tokens($new['dialplan']) as $n) {
                                    $proposed[] = $n;
                                }
                                $inserted = true;
                            }
                            continue;
                        }
                        $proposed[] = $token;
                    }
                    $proposed = array_values(array_unique(array_map('strval', $proposed)));
                    $customized = true;
                } elseif ((string) $r['pkey'] === 'MainOut') {
                    $proposed = self::tokens($new['dialplan']);
                    $customized = true;
                } else {
                    continue;
                }
            }
            $this->add(
                $changes,
                'route:'.$r['_rowid'],
                'routes',
                'Outbound route '.$name,
                'route',
                $r['_rowid'],
                ['dialplan' => $r['dialplan'] ?? null],
                ['dialplan' => implode(' ', $proposed)],
                $customized
            );
        }

        $trunks = self::trunksFor($pdo, $t, $fleet);
        $sharedNames = [];
        $sharedCustom = false;
        $sharedValues = [];
        $hasShared = false;
        foreach ($trunks as $tr) {
            if ($tr['_shared']) {
                $hasShared = true;
            }
        }
        $usesTenantTransform = $hasShared || trim((string) ($t['serving_country_transform'] ?? '')) !== '';
        foreach ($trunks as $tr) {
            $key = (string) $tr['pkey'];
            $current = (string) ($tr['transform'] ?? '');
            $isDefault = ($old !== null && self::same($current, $old['transform']))
                || ($old !== null && ($old['country'] ?? '') === 'GB' && self::same($current, '0:+44 00:+'));
            if ($tr['_shared']) {
                $sharedNames[] = $key;
                $sharedValues[] = $key.': '.($current !== '' ? $current : '(empty)');
                if (! $isDefault && ! self::same($current, $new['transform'])) {
                    $sharedCustom = true;
                }
            } elseif ($usesTenantTransform && ($fleet || self::producesE164($current))) {
                // The tenant transform also applies to this trunk.
                if (! $isDefault && ! self::same($current, $new['transform'])) {
                    $sharedCustom = true;
                }
            } else {
                $this->add(
                    $changes,
                    'trunk:'.$tr['_rowid'].':transform',
                    'transforms',
                    'Outbound transform on trunk '.$key,
                    'trunks',
                    $tr['_rowid'],
                    ['transform' => $tr['transform'] ?? null],
                    ['transform' => $new['transform']],
                    ! $isDefault,
                    $current === '' ? 'This trunk currently sends numbers without conversion.' : ''
                );
            }

            if (! $fleet && array_key_exists('inbound_transform', $tr)) {
                $in = trim((string) ($tr['inbound_transform'] ?? ''));
                if ($in !== '') {
                    if ($tr['_shared']) {
                        $warnings[] = 'Shared trunk '.$key.' keeps its inbound transform. Ask the carrier to send +E.164, or use separate trunks for each country.';
                    } else {
                        $this->add(
                            $changes,
                            'trunk:'.$tr['_rowid'].':inbound',
                            'transforms',
                            'Inbound transform on trunk '.$key,
                            'trunks',
                            $tr['_rowid'],
                            ['inbound_transform' => $tr['inbound_transform']],
                            ['inbound_transform' => $new['inbound_transform']],
                            $old === null || ! self::same($in, $old['inbound_transform'] ?? ''),
                            'The carrier determines the format of inbound numbers. Change this only if the carrier sends the new format.'
                        );
                    }
                }
            }
        }

        $override = trim((string) ($t['serving_country_transform'] ?? ''));
        if ($sharedNames !== [] || $override !== '') {
            $allSharedMatch = true;
            foreach ($trunks as $tr) {
                if (($tr['_shared'] || $fleet || self::producesE164($tr['transform'] ?? ''))
                    && ! self::same($tr['transform'] ?? '', $new['transform'])) {
                    $allSharedMatch = false;
                }
            }
            $proposedOverride = $allSharedMatch ? null : $new['transform'];
            $custom = $override !== ''
                ? ($old === null || ! self::same($override, $old['transform']))
                : $sharedCustom;
            $note = $sharedNames !== []
                ? 'Applies only to this tenant. Shared trunks keep their settings for other tenants ('.implode('; ', $sharedValues).').'
                : 'Applies only to this tenant.';
            $this->add(
                $changes,
                'tenant:transform',
                'transforms',
                'Tenant outbound transform',
                'cluster',
                $t['_rowid'],
                ['serving_country_transform' => $t['serving_country_transform'] ?? null],
                ['serving_country_transform' => $proposedOverride],
                $custom,
                $note
            );
        }

        $this->cosChanges($changes, $t, $aliases, $old, $new, $warnings);

        $currentEmergency = $t['emergency'] ?? ($g['emergency'] ?? null);
        $emergencyCustom = $old === null || ! self::same(
            implode(' ', EmergencyNumbers::split($currentEmergency)),
            implode(' ', EmergencyNumbers::split($old['emergency'] ?? ''))
        );
        $this->add(
            $changes,
            'tenant:emergency',
            'emergency',
            'Emergency numbers',
            'cluster',
            $t['_rowid'],
            ['emergency' => $currentEmergency],
            ['emergency' => $new['emergency']],
            $emergencyCustom
        );

        // Preserve the meaning of forwarding destinations saved in the previous country's format.
        $previous = (object) $t;
        if ($legacy) {
            $previous->serving_country = $old['country'] ?? '';
            if ($old !== null) {
                $previous->serving_country_prefixes = \Pbx3ServingCountry::prefixes($old);
            }
        }
        if ((string) $previous->serving_country !== '') {
            $fields = [
                'ipphone' => ['cellphone'],
                'queue' => ['members', 'outcome', 'divert'],
                'ivrmenu' => array_merge(['timeout'], array_map(fn ($i) => 'option'.$i, range(0, 11))),
                'inroutes' => ['openroute', 'closeroute', 'entry_dest'],
                'route_profile_line' => ['destination'],
            ];
            $internal = [];
            foreach (['ipphone', 'queue', 'ivrmenu', 'greeting', 'meetme'] as $table) {
                foreach ($this->rows($table, $aliases) as $r) {
                    $internal[] = (string) ($r['pkey'] ?? '');
                }
            }
            foreach ($fields as $table => $cols) {
                foreach ($this->rows($table, $aliases) as $r) {
                    foreach ($cols as $col) {
                        $value = (string) ($r[$col] ?? '');
                        if ($value === '' || strcasecmp($value, 'None') === 0) {
                            continue;
                        }
                        $parts = preg_split('/(\s+)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
                        $changed = false;
                        foreach ($parts as $i => $part) {
                            if ($part === '' || preg_match('/^\s+$/', $part) || $part[0] === '+'
                                || ! preg_match('/^[0-9]+$/D', $part) || in_array($part, $internal, true)) {
                                continue;
                            }
                            $derived = ForwardingDestination::derive($previous, $part);
                            if ($derived !== null) {
                                $parts[$i] = $derived;
                                $changed = true;
                            }
                        }
                        if ($changed) {
                            $this->add(
                                $changes,
                                'forward:'.$table.':'.$r['_rowid'].':'.$col,
                                'forwarding',
                                ucfirst(str_replace('_', ' ', $table)).' '.(string) ($r['pkey'] ?? $r['shortuid'] ?? '').' — '.$col,
                                $table,
                                $r['_rowid'],
                                [$col => $value],
                                [$col => implode('', $parts)],
                                false,
                                'Saves the destination in +E.164 using the previous country, so it continues to reach the same number.'
                            );
                        }
                    }
                }
            }
        }

        // Defaults for future tenants are optional and only offered for the default tenant.
        $tenantCount = DB::table('cluster')->count();
        if ($state['state'] === 'selected' && ((string) $t['pkey'] === 'default' || $tenantCount === 1)) {
            $instance = $state['config'];
            $this->add(
                $changes,
                'instance:country',
                'instance',
                'Instance default country for new tenants',
                'globals',
                $g['_rowid'],
                ['serving_country' => $state['country'], 'serving_country_config' => $g['serving_country_config'] ?? null],
                ['serving_country' => $new['country'], 'serving_country_config' => \Pbx3ServingCountry::json($new)],
                true,
                'Changes the country assigned to new tenants. Other existing tenants keep their countries.'
            );
            foreach ([
                'default_outbound_dialplan' => ['dialplan', 'Default outbound patterns for new tenants'],
                'emergency' => ['emergency', 'Instance emergency numbers'],
            ] as $col => [$key, $label]) {
                if (array_key_exists($col, $g)) {
                    $this->add(
                        $changes,
                        'instance:'.$col,
                        'instance',
                        $label,
                        'globals',
                        $g['_rowid'],
                        [$col => $g[$col]],
                        [$col => $new[$key]],
                        true
                    );
                }
            }
        }

        if ($initial) {
            foreach ($changes as &$c) {
                $c['default_apply'] = false;
                $c['note'] = trim('Assigning this country preserves existing settings unless you select this change. '.$c['note']);
            }
            unset($c);
        }

        $tenantObj = (object) array_merge($t, ['serving_country' => $new['country']]);
        foreach (EmergencyNumbers::collisions($tenantObj, $newEmergency) as $w) {
            $warnings[] = $w['message'];
        }
        if (trim((string) ($t['localarea'] ?? '')) !== '' || trim((string) ($t['localdplan'] ?? '')) !== '') {
            $warnings[] = 'Local dialing settings are preserved. Check the local area code and local dialplan for the new country.';
        }
        if (trim((string) ($t['clusterclid'] ?? '')) !== '') {
            $warnings[] = 'The tenant caller ID is preserved. Check that it is suitable for callbacks in the new country.';
        }
        $warnings[] = 'Forwarding numbers saved from a phone may still use the previous national format. Check phone-saved forwarding after changing the country.';
        if ($fleet) {
            $warnings[] = 'On the fleet, synchronize this tenant\'s country after saving so the SBC routes emergency calls to the new country. Commit the configuration after synchronizing.';
        }

        $token = hash('sha256', \Pbx3ServingCountry::json([
            'tenant' => $t['id'],
            'from' => $t['serving_country'] ?? null,
            'from_config' => $t['serving_country_config'] ?? null,
            'countrycode' => $t['countrycode'] ?? null,
            'emergency' => $t['emergency'] ?? null,
            'instance' => $state,
            'to' => $new,
            'changes' => $changes,
        ]));

        return [
            'tenant' => (string) ($t['shortuid'] ?: $t['pkey']),
            'from' => $legacy ? null : (string) $t['serving_country'],
            'from_config' => $legacy ? null : $old,
            'to' => $new['country'],
            'config' => $new,
            'initial_assignment' => $initial,
            'changes' => $changes,
            'warnings' => array_values(array_unique($warnings)),
            'preview_token' => $token,
        ];
    }

    private function cosChanges(array &$changes, array $t, array $aliases, ?array $old, array $new, array &$warnings): void
    {
        $seed = app(SeedCosHighRiskOnTenantCreate::class);
        $uk = $seed->loadDialplanSections('uk');
        $other = $seed->loadDialplanSections('us');
        $rules = $this->rows('cos', $aliases);
        $byKey = [];
        foreach ($rules as $r) {
            $byKey[(string) $r['pkey']] = $r;
            if (in_array('INTL', self::tokens($r['dialplan'] ?? ''), true)) {
                $warnings[] = 'Class of Service rule '.((string) (($r['cname'] ?? '') ?: $r['pkey']))
                    .' blocks international calls. It will block numbers outside +'.$new['dial_code'].'.';
            }
        }
        $toUk = $new['country'] === 'GB';
        $targetOffshore = $toUk ? ($uk['OFFSHORE'] ?? '') : ($other['OFFSHORE'] ?? '');
        if (isset($byKey['HR_OFFSHORE']) && $targetOffshore !== '') {
            $r = $byKey['HR_OFFSHORE'];
            $known = self::same($r['dialplan'] ?? '', $uk['OFFSHORE'] ?? '')
                || self::same($r['dialplan'] ?? '', $other['OFFSHORE'] ?? '');
            $this->add(
                $changes,
                'cos:'.$r['_rowid'],
                'cos',
                'Class of Service '.((string) (($r['cname'] ?? '') ?: $r['pkey'])),
                'cos',
                $r['_rowid'],
                ['dialplan' => $r['dialplan'] ?? null],
                ['dialplan' => $targetOffshore],
                ! $known
            );
        }

        $personal = $uk['PERSONAL'] ?? '';
        if (isset($byKey['HR_UK070'])) {
            $r = $byKey['HR_UK070'];
            $active = strtoupper((string) ($r['active'] ?? 'YES')) !== 'NO';
            if ($toUk !== $active) {
                $custom = ! self::same($r['dialplan'] ?? '', $personal);
                // Reactivate only a rule that a previous country change disabled.
                if ($toUk && (string) ($r['z_updater'] ?? '') !== 'serving-country') {
                    $custom = true;
                }
                $values = ['active' => $toUk ? 'YES' : 'NO'];
                $before = ['active' => $r['active'] ?? 'YES'];
                if (array_key_exists('z_updater', $r)) {
                    $values['z_updater'] = 'serving-country';
                    $before['z_updater'] = $r['z_updater'];
                }
                $this->add(
                    $changes,
                    'cos:'.$r['_rowid'],
                    'cos',
                    'Class of Service '.((string) (($r['cname'] ?? '') ?: $r['pkey'])),
                    'cos',
                    $r['_rowid'],
                    $before,
                    $values,
                    $custom
                );
            }
        } elseif ($toUk && $personal !== '' && isset($byKey['HR_OFFSHORE'])) {
            $changes[] = [
                'id' => 'cos:create:HR_UK070',
                'category' => 'cos',
                'label' => 'Class of Service High risk — UK personal 070/076',
                'before' => null,
                'after' => $personal,
                'customized' => false,
                'default_apply' => true,
                'note' => 'Adds the UK high-risk rule because this tenant already has high-risk Class of Service rules.',
                '_table' => 'cos_create',
                '_rowid' => null,
                '_values' => ['dialplan' => $personal],
            ];
        }
    }

    public static function publicPlan(array $plan): array
    {
        foreach ($plan['changes'] as &$c) {
            foreach (array_keys($c) as $k) {
                if (str_starts_with($k, '_')) {
                    unset($c[$k]);
                }
            }
        }
        unset($c);

        return $plan;
    }

    public function apply(string $tenantId, array $new, string $token, array $accept, string $actor): array
    {
        return DB::transaction(function () use ($tenantId, $new, $token, $accept, $actor) {
            // Acquire the SQLite write lock before reading the current configuration.
            DB::table('globals')->update(['mycommit' => DB::raw('mycommit')]);
            $plan = $this->plan($tenantId, $new);
            if ($token === '' || ! hash_equals($plan['preview_token'], $token)) {
                throw new \DomainException('The configuration changed after the preview. Preview the country change again.');
            }
            $known = array_column($plan['changes'], 'id');
            foreach ($accept as $id) {
                if (! is_string($id) || ! in_array($id, $known, true)) {
                    throw new \InvalidArgumentException('The selected changes do not match the preview.');
                }
            }
            $pdo = DB::connection()->getPdo();
            $t = (array) DB::table('cluster')->where('id', $tenantId)->first();
            $g = (array) DB::table('globals')->first();
            $base = [
                'countrycode' => (int) $new['dial_code'],
                'serving_country' => $new['country'],
                'serving_country_config' => \Pbx3ServingCountry::json($new),
                'serving_country_prefixes' => \Pbx3ServingCountry::prefixes($new),
            ];
            if ($plan['from'] === null) {
                $base['emergency'] = \Pbx3ServingCountry::upgradedEmergency($t, $g);
            }
            $cols = Schema::getColumnListing('cluster');
            if (in_array('z_updated', $cols, true)) {
                $base['z_updated'] = gmdate('Y-m-d H:i:s');
            }
            if (in_array('z_updater', $cols, true)) {
                $base['z_updater'] = $actor;
            }
            DB::table('cluster')->where('id', $tenantId)->update($base);

            $applied = [];
            $preserved = [];
            foreach ($plan['changes'] as $c) {
                $entry = [
                    'category' => $c['category'],
                    'label' => $c['label'],
                    'before' => $c['before'],
                    'after' => $c['after'],
                ];
                if (! in_array($c['id'], $accept, true)) {
                    $preserved[] = $entry;
                    continue;
                }
                if ($c['_table'] === 'cos_create') {
                    $this->createCos($t, $c['_values']['dialplan']);
                } else {
                    DB::table($c['_table'])->whereRaw('rowid = ?', [$c['_rowid']])->update($c['_values']);
                }
                $applied[] = $entry;
            }

            \Pbx3ServingCountry::record(
                $pdo,
                $actor,
                $plan['tenant'],
                $plan['from'] === null ? 'assign' : 'change',
                $plan['from'],
                $new['country'],
                [
                    'from_name' => $plan['from_config']['name'] ?? null,
                    'to_name' => $new['name'],
                    'applied' => $applied,
                    'preserved' => $preserved,
                ]
            );
            \Pbx3ServingCountry::completeUpgrade($pdo, $actor);
            DB::table('globals')->update(['mycommit' => 'YES']);
            Log::info('Tenant serving country changed', [
                'tenant' => $plan['tenant'],
                'actor' => $actor,
                'from' => $plan['from'],
                'to' => $new['country'],
            ]);

            return [
                'ok' => true,
                'tenant' => $plan['tenant'],
                'serving_country' => $new['country'],
                'applied' => count($applied),
                'preserved' => count($preserved),
            ];
        });
    }

    private function createCos(array $t, string $dialplan): void
    {
        $cluster = (string) (($t['shortuid'] ?? '') !== '' ? $t['shortuid'] : $t['pkey']);
        $id = bin2hex(random_bytes(13));
        $row = [
            'id' => $id,
            'shortuid' => substr($id, 0, 12),
            'pkey' => 'HR_UK070',
            'cluster' => $cluster,
            'cname' => 'High risk — UK personal 070/076',
            'description' => 'Bars UK personal numbering (070) and pagers (076). Not ordinary mobiles 071–075 / 077–079.',
            'dialplan' => $dialplan,
            'active' => 'YES',
            'defaultopen' => 'YES',
            'defaultclosed' => 'YES',
            'orideopen' => 'YES',
            'orideclosed' => 'YES',
            'z_updater' => 'serving-country',
        ];
        DB::table('cos')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('cos'))));
        if (! Schema::hasTable('cos_profile')) {
            return;
        }
        $profile = DB::table('cos_profile')->whereIn('cluster', self::aliases($t))
            ->whereRaw("upper(trim(is_default)) = 'YES'")->first();
        if ($profile === null) {
            return;
        }
        foreach (['cos_profile_open', 'cos_profile_closed'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->insert([
                    'id' => bin2hex(random_bytes(13)),
                    'cluster' => $profile->cluster,
                    'active' => 'YES',
                    'profile_pkey' => $profile->pkey,
                    'cos_pkey' => 'HR_UK070',
                ]);
            }
        }
    }

    public static function history(?string $tenant = null, int $limit = 50): array
    {
        if (! Schema::hasTable('serving_country_audit')) {
            return [];
        }
        $q = DB::table('serving_country_audit')->orderByDesc('id')->limit($limit);
        if ($tenant !== null) {
            $q->where('tenant', $tenant);
        }

        return $q->get()->map(function ($r) {
            return [
                'id' => (int) $r->id,
                'created_at' => $r->created_at,
                'actor' => $r->actor,
                'tenant' => $r->tenant,
                'action' => $r->action,
                'from_country' => $r->from_country,
                'to_country' => $r->to_country,
                'details' => json_decode((string) $r->details, true) ?: [],
            ];
        })->all();
    }
}
