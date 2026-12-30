<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnforcesClusterScope;
use App\Models\Ivr;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;

class IvrController extends Controller
{
    use EnforcesClusterScope;

    //
	// ivrmenu table (sqlite_create_tenant.sql). pkey = IVR number 3-5 digits, unique per cluster. Exclude id, shortuid, z_*, name (deprecated).
    	private $updateableColumns = [
            'pkey' => 'nullable|string|regex:/^\d{3,5}$/',
            'active' => 'in:YES,NO',
            'alert0' => 'string|nullable',
            'alert1' => 'string|nullable',
            'alert2' => 'string|nullable',
            'alert3' => 'string|nullable',
            'alert4' => 'string|nullable',
            'alert5' => 'string|nullable',
            'alert6' => 'string|nullable',
            'alert7' => 'string|nullable',
            'alert8' => 'string|nullable',
            'alert9' => 'string|nullable',
            'alert10' => 'string|nullable',
            'alert11' => 'string|nullable',
            'cluster' => 'exists:cluster,pkey',
            'cname' => 'string|nullable',
            'description' => 'string|nullable',
            'greetnum' => 'nullable|string|regex:/^\d{4}$/',
            'listenforext' => 'in:YES,NO',
            'option0' => 'string|nullable',
            'option1' => 'string|nullable',
            'option2' => 'string|nullable',
            'option3' => 'string|nullable',
            'option4' => 'string|nullable',
            'option5' => 'string|nullable',
            'option6' => 'string|nullable',
            'option7' => 'string|nullable',
            'option8' => 'string|nullable',
            'option9' => 'string|nullable',
            'option10' => 'string|nullable',
            'option11' => 'string|nullable',
            'tag0' => 'string|nullable',
            'tag1' => 'string|nullable',
            'tag2' => 'string|nullable',
            'tag3' => 'string|nullable',
            'tag4' => 'string|nullable',
            'tag5' => 'string|nullable',
            'tag6' => 'string|nullable',
            'tag7' => 'string|nullable',
            'tag8' => 'string|nullable',
            'tag9' => 'string|nullable',
            'tag10' => 'string|nullable',
            'tag11' => 'string|nullable',
            'timeout' => 'string|nullable',
    	];

	/** Return column names that are updateable (for schema metadata). */
	public function getUpdateableColumns(): array
	{
		return array_keys($this->updateableColumns);
	}

/**

 * 
 * @return Ivrs
 */
    public function index ()
    {
        return $this->applyClusterScope(Ivr::query())->orderBy('pkey', 'asc')->get();
    }

    /** Export IVRs list as PDF. Same dataset as index with tenant_pkey resolved. */
    public function exportPdf()
    {
        $ivrs = $this->applyClusterScope(Ivr::query())->orderBy('pkey', 'asc')->get();
        attach_tenant_pkey_to_collection($ivrs);
        return Pdf::loadView('exports.ivrs-pdf', ['ivrs' => $ivrs])
            ->setPaper('a4', 'landscape')
            ->download('ivrs.pdf');
    }

/**
 * Return named extension model instance
 * 
 * @param  Extension
 * @return extension object
 */
    public function show (Ivr $ivr)
    {
        $this->assertModelClusterAllowed($ivr);
        return $ivr;
    }

/**
 * Create a new Ivr instance
 * 
 * @param  Request
 * @return New Ivr
 */
    public function save(Request $request) {

        $clusterShortuid = cluster_identifier_to_shortuid($request->cluster);
        if ($clusterShortuid === null) {
            return response()->json(['cluster' => ['Invalid or missing cluster.']], 422);
        }
        $this->assertClusterAllowed($clusterShortuid);

        $createRules = array_merge($this->updateableColumns, [
            'pkey' => 'required|string|regex:/^\d{3,5}$/',
            'cluster' => 'required|exists:cluster,pkey',
        ]);

        $validator = Validator::make($request->all(), $createRules, [
            'pkey.regex' => 'IVR number must be 3-5 digits.',
            'greetnum.regex' => 'Greeting number must be 4 digits.',
        ]);

        $validator->after(function ($validator) use ($request, $clusterShortuid) {
            if (Ivr::where('pkey', '=', $request->pkey)->where('cluster', $clusterShortuid)->exists()) {
                $validator->errors()->add('pkey', 'That IVR number is already in use in this tenant.');
            }
        });

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $ivr = new Ivr;

        move_request_to_model($request, $ivr, $this->updateableColumns);
        $ivr->cluster = $clusterShortuid; 
        $this->check_options($request, $ivr);

        // Populate id (KSUID) and shortuid per ivrmenu schema (same pattern as Trunk/InboundRoute)
        $ivr->id = generate_ksuid();
        $ivr->shortuid = generate_shortuid();

// create the model			
    	try {

    		$ivr->save();
    		set_commit_dirty();

    	} catch (\Exception $e) {
    		return Response::json(['Error' => $e->getMessage()],409);
    	}

    	return $ivr;
	}



/**
 * @param  Request
 * @param  Ivr
 * @return json response
 */
    public function update(Request $request, Ivr $ivr) {
        $this->assertModelClusterAllowed($ivr);

        $validator = Validator::make($request->all(), $this->updateableColumns, [
            'pkey.regex' => 'IVR number must be 3-5 digits.',
            'greetnum.regex' => 'Greeting number must be 4 digits.',
        ]);

        $validator->after(function ($validator) use ($request, $ivr) {
            $pkeySubmitted = $request->input('pkey');
            if ($pkeySubmitted !== null && (string) $pkeySubmitted !== (string) $ivr->getAttribute('pkey')) {
                $clusterShortuid = cluster_identifier_to_shortuid($request->input('cluster')) ?? $ivr->cluster;
                if ($clusterShortuid !== null && Ivr::where('pkey', $pkeySubmitted)->where('cluster', $clusterShortuid)->where('id', '!=', $ivr->id)->exists()) {
                    $validator->errors()->add('pkey', 'That IVR number is already in use in this tenant.');
                }
            }
        });

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        move_request_to_model($request, $ivr, $this->updateableColumns);
        $clusterShortuid = cluster_identifier_to_shortuid($request->input('cluster'));
        if ($clusterShortuid !== null) {
            $this->assertClusterAllowed($clusterShortuid);
            $ivr->cluster = $clusterShortuid;
        }
        $this->check_options($request, $ivr);

// store the model if it has changed — update by id only (tenant-safe)
    	try {
    		if ($ivr->isDirty()) {
    			$id = $ivr->id;
    			if ($id === null || $id === '') {
    				return Response::json(['Error' => 'Ivr id is missing'], 409);
    			}
    			\App\Services\Tenant\ForwardingDestination::model($ivr);
    			$dirty = $ivr->getDirty();
    			Ivr::where('id', $id)->update($dirty);
    			$ivr->syncOriginal();
    			set_commit_dirty();
    		}
        } catch (\Exception $e) {
    		return Response::json(['Error' => $e->getMessage()],409);
    	}

		return response()->json($ivr, 200);
		
    } 


/**
 * Delete  Extension instance
 * @param  Extension
 * @return NULL
 */
    public function delete(Ivr $ivr) {
        $this->assertModelClusterAllowed($ivr);
        $ivr->delete();
        set_commit_dirty();

        return response()->json(null, 204);
    }

/**
 * @param  $request
 * @param  $ringgroup
 * @return NULL
 */
    private function check_options($request, $ivr) {
        // routeclass no longer exists in schema; option0-11 / timeout are destination names only
    }

 


}
