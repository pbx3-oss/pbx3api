<?php

namespace App\Services\Tenant;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ServingCountry
{
    public function __construct()
    {
        require_once resource_path('pbx3/serving-country.php');
    }

    public function state(): array
    {
        try {
            if (! Schema::hasTable('globals') || ! Schema::hasColumn('globals', 'serving_country_state')) {
                return ['state' => 'legacy', 'country' => null, 'config' => null];
            }
        } catch (\Throwable $e) {
            return ['state' => 'legacy', 'country' => null, 'config' => null];
        }
        $g = DB::table('globals')->first();
        $state = (string) ($g->serving_country_state ?? '');
        if ($state === 'pending') {
            return ['state' => 'pending', 'country' => null, 'config' => null];
        }
        if ($state === 'selected') {
            $config = json_decode((string) $g->serving_country_config, true);
            if (! is_array($config)) {
                throw new \RuntimeException('Stored serving country configuration is invalid.');
            }

            return ['state' => 'selected', 'country' => $g->serving_country, 'config' => $config];
        }

        return ['state' => 'legacy', 'country' => null, 'config' => null];
    }

    public function config(): ?array
    {
        return $this->state()['config'];
    }

    public function tenantConfig(Tenant $tenant): ?array
    {
        $raw = $tenant->getAttribute('serving_country_config');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $config = json_decode($raw, true);

        return is_array($config) ? $config : null;
    }

    public function apply(array $config): array
    {
        return DB::transaction(function () use ($config) {
            return \Pbx3ServingCountry::apply(DB::connection()->getPdo(), $config);
        });
    }

    public function homeCountryCode(): string
    {
        $c = $this->config();
        if ($c !== null) {
            return (string) $c['dial_code'];
        }

        return preg_replace('/\D+/', '', (string) config('pbx3_cdr.home_country_code', '44')) ?: '44';
    }
}
