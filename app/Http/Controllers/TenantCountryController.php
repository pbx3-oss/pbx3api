<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\Tenant\ServingCountry;
use App\Services\Tenant\TenantCountryChange;
use App\Support\ClusterAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantCountryController extends Controller
{
    public function show(Request $request, string $tenant, ServingCountry $countries)
    {
        $t = (new Tenant)->resolveRouteBinding($tenant);
        if ($t === null) {
            return response()->json(['message' => 'Tenant not found.'], 404);
        }
        $fleet = $this->isFleet($request);
        $admin = $this->isAdmin($request);
        if (! $fleet && ! $admin) {
            $user = $request->user();
            if ($user === null || ! $user->tokenCan('tenant')
                || ! ClusterAccess::userMayAccessCluster($user, (string) $t->shortuid)) {
                return response()->json(['message' => 'You do not have permission to view this tenant country.'], 403);
            }
        }
        $config = $countries->tenantConfig($t);
        $canEdit = $fleet || $admin;
        $data = [
            'tenant' => (string) $t->shortuid,
            'serving_country' => (string) ($t->getAttribute('serving_country') ?? '') ?: null,
            'config' => $config,
            'countrycode' => $t->countrycode,
            'can_edit' => $canEdit,
            'available' => TenantCountryChange::available(),
        ];
        if ($canEdit) {
            $data['presets'] = array_values(\Pbx3ServingCountry::presets());
            $data['history'] = TenantCountryChange::history((string) $t->shortuid);
            $data['outbound_transform'] = $t->getAttribute('serving_country_transform');
        }

        return response()->json($data);
    }

    public function preview(Request $request, string $tenant, TenantCountryChange $changes)
    {
        return $this->run($request, $tenant, $changes, false);
    }

    public function update(Request $request, string $tenant, TenantCountryChange $changes)
    {
        return $this->run($request, $tenant, $changes, true);
    }

    /** Existing tenants that still need an administrator to choose a country. */
    public function unresolved(ServingCountry $countries)
    {
        $out = [];
        if (\Illuminate\Support\Facades\Schema::hasColumn('cluster', 'serving_country')
            && $countries->state()['state'] !== 'pending') {
            foreach (DB::table('cluster')->orderBy('pkey')->get() as $t) {
                if (trim((string) ($t->serving_country ?? '')) !== '') {
                    continue;
                }
                $cc = \Pbx3ServingCountry::dialCode($t->countrycode ?? '');
                $choices = [];
                foreach (\Pbx3ServingCountry::presets() as $p) {
                    if ($cc !== '' && $p['dial_code'] === $cc) {
                        $choices[] = $p['country'];
                    }
                }
                $out[] = [
                    'shortuid' => (string) $t->shortuid,
                    'pkey' => (string) $t->pkey,
                    'description' => (string) ($t->description ?? ''),
                    'countrycode' => $cc !== '' ? $cc : null,
                    'choices' => $choices,
                ];
            }
        }

        return response()->json(['tenants' => $out]);
    }

    private function run(Request $request, string $tenant, TenantCountryChange $changes, bool $save)
    {
        $fleet = $this->isFleet($request);
        if (! $fleet && ! $this->isAdmin($request)) {
            return response()->json(['message' => 'Only an instance or fleet administrator can change a tenant country.'], 403);
        }
        $t = (new Tenant)->resolveRouteBinding($tenant);
        if ($t === null) {
            return response()->json(['message' => 'Tenant not found.'], 404);
        }
        try {
            $settings = $request->input('settings', []);
            if ($settings === null) {
                $settings = [];
            }
            if (! is_array($settings)) {
                throw new \InvalidArgumentException('Country settings must be an object.');
            }
            $config = \Pbx3ServingCountry::resolve($request->input('country'), $settings);
            if (! $save) {
                return response()->json(TenantCountryChange::publicPlan($changes->plan((string) $t->id, $config)));
            }
            $token = $request->input('preview_token');
            $accept = $request->input('accept');
            if (! is_string($token) || $token === '' || ! is_array($accept) || ! array_is_list($accept)) {
                throw new \InvalidArgumentException('Preview the country change before saving, and send the selected changes.');
            }
            if ($fleet) {
                $who = $request->input('fleet_actor');
                $who = is_string($who) ? trim(preg_replace('/[\x00-\x1f\x7f]/', '', $who) ?? '') : '';
                $actor = 'fleet'.($who !== '' ? ':'.mb_substr($who, 0, 120) : '');
            } else {
                $user = $request->user();
                $actor = (string) ($user->email ?? $user->id);
            }

            return response()->json($changes->apply((string) $t->id, $config, $token, $accept, $actor));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['country' => [$e->getMessage()]]], 422);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    private function isFleet(Request $request): bool
    {
        return $request->is('api/fleet/*');
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $user->tokenCan('admin');
    }
}
