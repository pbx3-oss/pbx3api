<?php

namespace App\Http\Controllers;

use App\Services\Fleet\FleetPostureService;
use App\Support\Fail2banIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Instance Fail2ban — status, unban, whitelist, Asterisk jail enable.
 * Privileged work goes through syshelper + /opt/pbx3/scripts/fail2ban-ctl.sh.
 * Does not manage SBC Fail2ban.
 */
class Fail2banController extends Controller
{
    private const CTL = '/opt/pbx3/scripts/fail2ban-ctl.sh';

    public function index(FleetPostureService $posture): JsonResponse
    {
        [$payload, $err] = $this->statusPayload();
        if ($err !== null) {
            return response()->json(['message' => 'Could not read Fail2ban status', 'detail' => $err], 502);
        }
        $payload['fleet'] = $posture->isFleetNode();

        return response()->json($payload, 200);
    }

    public function unban(Request $request, FleetPostureService $posture): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ip' => 'required|string|max:45',
            'jail' => 'nullable|string|max:64',
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
        $ip = trim((string) $request->input('ip'));
        if (! Fail2banIp::isIpv4($ip)) {
            return response()->json(['ip' => ['Enter an IPv4 address.']], 422);
        }
        $jail = trim((string) $request->input('jail', ''));
        if ($jail !== '' && ! preg_match('/^[A-Za-z0-9_-]+$/', $jail)) {
            return response()->json(['jail' => ['Invalid jail name.']], 422);
        }

        $cmd = escapeshellarg(self::CTL).' unban '.escapeshellarg($ip);
        if ($jail !== '') {
            $cmd .= ' '.escapeshellarg($jail);
        }
        [, $err] = $this->runCtl($cmd.' 2>&1');
        if ($err !== null) {
            return response()->json(['message' => 'Unban failed', 'detail' => $err], 502);
        }

        return $this->index($posture);
    }

    public function whitelistAdd(Request $request, FleetPostureService $posture): JsonResponse
    {
        $ip = $this->validatedWhitelistIp($request);
        if ($ip instanceof JsonResponse) {
            return $ip;
        }
        [, $err] = $this->runCtl(escapeshellarg(self::CTL).' whitelist-add '.escapeshellarg($ip).' 2>&1');
        if ($err !== null) {
            return response()->json(['message' => 'Whitelist add failed', 'detail' => $err], 502);
        }

        return $this->index($posture);
    }

    public function whitelistRemove(Request $request, FleetPostureService $posture): JsonResponse
    {
        $ip = $this->validatedWhitelistIp($request);
        if ($ip instanceof JsonResponse) {
            return $ip;
        }
        [, $err] = $this->runCtl(escapeshellarg(self::CTL).' whitelist-del '.escapeshellarg($ip).' 2>&1');
        if ($err !== null) {
            return response()->json(['message' => 'Whitelist remove failed', 'detail' => $err], 502);
        }

        return $this->index($posture);
    }

    public function asteriskJail(Request $request, FleetPostureService $posture): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
        $on = $request->boolean('enabled') ? 'on' : 'off';
        [, $err] = $this->runCtl(escapeshellarg(self::CTL).' jail-asterisk '.$on.' 2>&1');
        if ($err !== null) {
            return response()->json(['message' => 'Could not update Asterisk jail', 'detail' => $err], 502);
        }

        return $this->index($posture);
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function statusPayload(): array
    {
        [$out, $err] = $this->runCtl(escapeshellarg(self::CTL).' status 2>&1');
        if ($err !== null) {
            return [null, $err];
        }
        $decoded = json_decode((string) $out, true);
        if (! is_array($decoded)) {
            return [null, $out !== '' ? $out : 'Fail2ban status was not JSON'];
        }

        return [$decoded, null];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function runCtl(string $cmd): array
    {
        $script = self::CTL;
        [$exists] = pbx3_request_syscmd('test -x '.escapeshellarg($script).' && echo yes');
        if (trim((string) $exists) !== 'yes') {
            return [null, 'fail2ban-ctl.sh is not installed on this node'];
        }

        return pbx3_request_syscmd($cmd, 15);
    }

    private function validatedWhitelistIp(Request $request): string|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ip' => 'required|string|max:45',
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
        $ip = trim((string) $request->input('ip'));
        if (! Fail2banIp::isIpv4OrCidr($ip)) {
            return response()->json(['ip' => ['Enter an IPv4 address or CIDR.']], 422);
        }

        return $ip;
    }
}
