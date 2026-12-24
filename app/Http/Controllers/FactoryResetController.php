<?php

namespace App\Http\Controllers;

use App\Services\Fleet\FleetPostureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Instance factory reset. Admin + current password. Privileged work via syshelper.
 * DHCP / SSH / LDAP / hostname are not offered.
 */
class FactoryResetController extends Controller
{
    private const SCRIPT = '/opt/pbx3/scripts/factory-reset.sh';

    private const FLAGS = [
        'db',
        'firewall',
        'backups',
        'snapshots',
        'greetings',
        'voicemail',
        'recordings',
        'cdrs',
        'logs',
    ];

    public function save(Request $request, FleetPostureService $posture): JsonResponse
    {
        $rules = ['password' => 'required|string|max:255'];
        foreach (self::FLAGS as $flag) {
            $rules[$flag] = 'sometimes|boolean';
        }
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = $request->user();
        if ($user === null || ! Hash::check((string) $request->input('password'), (string) $user->password)) {
            return response()->json(['password' => ['Current password is incorrect.']], 422);
        }

        $selected = [];
        foreach (self::FLAGS as $flag) {
            if ($request->boolean($flag)) {
                $selected[] = $flag;
            }
        }
        if ($selected === []) {
            return response()->json(['message' => 'Select at least one item to reset.'], 422);
        }

        $cmd = escapeshellarg(self::SCRIPT).' --confirm FACTORY';
        foreach ($selected as $flag) {
            $cmd .= ' --'.$flag;
        }
        if (in_array('firewall', $selected, true)) {
            $cmd .= ' --profile '.($posture->isFleetNode() ? 'fleet' : 'solo');
        }

        [$out, $err] = pbx3_request_syscmd($cmd.' 2>&1', 180);
        if ($err !== null) {
            return response()->json(['message' => 'Factory reset failed', 'detail' => $err], 502);
        }

        return response()->json([
            'message' => 'Factory reset completed.',
            'reset' => $selected,
            'output' => trim((string) $out),
        ], 200);
    }
}
