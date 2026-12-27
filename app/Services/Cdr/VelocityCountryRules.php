<?php

namespace App\Services\Cdr;

use App\Services\Tenant\ForwardingDestination;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Country-aware destination rules for velocity detection. */
final class VelocityCountryRules
{
    /** Common offshore, high-cost and satellite destinations. */
    public const WORLDWIDE = [
        '+1264', '+1268', '+1246', '+1284', '+1767', '+1473', '+1664', '+1649', '+1876',
        '+247', '+252', '+232', '+257', '+261', '+265', '+960', '+211', '+225', '+213',
        '+53', '+3708', '+870', '+871', '+878', '+881', '+882', '+883',
    ];

    public const PREMIUM = [
        'GB' => ['+44900'],
        'IE' => [
            '+3531512', '+3531513', '+3531514', '+3531515', '+3531516', '+3531517', '+3531518',
            '+3531520', '+3531530', '+3531540', '+3531550', '+3531560', '+3531570', '+3531580',
            '+3531590', '+3531598', '+3531599',
        ],
        'US' => ['+1900'],
        'CA' => ['+1900'],
        'FR' => ['+3389'],
        'DE' => ['+499001', '+499003', '+499005', '+499009'],
        'NL' => ['+31900', '+31906', '+31909'],
        'CUSTOM' => [],
    ];

    private const LEGACY_DEFAULT = ['0900', '+44900', '0044900'];

    /** @var array<string, object> */
    private array $tenants = [];

    /** @var array<string, string> */
    private array $phones = [];

    public function load(): bool
    {
        $this->tenants = [];
        $this->phones = [];
        try {
            if (! Schema::hasTable('cluster') || ! Schema::hasColumn('cluster', 'serving_country')) {
                return false;
            }
            $clusters = DB::table('cluster')->get();
            $enabled = false;
            foreach ($clusters as $c) {
                if (trim((string) ($c->serving_country ?? '')) !== '') {
                    $enabled = true;
                }
                $pkey = trim((string) ($c->pkey ?? ''));
                if ($pkey !== '') {
                    $this->tenants[$pkey] = $c;
                }
            }
            if (! $enabled) {
                $this->tenants = [];

                return false;
            }
            foreach ($clusters as $c) {
                $short = trim((string) ($c->shortuid ?? ''));
                if ($short !== '') {
                    $this->tenants[$short] = $c;
                }
            }
            if (Schema::hasTable('ipphone') && Schema::hasColumn('ipphone', 'shortuid')
                && Schema::hasColumn('ipphone', 'cluster')) {
                foreach (DB::table('ipphone')->get(['shortuid', 'cluster']) as $p) {
                    $this->phones[strtolower((string) $p->shortuid)] = (string) $p->cluster;
                }
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('velocity country rules unavailable; using legacy matching', ['error' => $e->getMessage()]);
            $this->tenants = [];
            $this->phones = [];

            return false;
        }
    }

    public function tenant(array $row): ?object
    {
        $recorded = trim((string) ($row['dst_tenant'] ?? ''));
        if ($recorded !== '' && isset($this->tenants[$recorded])) {
            return $this->enabled($this->tenants[$recorded]);
        }

        $account = trim((string) ($row['accountcode'] ?? ''));
        if ($account !== '' && isset($this->tenants[$account])) {
            return $this->enabled($this->tenants[$account]);
        }

        $context = trim((string) ($row['dcontext'] ?? ''));
        if ($context !== '' && isset($this->tenants[$context])) {
            return $this->enabled($this->tenants[$context]);
        }

        if (preg_match('/^(?:PJSIP|SIP)\/([^\/\-]+)-/i', (string) ($row['channel'] ?? ''), $m)) {
            $cluster = $this->phones[strtolower($m[1])] ?? '';
            if ($cluster !== '' && isset($this->tenants[$cluster])) {
                return $this->enabled($this->tenants[$cluster]);
            }
        }

        return null;
    }

    private function enabled(object $tenant): ?object
    {
        return trim((string) ($tenant->serving_country ?? '')) !== '' ? $tenant : null;
    }

    /** Convert a configured prefix, which may be shorter than a complete number. */
    public static function prefix(object $tenant, string $prefix): ?string
    {
        $prefix = trim($prefix);
        if (preg_match('/^\+[1-9][0-9]{0,14}$/D', $prefix)) {
            return $prefix;
        }
        if (! preg_match('/^[0-9]+$/D', $prefix)) {
            return null;
        }
        $cc = ltrim(trim((string) ($tenant->countrycode ?? '')), '+');
        if (! preg_match('/^[1-9][0-9]{0,2}$/D', $cc)) {
            return null;
        }

        $stored = (string) ($tenant->serving_country_prefixes ?? '');
        if (str_contains($stored, ':')) {
            [$idd, $national] = explode(':', $stored, 2);
        } else {
            $idd = $cc === '1' ? '011' : '00';
            $national = $cc === '1' ? '1' : '0';
        }

        if ($idd !== '' && str_starts_with($prefix, $idd)) {
            $out = '+'.substr($prefix, strlen($idd));
        } elseif ($national === '') {
            $out = '+'.$cc.$prefix;
        } elseif (str_starts_with($prefix, $national)) {
            $rest = substr($prefix, strlen($national));
            $out = '+'.$cc.$rest;
        } elseif ($cc === '1') {
            $out = '+1'.$prefix;
        } elseif (str_starts_with($prefix, $cc) && strlen($prefix) > strlen($cc)) {
            $out = '+'.$prefix;
        } else {
            return null;
        }

        return preg_match('/^\+[1-9][0-9]{0,14}$/D', $out) ? $out : null;
    }

    /**
     * @param  list<string|int>  $configured
     * @return array{normalized: list<string>, literal: list<string>}
     */
    public function rules(object $tenant, array $configured, bool $includeDefaults): array
    {
        $configured = array_map('strval', $configured);
        $country = strtoupper(trim((string) $tenant->serving_country));
        $normalized = [];
        $literal = [];

        $a = $configured;
        $b = self::LEGACY_DEFAULT;
        sort($a);
        sort($b);
        $isDefault = $a === $b;

        if ($includeDefaults) {
            $normalized = array_merge(self::WORLDWIDE, self::PREMIUM[$country] ?? []);
        }

        if (! ($includeDefaults && $isDefault)) {
            foreach ($configured as $p) {
                $n = self::prefix($tenant, $p);
                if ($n !== null) {
                    $normalized[] = $n;
                }
                $literal[] = $p;
            }
        }

        return [
            'normalized' => array_values(array_unique($normalized)),
            'literal' => array_values(array_unique($literal)),
        ];
    }

    public function fallback(object $tenant, string $dst): ?string
    {
        $derived = ForwardingDestination::derive($tenant, $dst);
        if ($derived !== null) {
            return $derived;
        }
        $area = (string) ($tenant->localarea ?? '');
        $plan = (string) ($tenant->localdplan ?? '');
        if (preg_match('/^[0-9]+$/D', $area) && preg_match('/^[0-9]+$/D', $dst)
            && ForwardingDestination::match($plan, $dst)) {
            $derived = ForwardingDestination::derive($tenant, $area.$dst);
            if ($derived !== null) {
                return $derived;
            }
            $stored = (string) ($tenant->serving_country_prefixes ?? '');
            $national = str_contains($stored, ':')
                ? explode(':', $stored, 2)[1]
                : ((string) $tenant->countrycode === '1' ? '1' : '0');
            if ($national !== '' && ! str_starts_with($area, $national)) {
                return ForwardingDestination::derive($tenant, $national.$area.$dst);
            }
        }

        return null;
    }

    public static function matches(string $value, array $prefixes): bool
    {
        if ($value === '') {
            return false;
        }
        foreach ($prefixes as $prefix) {
            $prefix = (string) $prefix;
            if ($prefix !== '' && str_starts_with($value, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
