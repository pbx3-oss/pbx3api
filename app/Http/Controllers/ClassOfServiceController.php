<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnforcesClusterScope;
use App\Models\ClassOfService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;

class ClassOfServiceController extends Controller
{
    use EnforcesClusterScope;

    // cos table (sqlite_create_tenant.sql). pkey = identity-only (not updateable).
    // orideopen/orideclosed: GenAst forces this rule onto ALL extensions (retrospective apply).
    private $updateableColumns = [
        'active' => 'in:YES,NO',
        'cluster' => 'exists:cluster,pkey',
        'cname' => 'string|nullable',
        'description' => 'string|nullable',
        'dialplan' => 'required|string',
        'defaultopen' => 'in:YES,NO',
        'defaultclosed' => 'in:YES,NO',
        'orideopen' => 'in:YES,NO',
        'orideclosed' => 'in:YES,NO',
    ];

    /** Return column names that are updateable (for schema metadata). */
    public function getUpdateableColumns(): array
    {
        return array_keys($this->updateableColumns);
    }

    /** Tokens: INTL or + followed by 1–15 digits. */
    private function dialplanTokenError(?string $dialplan): ?string
    {
        $raw = trim((string) $dialplan);
        if ($raw === '') {
            return 'Prefixes are required.';
        }
        foreach (preg_split('/\s+/', $raw) ?: [] as $tok) {
            if ($tok === '') {
                continue;
            }
            if ($tok === 'INTL') {
                continue;
            }
            if (preg_match('/^\+[0-9]{1,15}$/', $tok) === 1) {
                continue;
            }

            return 'Each destination must be INTL or a +E.164 prefix (for example +4470 +1264).';
        }

        return null;
    }

    private function normalizeDialplan(?string $dialplan): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) $dialplan) ?? '');
    }

    public function index(ClassOfService $classofservice)
    {
        return $this->applyClusterScope(ClassOfService::query())->orderBy('cname', 'asc')->orderBy('pkey', 'asc')->get();
    }

    /** Export Class of Service rules as PDF. Same dataset as index with tenant_pkey resolved. */
    public function exportPdf()
    {
        $cosrules = $this->applyClusterScope(ClassOfService::query())->orderBy('cname', 'asc')->orderBy('pkey', 'asc')->get();
        attach_tenant_pkey_to_collection($cosrules);
        $tenantCodes = [];
        try {
            foreach (\Illuminate\Support\Facades\DB::table('cluster')->get(['shortuid', 'pkey', 'countrycode']) as $tenant) {
                $code = trim((string) $tenant->countrycode);
                $code = $code === '' ? '44' : ltrim($code, '+');
                $tenantCodes[(string) $tenant->shortuid] = $code;
                $tenantCodes[(string) $tenant->pkey] = $code;
            }
        } catch (\Throwable $e) {
            $tenantCodes = [];
        }
        foreach ($cosrules as $rule) {
            $tokens = preg_split('/\s+/', trim((string) $rule->dialplan), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $display = $rule->dialplan ?? '—';
            if (in_array('INTL', $tokens, true)) {
                $code = $tenantCodes[(string) $rule->cluster] ?? '';
                $display = $code !== ''
                    ? "Block international calls: all numbers outside +{$code}"
                    : "Block international calls: all numbers outside the tenant's country dialing code";
                $prefixes = array_values(array_filter($tokens, fn ($token) => $token !== 'INTL'));
                if ($prefixes) {
                    $display .= '; also blocks: '.implode(' ', $prefixes);
                }
            }
            $rule->blocked_destinations = $display;
        }
        return Pdf::loadView('exports.cosrules-pdf', ['cosrules' => $cosrules])
            ->setPaper('a4', 'landscape')
            ->download('cosrules.pdf');
    }

    public function show(ClassOfService $classofservice)
    {
        $this->assertModelClusterAllowed($classofservice);
        return response()->json($classofservice, 200);
    }

    public function save(Request $request)
    {
        $clusterShortuid = cluster_identifier_to_shortuid($request->cluster);
        if ($clusterShortuid === null) {
            return response()->json(['cluster' => ['Invalid or missing cluster.']], 422);
        }
        $this->assertClusterAllowed($clusterShortuid);

        // Optional stable pkey (e.g. HR_UK070 / PREMIUM_0900). SPA create sends Key; omit → pkey = shortuid.
        $rules = array_merge($this->updateableColumns, [
            'pkey' => 'nullable|alpha_dash',
            'cluster' => 'required|exists:cluster,pkey',
        ]);

        $classofservice = new ClassOfService;
        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request, $clusterShortuid) {
            $pkey = $request->input('pkey');
            if ($pkey !== null && $pkey !== '' && ClassOfService::where('pkey', $pkey)->where('cluster', $clusterShortuid)->exists()) {
                $validator->errors()->add('pkey', 'That CoS key is already in use in this tenant.');
            }
            $tokErr = $this->dialplanTokenError($request->input('dialplan'));
            if ($tokErr !== null) {
                $validator->errors()->add('dialplan', $tokErr);
            }
        });

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        move_request_to_model($request, $classofservice, $this->updateableColumns);
        $classofservice->dialplan = $this->normalizeDialplan($request->input('dialplan'));
        $classofservice->cluster = $clusterShortuid;
        $classofservice->id = generate_ksuid();
        $classofservice->shortuid = generate_shortuid();

        $requestedPkey = $request->input('pkey');
        if ($requestedPkey !== null && trim((string) $requestedPkey) !== '') {
            $classofservice->pkey = trim((string) $requestedPkey);
        } else {
            $classofservice->pkey = $classofservice->shortuid;
        }

        try {
            $classofservice->save();
            set_commit_dirty();
        } catch (\Exception $e) {
            return Response::json(['Error' => $e->getMessage()], 409);
        }

        return $classofservice;
    }

    public function update(Request $request, ClassOfService $classofservice)
    {
        $this->assertModelClusterAllowed($classofservice);
        $validator = Validator::make($request->all(), $this->updateableColumns);

        $validator->after(function ($validator) use ($request, $classofservice) {
            if ($request->has('cluster')) {
                $clusterShortuid = cluster_identifier_to_shortuid($request->input('cluster'));
                if ($clusterShortuid !== null && $clusterShortuid !== $classofservice->cluster) {
                    if (ClassOfService::where('pkey', $classofservice->pkey)->where('cluster', $clusterShortuid)->where('id', '!=', $classofservice->id)->exists()) {
                        $validator->errors()->add('cluster', 'That tenant already has a CoS rule with this key.');
                    }
                }
            }
            if ($request->has('dialplan')) {
                $tokErr = $this->dialplanTokenError($request->input('dialplan'));
                if ($tokErr !== null) {
                    $validator->errors()->add('dialplan', $tokErr);
                }
            }
        });

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        move_request_to_model($request, $classofservice, $this->updateableColumns);
        if ($request->has('dialplan')) {
            $classofservice->dialplan = $this->normalizeDialplan($request->input('dialplan'));
        }
        $clusterShortuid = cluster_identifier_to_shortuid($request->input('cluster'));
        if ($clusterShortuid !== null) {
            $this->assertClusterAllowed($clusterShortuid);
            $classofservice->cluster = $clusterShortuid;
        }

        try {
            if ($classofservice->isDirty()) {
                $id = $classofservice->id;
                if ($id === null || $id === '') {
                    return Response::json(['Error' => 'Class of Service id is missing'], 409);
                }
                $dirty = $classofservice->getDirty();
                ClassOfService::where('id', $id)->update($dirty);
                $classofservice->syncOriginal();
                set_commit_dirty();
            }
        } catch (\Exception $e) {
            return Response::json(['Error' => $e->getMessage()], 409);
        }

        return response()->json($classofservice, 200);
    }

    public function delete(ClassOfService $classofservice)
    {
        $this->assertModelClusterAllowed($classofservice);
        $classofservice->delete();
        set_commit_dirty();
        return response()->json(null, 204);
    }
}
