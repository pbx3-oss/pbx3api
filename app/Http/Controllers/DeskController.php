<?php

namespace App\Http\Controllers;

use App\Models\Extension;
use App\Models\User;
use App\Services\Cdr\CdrIndexService;
use App\Services\Recordings\GatekeeperRecordingsClient;
use App\Services\Recordings\RecordingIndexService;
use App\Support\ClusterAccess;
use App\Support\DeskLink;
use App\Support\DeskMailbox;
use App\Support\PhoneNotify;
use App\Support\VoicemailAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * My desk self-service. Caller identity is the linked extension; never trust a client-supplied desk id.
 */
class DeskController extends Controller
{
    public function __construct(
        private readonly RecordingIndexService $recordings,
        private readonly GatekeeperRecordingsClient $gatekeeper,
        private readonly DeskMailbox $mailbox,
        private readonly VoicemailAdmin $voicemail,
    ) {}

    public function show()
    {
        [$user, $ext] = $this->requireDesk();
        $runtime = $this->readRuntime($ext);
        $live = $this->liveRegistration($ext);
        $hasMailbox = $this->hasMailbox($ext);
        $dnd = $this->isDnd($ext, $runtime['cfim']);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'desk' => DeskLink::summary((string) $ext->id),
            'cellphone' => $ext->cellphone,
            'celltwin' => $ext->celltwin ?: 'OFF',
            'vmailfwd' => $ext->vmailfwd,
            'dvrvmail' => $ext->dvrvmail,
            'has_mailbox' => $hasMailbox,
            'cfim' => $dnd ? null : $runtime['cfim'],
            'cfbs' => $runtime['cfbs'],
            'ringdelay' => $runtime['ringdelay'],
            'dnd' => $dnd,
            'registered' => $live['registered'],
            'ip' => $live['ip'],
            'technology' => $ext->technology,
            'device' => $ext->device,
        ]);
    }

    public function update(Request $request)
    {
        [, $ext] = $this->requireDesk();

        $countryForwarding = \App\Services\Tenant\ForwardingDestination::tenant($ext->cluster) !== null;
        $forwardRule = $countryForwarding ? 'regex:/^\+?[0-9 ()\-.]+$/D' : 'regex:/^\+?\d+$/';
        $validator = Validator::make($request->all(), [
            'cfim' => ['sometimes', 'nullable', $forwardRule],
            'cfbs' => ['sometimes', 'nullable', $forwardRule],
            'ringdelay' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'dnd' => ['sometimes', 'boolean'],
            'cellphone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'celltwin' => ['sometimes', 'nullable', 'in:ON,OFF'],
            'vmailfwd' => ['sometimes', 'nullable', 'email'],
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        if ($countryForwarding) {
            foreach (['cfim', 'cfbs'] as $family) {
                $v = $request->input($family);
                if (is_string($v) && $v !== '' && ! preg_match('/^\+?[0-9]+$/D', $v)) {
                    $normalized = \App\Services\Tenant\ForwardingDestination::normalize($ext->cluster, $v);
                    if (! preg_match('/^\+?[0-9]+$/D', (string) $normalized)) {
                        return response()->json([$family => ['Enter a valid telephone number or extension.']], 422);
                    }
                    $request->merge([$family => $normalized]);
                }
            }
        }

        $dirtyDb = false;
        if ($request->exists('cellphone')) {
            $ext->cellphone = $request->input('cellphone') ?: null;
            $dirtyDb = true;
        }
        if ($request->exists('celltwin')) {
            $ext->celltwin = $request->input('celltwin') ?: 'OFF';
            $dirtyDb = true;
        }
        if ($request->exists('vmailfwd')) {
            $ext->vmailfwd = $request->input('vmailfwd') ?: null;
            $dirtyDb = true;
        }
        if ($dirtyDb) {
            \App\Services\Tenant\ForwardingDestination::model($ext);
            $dirty = $ext->getDirty();
            if ($dirty !== []) {
                $id = (string) $ext->id;
                Extension::where('id', $id)->update($dirty);
                $ext->syncOriginal();
                set_commit_dirty();
            }
            $this->syncSrkTwin($ext);
        }

        $runtimeTouched = $request->exists('cfim') || $request->exists('cfbs')
            || $request->exists('ringdelay') || $request->exists('dnd');
        if ($runtimeTouched) {
            try {
                $ami = get_ami_handle();
                $key = $this->runtimeKey($ext);
                $legacy = (string) ($ext->pkey ?? '');
                $dndOn = $request->exists('dnd')
                    && filter_var($request->input('dnd'), FILTER_VALIDATE_BOOLEAN);
                if ($dndOn) {
                    $this->astdbSet($ami, 'cfim', $key, $key);
                } elseif ($request->exists('cfim')) {
                    $cfim = $request->input('cfim');
                    if ($this->isDnd($ext, is_scalar($cfim) ? (string) $cfim : null)) {
                        $cfim = null;
                    }
                    $cfim = \App\Services\Tenant\ForwardingDestination::runtime($ami, 'cfim', $key, $legacy, $ext->cluster, $cfim);
                    $this->astdbSet($ami, 'cfim', $key, $cfim);
                } elseif ($request->exists('dnd')) {
                    $current = $this->astdbGet($ami, 'cfim', $key, $legacy);
                    if ($this->isDnd($ext, $current)) {
                        $this->astdbSet($ami, 'cfim', $key, null);
                    }
                }
                if ($request->exists('cfbs')) {
                    $cfbs = \App\Services\Tenant\ForwardingDestination::runtime($ami, 'cfbs', $key, $legacy, $ext->cluster, $request->input('cfbs'));
                    $this->astdbSet($ami, 'cfbs', $key, $cfbs);
                }
                if ($request->exists('ringdelay')) {
                    $this->astdbSet($ami, 'ringdelay', $key, $request->input('ringdelay'));
                }
                if ($legacy !== '' && $legacy !== $key) {
                    foreach (['cfim', 'cfbs', 'ringdelay'] as $family) {
                        $ami->DelDB($family, $legacy);
                    }
                }
                $ami->logout();
            } catch (\Throwable $e) {
                return response()->json(['Error' => 'Could not update desk runtime', 'detail' => $e->getMessage()], 502);
            }
        }

        return $this->show();
    }

    public function voicemailIndex()
    {
        [, $ext] = $this->requireDesk();
        if (! $this->hasMailbox($ext)) {
            return response()->json(['messages' => [], 'has_mailbox' => false]);
        }
        [$rows, $err] = $this->mailbox->list((string) $ext->cluster, (string) $ext->pkey);
        if ($err !== null) {
            return response()->json(['Error' => $err], 502);
        }

        return response()->json(['messages' => $rows, 'has_mailbox' => true]);
    }

    public function voicemailPlay(string $folder, string $msgid)
    {
        return $this->streamVoicemail($folder, $msgid, false, true);
    }

    public function voicemailDownload(string $folder, string $msgid)
    {
        return $this->streamVoicemail($folder, $msgid, true, false);
    }

    public function voicemailDelete(string $folder, string $msgid)
    {
        [, $ext] = $this->requireDesk();
        if (! $this->hasMailbox($ext)) {
            return response()->json(['Error' => 'This desk has no voicemail box'], 422);
        }
        if (! $this->safeFolder($folder) || ! $this->safeMsgid($msgid)) {
            return response()->json(['Error' => 'Invalid voicemail message'], 422);
        }
        [$ok, $err] = $this->mailbox->deleteMessage((string) $ext->cluster, (string) $ext->pkey, $folder, $msgid);
        if (! $ok) {
            return response()->json(['Error' => $err ?? 'Could not delete voicemail'], 502);
        }

        return response()->json(['ok' => true]);
    }

    public function voicemailPin(Request $request)
    {
        [, $ext] = $this->requireDesk();
        if (! $this->hasMailbox($ext)) {
            return response()->json(['Error' => 'This desk has no voicemail box'], 422);
        }
        $validator = Validator::make($request->all(), [
            'pin' => ['required', 'regex:/^[0-9]{3,10}$/'],
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
        [$ok, $err] = $this->voicemail->setPin((string) $ext->cluster, (string) $ext->pkey, (string) $request->input('pin'));
        if (! $ok) {
            $code = is_string($err) && str_contains($err, 'Commit first') ? 409 : 502;

            return response()->json(['Error' => $err ?? 'Could not change voicemail PIN'], $code);
        }

        return response()->json(['ok' => true, 'message' => 'Voicemail PIN updated']);
    }

    public function recordingsIndex()
    {
        [, $ext] = $this->requireDesk();
        $tenant = cluster_identifier_to_shortuid((string) ($ext->cluster ?? '')) ?? (string) $ext->cluster;
        $rows = $this->recordings->list(['tenant' => $tenant]);
        $out = [];
        foreach ($rows as $row) {
            if ($this->recordingBelongsToDesk($row, $ext)) {
                $out[] = $row;
            }
        }

        return response()->json($out);
    }

    public function recordingStream(string $recording)
    {
        $this->assertOwnRecording($recording);
        $abs = $this->recordings->absolutePathFromId($recording);
        if ($abs !== null && is_file($abs)) {
            return response()->file($abs, [
                'Content-Type' => 'audio/wav',
                'Accept-Ranges' => 'bytes',
            ]);
        }

        return $this->streamRecordingFromS3($recording);
    }

    /**
     * Listen-only S3 proxy. Desk users never download recordings.
     */
    private function streamRecordingFromS3(string $recording): StreamedResponse|\Illuminate\Http\JsonResponse
    {
        $key = $this->recordings->s3KeyFromId($recording);
        if ($key === null) {
            return Response::json(['Error' => 'Recording not found'], 404);
        }
        if (! $this->gatekeeper->isConfigured()) {
            return Response::json(['Error' => 'Recording archived remotely but gatekeeper is not configured'], 503);
        }

        try {
            $presign = $this->gatekeeper->presign('GET', $key);
            $verify = (bool) config('pbx3_recordings.gatekeeper_http_verify', true);
            $upstream = Http::withOptions(['verify' => $verify, 'stream' => true])
                ->timeout(120)
                ->get($presign['url']);
            if (! $upstream->successful()) {
                return Response::json(['Error' => 'Recording not found in archive'], 404);
            }
        } catch (\Throwable $e) {
            Log::warning('desk recording s3 stream exception', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return Response::json(['Error' => 'Recording archive unavailable'], 503);
        }

        $filename = $this->recordings->filenameFromId($recording) ?? basename($key);

        return response()->stream(function () use ($upstream) {
            $body = $upstream->toPsrResponse()->getBody();
            while (! $body->eof()) {
                echo $body->read(8192);
                if (connection_aborted()) {
                    break;
                }
            }
        }, 200, [
            'Content-Type' => 'audio/wav',
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function cdrIndex(Request $request, CdrIndexService $index)
    {
        [, $ext] = $this->requireDesk();
        $validator = Validator::make($request->all(), [
            'from' => 'sometimes|string|max:32',
            'to' => 'sometimes|string|max:32',
            'limit' => 'sometimes|integer|min:1|max:500',
            'offset' => 'sometimes|integer|min:0',
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $scope = ClusterAccess::expandAliases(
            ClusterAccess::resolveShortuids([(string) $ext->cluster])
        );
        $filters = [
            'from' => $request->input('from'),
            'to' => $request->input('to'),
            'limit' => $request->input('limit'),
            'offset' => $request->input('offset'),
            'accountcodes' => $scope !== [] ? $scope : [(string) $ext->cluster],
            'desk_parties' => array_values(array_filter([
                (string) $ext->pkey,
                (string) ($ext->shortuid ?? ''),
            ])),
        ];

        try {
            return response()->json($this->presentDeskCdr($index->list($filters), $ext), 200);
        } catch (\Throwable $e) {
            Log::error('desk cdr list failed', ['error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function clickToCall(Request $request)
    {
        [, $ext] = $this->requireDesk();
        $validator = Validator::make($request->all(), [
            'number' => ['required', 'string', 'max:32'],
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
        $number = preg_replace('/[\s\-\(\)]+/', '', (string) $request->input('number')) ?? '';
        if (! preg_match('/^\+?[0-9*#]{1,20}$/', $number)) {
            return response()->json(['number' => ['Enter a dialable number.']], 422);
        }

        $live = $this->liveRegistration($ext);
        if (! $live['registered']) {
            return response()->json(['Error' => 'Your desk is not registered'], 409);
        }

        $channelId = trim((string) ($ext->shortuid ?? '')) ?: (string) $ext->pkey;
        $context = cluster_identifier_to_shortuid((string) ($ext->cluster ?? ''))
            ?? trim((string) ($ext->cluster ?? ''));
        if ($context === '') {
            $context = 'internal';
        }
        $clid = (string) ($ext->callerid ?: $ext->pkey);

        try {
            $ami = get_ami_handle();
            $ami->originateCall(
                $number,
                'PJSIP/'.$channelId,
                $context,
                $clid
            );
            $ami->logout();
        } catch (\Throwable $e) {
            return response()->json(['Error' => 'Could not place the call', 'detail' => $e->getMessage()], 502);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Calling your desk first, then '.$number,
        ]);
    }

    public function reboot(PhoneNotify $notify)
    {
        return $this->phoneAction($notify, 'notify');
    }

    public function sync(PhoneNotify $notify)
    {
        return $this->phoneAction($notify, 'sync');
    }

    /**
     * @return array{0: User, 1: Extension}
     */
    private function requireDesk(): array
    {
        $user = request()->user('sanctum') ?? auth('sanctum')->user();
        if (! $user instanceof User || ! $user->canUseMyDesk()) {
            abort(403, 'My desk requires a linked extension');
        }
        $ext = Extension::query()->where('id', $user->extension_id)->first();
        if ($ext === null) {
            abort(409, 'Linked extension is missing');
        }
        if (! $user->isAdminAbility()) {
            $user->assertClusterAllowed((string) $ext->cluster);
        }

        return [$user, $ext];
    }

    private function hasMailbox(Extension $ext): bool
    {
        $box = trim((string) ($ext->dvrvmail ?? ''));

        return $box !== '' && strcasecmp($box, 'None') !== 0;
    }

    /**
     * Desk call history shows dialable extension numbers, not runtime shortuids.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function presentDeskCdr(array $payload, Extension $ext): array
    {
        $aliases = ClusterAccess::expandAliases(
            ClusterAccess::resolveShortuids([(string) $ext->cluster])
        );
        $map = [];
        $query = Extension::query()->select(['pkey', 'shortuid']);
        if ($aliases !== []) {
            $query->whereIn('cluster', $aliases);
        }
        foreach ($query->get() as $row) {
            $pkey = trim((string) ($row->pkey ?? ''));
            $short = trim((string) ($row->shortuid ?? ''));
            if ($pkey === '') {
                continue;
            }
            $map[$pkey] = $pkey;
            if ($short !== '') {
                $map[$short] = $pkey;
            }
        }

        $rows = $payload['rows'] ?? [];
        if (! is_array($rows)) {
            return $payload;
        }
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach (['src', 'dst', 'clid'] as $field) {
                $value = trim((string) ($row[$field] ?? ''));
                if ($value !== '' && isset($map[$value])) {
                    $rows[$i][$field] = $map[$value];
                }
            }
        }
        $payload['rows'] = $rows;

        return $payload;
    }

    private function runtimeKey(Extension $ext): string
    {
        $key = trim((string) ($ext->shortuid ?? ''));

        return $key !== '' ? $key : trim((string) ($ext->pkey ?? ''));
    }

    /**
     * @return array{cfim: ?string, cfbs: ?string, ringdelay: ?string}
     */
    private function readRuntime(Extension $ext): array
    {
        $empty = ['cfim' => null, 'cfbs' => null, 'ringdelay' => null];
        try {
            $ami = get_ami_handle();
            $key = $this->runtimeKey($ext);
            $legacy = (string) ($ext->pkey ?? '');
            $out = [
                'cfim' => $this->astdbGet($ami, 'cfim', $key, $legacy),
                'cfbs' => $this->astdbGet($ami, 'cfbs', $key, $legacy),
                'ringdelay' => $this->astdbGet($ami, 'ringdelay', $key, $legacy),
            ];
            $ami->logout();

            return $out;
        } catch (\Throwable) {
            return $empty;
        }
    }

    private function astdbGet($ami, string $family, string $key, string $legacy): ?string
    {
        $val = $ami->GetDB($family, $key);
        if (($val === null || $val === '') && $legacy !== '' && $legacy !== $key) {
            $val = $ami->GetDB($family, $legacy);
        }

        return ($val === null || $val === '') ? null : (string) $val;
    }

    private function astdbSet($ami, string $family, string $key, mixed $value): void
    {
        $empty = $value === null || $value === '';
        if ($empty) {
            $ami->DelDB($family, $key);
        } else {
            $ami->PutDB($family, $key, (string) $value);
        }
    }

    private function isDnd(Extension $ext, ?string $cfim): bool
    {
        $cfim = trim((string) $cfim);
        if ($cfim === '') {
            return false;
        }
        $short = trim((string) ($ext->shortuid ?? ''));
        $pkey = trim((string) ($ext->pkey ?? ''));

        return $cfim === $short || ($pkey !== '' && $cfim === $pkey);
    }

    /**
     * @return array{registered: bool, ip: string|null}
     */
    private function liveRegistration(Extension $ext): array
    {
        $endpoint = trim((string) ($ext->shortuid ?? '')) ?: trim((string) ($ext->pkey ?? ''));
        try {
            $ami = get_ami_handle();
            $live = pjsip_endpoint_live($ami, $endpoint);
            $ami->logout();
        } catch (\Throwable) {
            return ['registered' => false, 'ip' => null];
        }
        $ip = trim((string) ($live['ip'] ?? ''));
        $ok = $ip !== '' && strcasecmp($ip, 'Unknown') !== 0;

        return ['registered' => $ok, 'ip' => $ok ? $ip : null];
    }

    private function syncSrkTwin(Extension $ext): void
    {
        try {
            $ami = get_ami_handle();
            $key = $this->runtimeKey($ext);
            $twinOn = strtoupper(trim((string) ($ext->celltwin ?? 'OFF'))) === 'ON';
            $cell = trim((string) ($ext->cellphone ?? ''));
            if ($twinOn && $cell !== '') {
                $ami->PutDB('srktwin', $key, $cell);
            } else {
                $ami->DelDB('srktwin', $key);
            }
            $ami->logout();
        } catch (\Throwable $e) {
            Log::warning('desk srktwin sync failed', ['error' => $e->getMessage()]);
        }
    }

    private function streamVoicemail(string $folder, string $msgid, bool $download, bool $markOld)
    {
        [, $ext] = $this->requireDesk();
        if (! $this->hasMailbox($ext)) {
            return response()->json(['Error' => 'This desk has no voicemail box'], 422);
        }
        if (! $this->safeFolder($folder) || ! $this->safeMsgid($msgid)) {
            return response()->json(['Error' => 'Invalid voicemail message'], 422);
        }
        [$path, $err] = $this->mailbox->stageAudio((string) $ext->cluster, (string) $ext->pkey, $folder, $msgid);
        if ($path === null) {
            return response()->json(['Error' => $err ?? 'Voicemail audio not found'], 404);
        }
        if ($markOld && $folder === 'INBOX') {
            $this->mailbox->markOld((string) $ext->cluster, (string) $ext->pkey, $msgid);
        }

        $filename = $msgid.'.'.pathinfo($path, PATHINFO_EXTENSION);
        $headers = ['Content-Type' => 'audio/wav'];
        if ($download) {
            return response()->download($path, $filename, $headers)->deleteFileAfterSend(true);
        }

        return response()->file($path, $headers)->deleteFileAfterSend(true);
    }

    private function assertOwnRecording(string $recording): void
    {
        [, $ext] = $this->requireDesk();
        $rows = $this->recordings->list([
            'tenant' => cluster_identifier_to_shortuid((string) ($ext->cluster ?? '')) ?? (string) $ext->cluster,
        ]);
        foreach ($rows as $row) {
            if ((string) ($row['id'] ?? '') !== $recording) {
                continue;
            }
            if ($this->recordingBelongsToDesk($row, $ext)) {
                return;
            }
        }
        abort(404, 'Recording not found');
    }

    /**
     * MixMonitor files are {epoch}-{tenant}-{calledid}-{clid}.wav, so catalog
     * `extension` is often empty. Match the linked desk on extension, calledid, or caller.
     *
     * @param  array<string, mixed>  $row
     */
    private function recordingBelongsToDesk(array $row, Extension $ext): bool
    {
        $ids = array_values(array_filter([
            trim((string) $ext->pkey),
            trim((string) ($ext->shortuid ?? '')),
        ]));
        if ($ids === []) {
            return false;
        }
        foreach (['extension', 'dnid', 'callerid'] as $field) {
            $hit = trim((string) ($row[$field] ?? ''));
            if ($hit !== '' && in_array($hit, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    private function phoneAction(PhoneNotify $notify, string $action)
    {
        [, $ext] = $this->requireDesk();
        $device = trim((string) ($ext->device ?? ''));
        if (strcasecmp($device, 'WebRTC') === 0 || strcasecmp((string) ($ext->technology ?? ''), 'SIP') !== 0) {
            return response()->json(['Error' => 'Phone notify is only for SIP desks'], 422);
        }
        $live = $this->liveRegistration($ext);
        if (! $live['registered']) {
            return response()->json(['Error' => 'Phone is not registered'], 409);
        }
        $endpoint = trim((string) ($ext->shortuid ?? ''));
        $vendorHint = trim((string) ($ext->handset_label ?? '')) ?: $device;
        [$ok, $err, $out] = $notify->send($action, $endpoint, $vendorHint);
        if (! $ok) {
            return response()->json(['Error' => $err ?? 'Phone notify failed'], 502);
        }

        return response()->json(['ok' => true, 'action' => $action, 'endpoint' => $endpoint, 'detail' => $out]);
    }

    private function safeFolder(string $folder): bool
    {
        return $folder === 'INBOX' || $folder === 'Old';
    }

    private function safeMsgid(string $msgid): bool
    {
        return (bool) preg_match('/^msg[0-9]{4}$/', $msgid);
    }
}
