<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Asterisk config files in /etc/asterisk: list, view, edit.
 * Read-only list is hardcoded (see DATA_DRIVEN_LIST_POLICY_PROJECT.md for future data-driven approach).
 */
class AsteriskFileController extends Controller
{
    /** Filenames that are view-only (not editable) in the UI. */
    public const READONLY_FILES = [
        'extensions.conf',
        'extensions_presets.conf',
        'extensions_withhold_clid.conf',
        'features_applicationmap.conf',
        'features_featuremap.conf',
        'features.conf',
        'features_general.conf',
        'http.conf',
        'iax.conf',
        'iax_header.conf',
        'iax_localnet_header.conf',
        'iax_ready_trunks.conf',
        'iax_registrations.conf',
        'indications.conf',
        'manager.conf',
        'modules.conf',
        'pjsip.conf',
        'pjsip_anonymous.conf',
        'pjsip_globals.conf',
        'pjsip_notify.conf',
        'pjsip_ready_phones.conf',
        'pjsip_ready_trunks.conf',
        'pjsip_ready_webrtc.conf',
        'pjsip_transport.conf',
        'queues.conf',
        'queues_header.conf',
        'ready_parks.conf',
        'ready_queues.conf',
        'res_parking.conf',
        'vmail_header.conf',
        'vmail_layout.conf',
        'voicemail.conf',
    ];

    public static function isReadonly(string $filename): bool
    {
        return in_array($filename, self::READONLY_FILES, true);
    }

    private const ASTERISK_DIR = '/etc/asterisk';

    /** Safe filename: letters, numbers, underscore, hyphen, dot only (no path traversal). */
    private static function isValidFilename(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..'
            && preg_match('/^[a-zA-Z0-9_.-]+$/', $name) === 1;
    }

    /**
     * List files in /etc/asterisk with readonly flag.
     */
    public function index()
    {
        [$output, $err] = pbx3_request_syscmd('ls -1 ' . self::ASTERISK_DIR . ' 2>/dev/null');
        if ($err !== null) {
            return response()->json(['message' => 'Failed to list Asterisk directory', 'detail' => $err], 502);
        }
        $lines = array_filter(preg_split('/\r?\n/', $output ?? ''));
        $files = [];
        foreach ($lines as $line) {
            $name = trim($line);
            if (!self::isValidFilename($name)) {
                continue;
            }
            $files[] = [
                'filename' => $name,
                'readonly' => self::isReadonly($name),
            ];
        }
        sort($files);
        return response()->json(['files' => $files], 200);
    }

    /**
     * Get contents of one file and readonly flag.
     */
    public function show(string $filename)
    {
        if (!self::isValidFilename($filename)) {
            return response()->json(['message' => 'Invalid filename'], 422);
        }
        $path = self::ASTERISK_DIR . '/' . $filename;
        [$output, $err] = pbx3_request_syscmd('cat ' . escapeshellarg($path) . ' 2>/dev/null');
        if ($err !== null) {
            return response()->json(['message' => 'Failed to read file', 'detail' => $err], 502);
        }
        $readonly = self::isReadonly($filename);
        return response()->json([
            'filename' => $filename,
            'content' => $output ?? '',
            'readonly' => $readonly,
        ], 200);
    }

    /**
     * Save file contents. Rejects if file is in readonly list.
     */
    public function update(Request $request, string $filename)
    {
        if (!self::isValidFilename($filename)) {
            return response()->json(['message' => 'Invalid filename'], 422);
        }
        if (self::isReadonly($filename)) {
            return response()->json(['message' => 'This file is read-only and cannot be edited'], 403);
        }
        $content = $request->input('content');
        if ($content === null) {
            return response()->json(['message' => 'content is required'], 422);
        }
        $tmpName = 'astfile_' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $filename) . '_' . time();
        $tmpPath = '/tmp/' . $tmpName;
        $written = @file_put_contents($tmpPath, $content);
        if ($written === false) {
            return response()->json(['message' => 'Failed to write temporary file'], 500);
        }
        $path = self::ASTERISK_DIR . '/' . $filename;
        [$response, $err] = pbx3_request_syscmd('/bin/mv ' . escapeshellarg($tmpPath) . ' ' . escapeshellarg($path));
        if ($err !== null) {
            @unlink($tmpPath);
            Log::error("AsteriskFileController: failed to move file via syshelper: $err");
            return response()->json(['message' => 'Save failed', 'detail' => $err], 502);
        }
        pbx3_request_syscmd('/usr/bin/dos2unix ' . escapeshellarg($path) . ' 2>/dev/null');
        pbx3_request_syscmd('/bin/chown root:asterisk ' . escapeshellarg($path) . ' 2>/dev/null');
        pbx3_request_syscmd('/bin/chmod 640 ' . escapeshellarg($path) . ' 2>/dev/null');
        set_commit_dirty();
        return response()->json(['message' => 'Updated'], 200);
    }
}
