<?php

namespace App\Http\Controllers;

use App\Services\Tenant\ForwardingDestination;
use App\Support\EmergencyNumbers;
use App\Services\Tenant\ServingCountry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServingCountryWarningController extends Controller
{
    public function tenant(Request $request)
    {
        $data = $request->validate([
            'tenant' => 'nullable|string|max:255',
            'clusterclid' => 'nullable|string|max:255',
            'localarea' => 'nullable|string|max:255',
            'localdplan' => 'nullable|string|max:255',
            'emergency' => 'nullable|string|max:255',
        ]);
        $warnings = [];
        $tenant = null;
        if (! empty($data['tenant'])) {
            $id = $data['tenant'];
            $tenant = ForwardingDestination::tenant($id);
            if ($tenant === null) {
                return response()->json(['warnings' => []]);
            }
        } elseif (app(ServingCountry::class)->state()['state'] !== 'selected') {
            return response()->json(['warnings' => []]);
        }

        $clid = trim((string) ($data['clusterclid'] ?? ''));
        if (strlen($clid) <= 5 || strcasecmp($clid, 'None') === 0) {
            $warnings[] = [
                'type' => 'callerid',
                'message' => 'This tenant has no caller ID. Set a telephone number that can receive callbacks, especially emergency callbacks.',
            ];
        }

        if ($tenant !== null) {
            $numbers = EmergencyNumbers::forTenant($tenant);
        } else {
            $numbers = EmergencyNumbers::split(app(ServingCountry::class)->config()['emergency'] ?? '');
        }
        if ($request->exists('emergency')) {
            $numbers = EmergencyNumbers::split($data['emergency'] ?? '');
        }
        if ($tenant !== null) {
            $warnings = array_merge($warnings, EmergencyNumbers::collisions($tenant, $numbers));
        }

        $area = trim((string) ($data['localarea'] ?? ''));
        $plan = trim((string) ($data['localdplan'] ?? ''));
        if ($area !== '' && $plan !== '') {
            $emergency = $numbers;
            $hits = array_values(array_filter($emergency, fn ($n) => ForwardingDestination::match($plan, $n)));
            if ($hits !== []) {
                $warnings[] = [
                    'type' => 'local_emergency',
                    'message' => 'The local dialplan '.$plan.' overlaps emergency numbers: '.implode(', ', $hits).'. Emergency calls take priority.',
                ];
            }

            if ($tenant !== null) {
                $aliases = ForwardingDestination::aliases($tenant);
                $internal = [];
                foreach (['ipphone', 'queue', 'ivrmenu', 'conference', 'greeting'] as $table) {
                    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'cluster') || ! Schema::hasColumn($table, 'pkey')) {
                        continue;
                    }
                    foreach (DB::table($table)->whereIn('cluster', $aliases)->pluck('pkey') as $n) {
                        $n = (string) $n;
                        if (ForwardingDestination::match($plan, $n)) {
                            $internal[] = $n;
                        }
                    }
                }
                $internal = array_values(array_unique($internal));
                if ($internal !== []) {
                    sort($internal, SORT_NATURAL);
                    $shown = array_slice($internal, 0, 10);
                    $warnings[] = [
                        'type' => 'local_extension',
                        'message' => 'The local dialplan '.$plan.' overlaps internal numbers: '.implode(', ', $shown)
                            .(count($internal) > 10 ? ' and '.(count($internal) - 10).' more' : '').'.',
                    ];
                }
            }
        }

        return response()->json(['warnings' => $warnings]);
    }

    public function extension(Request $request)
    {
        $data = $request->validate([
            'tenant' => 'nullable|string|max:255',
            'number' => 'nullable|string|max:255',
        ]);
        $tenant = ForwardingDestination::tenant($data['tenant'] ?? '');
        $number = trim((string) ($data['number'] ?? ''));
        if ($tenant === null || $number === '' || ! in_array($number, EmergencyNumbers::forTenant($tenant), true)) {
            return response()->json(['warnings' => []]);
        }

        return response()->json(['warnings' => [[
            'type' => 'emergency_collision',
            'message' => "{$number} is an emergency number for this tenant. Dialing it places an emergency call, so this internal number cannot be reached by dialing {$number}. Choose a different number.",
        ]]]);
    }

    public function trunk(Request $request)
    {
        $data = $request->validate([
            'trunk' => 'nullable|string|max:255',
            'cluster' => 'nullable|string|max:255',
            'inbound_transform' => 'nullable|string|max:2000',
        ]);
        if (! Schema::hasColumn('cluster', 'serving_country')) {
            return response()->json(['warnings' => []]);
        }

        $trunk = null;
        if (! empty($data['trunk'])) {
            $trunk = DB::table('trunks')->where('shortuid', $data['trunk'])->first()
                ?? DB::table('trunks')->where('pkey', $data['trunk'])->first();
        }
        $key = (string) ($trunk->pkey ?? $data['trunk'] ?? '');
        $owner = array_key_exists('cluster', $data) ? (string) $data['cluster'] : (string) ($trunk->cluster ?? '');
        $transform = trim((string) ($data['inbound_transform'] ?? ''));

        $tenants = [];
        $aliases = [];
        foreach (DB::table('cluster')->get() as $t) {
            if (strtoupper((string) ($t->active ?? 'YES')) === 'NO') {
                continue;
            }
            $id = (string) $t->shortuid;
            $tenants[$id] = $t;
            $aliases[$id] = $id;
            $aliases[(string) $t->pkey] = $id;
        }

        $used = [];
        $add = function ($cluster) use (&$used, $aliases) {
            $c = (string) $cluster;
            if (isset($aliases[$c])) {
                $used[$aliases[$c]] = true;
            }
        };

        $defaultOwner = $owner === '' || $owner === 'default';
        if (! $defaultOwner) {
            $add($owner);
        }
        if ($key !== '' && Schema::hasTable('route')) {
            foreach (DB::table('route')->where('active', 'YES')->get() as $r) {
                foreach (['path1', 'path2', 'path3', 'path4'] as $p) {
                    if ((string) ($r->$p ?? '') === $key) {
                        $add($r->cluster);
                    }
                }
            }
        }

        $inbound = Schema::hasTable('inroutes') ? DB::table('inroutes')->get() : collect();
        foreach ($inbound as $in) {
            if ($key !== '' && (string) ($in->trunkname ?? '') === $key) {
                $add($in->cluster);
            }
        }

        // A default trunk feeds the shared inbound DID pool.
        if ($defaultOwner) {
            foreach ($tenants as $id => $t) {
                if ((string) $t->pkey !== 'default') {
                    $used[$id] = true;
                }
            }
        }

        $countries = [];
        foreach (array_keys($used) as $id) {
            $c = (string) ($tenants[$id]->serving_country ?? '');
            if ($c !== '') {
                $countries[$c] = true;
            }
        }
        $warnings = [];
        if (count($used) > 1 && count($countries) > 1) {
            $nationalDid = false;
            foreach ($inbound as $in) {
                $c = (string) $in->cluster;
                if (isset($aliases[$c], $used[$aliases[$c]])) {
                    $did = (string) $in->pkey;
                    if ($did !== '' && $did[0] !== '+') {
                        $nationalDid = true;
                    }
                }
            }
            if ($transform !== '' || $nationalDid) {
                $codes = array_keys($countries);
                sort($codes);
                $warnings[] = [
                    'type' => 'shared_trunk',
                    'message' => 'This shared trunk serves tenants in different countries ('.implode(', ', $codes)
                        .') and cannot reliably distinguish their inbound numbers. Ask the carrier to send +E.164 and clear the inbound transform, or use separate trunks for each country.',
                ];
            }
        }

        return response()->json(['warnings' => $warnings]);
    }
}
