<?php

namespace App\Services;

use App\Services\Fleet\FleetPostureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CosTrunkWarnings
{
    public static function validationError(string $value): ?string
    {
        if (strlen($value) > 1023) {
            return 'CoS mappings and service codes must be at most 1023 bytes.';
        }
        $seen = [];
        foreach (preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('/^([0-9*#]{1,32})=\+[1-9][0-9]{1,14}$/D', $token, $m)) {
                $key = $m[1];
            } elseif (preg_match('/^[0-9*#]{2,6}$/D', $token) && preg_match('/[0-9]/', $token)) {
                $key = $token;
            } else {
                return "Invalid entry '$token'. Use an exact mapping such as 5551234=+4419245551234 or a short service code such as 101.";
            }
            if (isset($seen[$key])) {
                return "Duplicate entry for '$key'.";
            }
            $seen[$key] = true;
        }
        return null;
    }

    public function forTrunk(object|array $trunk, ?bool $fleet = null): ?string
    {
        $t = (array) $trunk;
        $fleet ??= app(FleetPostureService::class)->isFleetNode();
        $pkey = (string) ($t['pkey'] ?? '');
        $peer = (string) (($t['peername'] ?? '') ?: ($t['description'] ?? ''));
        $technology = (string) ($t['technology'] ?? 'SIP');

        if (strtoupper((string) ($t['active'] ?? 'YES')) !== 'YES') {
            return null;
        }
        if (in_array($technology, ['SailToSail', 'InterSARK'], true)
            || str_starts_with($pkey, 'SbcSiteOut') || $pkey === 'SiteRing'
            || str_starts_with($peer, 'SbcSiteOut') || $peer === 'SiteRing') {
            return null;
        }

        $transform = trim((string) ($t['transform'] ?? ''));
        $producesPlus = false;
        foreach (preg_split('/\s+/', $transform, -1, PREG_SPLIT_NO_EMPTY) as $pair) {
            $parts = explode(':', $pair, 2);
            if (isset($parts[1]) && str_starts_with($parts[1], '+')) {
                $producesPlus = true;
                break;
            }
        }
        if ($producesPlus) {
            return null;
        }

        $name = $pkey !== '' ? "Trunk '$pkey'" : 'This trunk';
        if ($fleet) {
            return "$name does not convert outbound numbers to +E.164. When Class of Service is enabled, fleet calls that do not produce +E.164 are denied, except emergency calls and registered service codes.";
        }
        return "$name does not convert outbound numbers to +E.164. When Class of Service is enabled, the PBX will derive a separate +E.164 number using the tenant's country. Calls that cannot be converted are denied unless you add a CoS mapping or a non-emergency service code.";
    }

    public function all(): array
    {
        if (! Schema::hasTable('trunks') || ! Schema::hasTable('globals')) {
            return [];
        }
        $cos = DB::table('globals')->where('pkey', 'global')->value('cosstart');
        if (strtoupper((string) $cos) === 'OFF') {
            return [];
        }
        $fleet = app(FleetPostureService::class)->isFleetNode();
        $warnings = [];
        foreach (DB::table('trunks')->orderBy('pkey')->get() as $trunk) {
            $warning = $this->forTrunk($trunk, $fleet);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
        }
        return $warnings;
    }
}
