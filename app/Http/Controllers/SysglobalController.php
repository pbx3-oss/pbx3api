<?php

namespace App\Http\Controllers;

use App\Models\Sysglobal;
use App\Models\User;
use App\Services\Fleet\FleetPostureService;
use App\Services\StaticIpv4Applier;
use App\Support\ExtLenPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;

class SysglobalController extends Controller

/**
 * Sysyglobals 
 * Only two methods in this class because the table only contains one row so no POST or DELETE
 * Just GET and PUT
 * 
 */
{
    //

    // Instance globals (sqlite_create_instance.sql). Per-tenant overrides live on `cluster` via TenantController.
    // `domain` + `fqdn` are set at install (installer.sh); not API-mutable (Step 0.1 / Option A apex + node FQDN).
    // `fqdninspect` is exposed for panels + future update-fqdn-inline (TEXT YES/NO in sqlite).
    private $updateableColumns = [
        'abstimeout' => 'integer|nullable',
        'bindaddr' => 'string|nullable',
        'bindport' => 'string|nullable',
        'cosstart' => 'in:ON,OFF',
        'edomain' => 'nullable|string|max:253',
        'emergency' => 'string|nullable',
        'default_outbound_dialplan' => 'string|nullable',
        'fqdninspect' => 'nullable|string|in:YES,NO',
        'language' => 'string|nullable',
        'loglevel' => 'integer|nullable',
        'logopts' => 'string|nullable',
        'logsipdispsize' => 'integer|nullable',
        'logsipnumfiles' => 'integer|nullable',
        'logsipfilesize' => 'integer|nullable',
        'maxin' => 'integer|nullable',
        'maxout' => 'integer|nullable',
        'mycommit' => 'string|nullable',
        'natdefault' => 'nullable|string|in:local,remote',
        'natparams' => 'string|nullable',
        'operator' => 'integer|nullable',
        'pwdlen' => 'integer|nullable',
        'recfiledlim' => 'string|nullable',
        'reclimit' => 'string|nullable',
        'recmount' => 'string|nullable',
        'recqdither' => 'string|nullable',
        'recqsearchlim' => 'string|nullable',
        'sessiontimout' => 'integer|nullable',
        'sendedomain' => 'string|nullable',
        'sipflood' => 'string|nullable',
        'sitename' => 'string|nullable',
        'staticipv4' => 'string|nullable',
        'sysop' => 'integer|nullable',
        'syspass' => 'integer|nullable',
        'tlsport' => 'integer|nullable',
        'vcl' => 'string|nullable',
        'voipmax' => 'integer|nullable',
    ];
/**
 * Return Sysglobal Index in pkey order asc
 * 
 * @return Sysglobals
 */
    public function index () {

    	$sysglobal = Sysglobal::first();
    	if (!$sysglobal) {
    		return response()->json(['error' => 'System globals not found'], 404);
    	}

        $user = request()->user('sanctum') ?? auth('sanctum')->user();
        if ($user instanceof User && ! $user->isAdminAbility() && ! $user->hasAbility('tenant')) {
            return response()->json([
                'sitename' => $sysglobal->sitename,
                'fqdn' => $sysglobal->fqdn,
                'sessiontimout' => $sysglobal->sessiontimout,
                'shortuid' => $sysglobal->shortuid,
            ], 200);
        }

    	return response()->json($sysglobal, 200);
    }


 /**
 * update sysglobal instance
 * 
 * @param  Sysglobal
 * @return sysglobal object
 */
    public function update(Request $request) {

    	$sysglobal = Sysglobal::first(); 	

// Validate         
    	$validator = Validator::make($request->all(),$this->updateableColumns);

        $validator->after(function ($validator) use ($request) {
            if ($request->has('staticipv4')) {
                $static = $request->input('staticipv4');
                if ($static !== null && trim((string) $static) !== ''
                    && filter_var(trim((string) $static), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    $validator->errors()->add('staticipv4', 'Static IPv4 must be a valid IPv4 address.');
                }
            }
            if ($request->has('edomain') && is_string($request->input('edomain'))) {
                $ed = trim($request->input('edomain'));
                if ($ed !== '') {
                    $isIp = filter_var($ed, FILTER_VALIDATE_IP) !== false;
                    $isHostname = filter_var($ed, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
                    if (! $isIp && ! $isHostname) {
                        $validator->errors()->add('edomain', 'Override Public IP must be a valid IP address or hostname (e.g. 203.0.113.10 or pbx.example.com).');
                    }
                }
            }
            if (! $request->has('default_outbound_dialplan')) {
                return;
            }
            $dp = trim((string) $request->input('default_outbound_dialplan'));
            if ($dp === '') {
                return;
            }
            // Instance seed must work for default ext_len tenants (L7a / #4c).
            $err = ExtLenPolicy::dialplanError($dp, ExtLenPolicy::DEFAULT);
            if ($err !== null) {
                $validator->errors()->add('default_outbound_dialplan', $err);
            }
        });

    	if ($validator->fails()) {
    		return response()->json($validator->errors(),422);
    	}

        // Fleet: friendly Name only via Fleet → Instances (Gatekeeper → PUT /fleet/sitename).
        if ($request->exists('sitename') && app(FleetPostureService::class)->isFleetNode()) {
            $incoming = $request->input('sitename');
            $current = $sysglobal->sitename;
            $inNorm = $incoming === null ? '' : trim((string) $incoming);
            $curNorm = $current === null ? '' : trim((string) $current);
            if ($inNorm !== $curNorm) {
                return Response::json([
                    'Error' => 'Fleet mode: change Site Name via Fleet → Instances (friendly Name), not Network',
                ], 403);
            }
        }

// Move post variables to the model  

        $oldStatic = $sysglobal->staticipv4;
		move_request_to_model($request,$sysglobal,$this->updateableColumns);
        if ($request->has('staticipv4')) {
            $normalized = trim((string) ($sysglobal->staticipv4 ?? ''));
            $sysglobal->staticipv4 = $normalized === '' ? null : $normalized;
        }

// Apply secondary /32 before persisting (sail65 Network Save).
        if ($request->has('staticipv4')) {
            try {
                app(StaticIpv4Applier::class)->apply(
                    $oldStatic !== null ? (string) $oldStatic : '',
                    $sysglobal->staticipv4 !== null ? (string) $sysglobal->staticipv4 : ''
                );
            } catch (\Throwable $e) {
                return Response::json(['Error' => 'Could not apply Static IPv4 on the host: ' . $e->getMessage()], 502);
            }
        }

// store the model if it has changed
    	try {
    		if ($sysglobal->isDirty()) {
    			$sysglobal->save();
    			set_commit_dirty();
                if ($sysglobal->wasChanged(['fqdninspect', 'bindport'])) {
                    pbx3_update_fqdn_inline_optional();
                }
    		}

        } catch (\Exception $e) {
    		return Response::json(['Error' => $e->getMessage()],409);
    	}

		return response()->json($sysglobal, 200);

    }   


}
