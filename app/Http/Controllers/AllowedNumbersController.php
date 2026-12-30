<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\Tenant\ForwardingDestination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** One tenant-wide list of complete phone numbers exempt from CoS and velocity rules. */
class AllowedNumbersController extends Controller
{
    public function show(Tenant $tenant)
    {
        return response()->json($this->payload($tenant));
    }

    public function update(Request $request, Tenant $tenant)
    {
        if (! $this->available($tenant)) {
            return response()->json([
                'message' => 'Allowed numbers require a tenant with a serving country and an upgraded instance database.',
            ], 409);
        }
        if (! $request->exists('numbers')) {
            return $this->error('Provide the list of allowed numbers.');
        }

        try {
            $numbers = self::parse((object) $tenant->getAttributes(), $request->input('numbers'));
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        $before = (string) ($tenant->getAttribute('allowed_numbers') ?? '');
        $after = implode(' ', $numbers);
        if ($before !== $after) {
            $changes = ['allowed_numbers' => $after];
            $actor = $request->user();
            $who = $actor !== null ? (string) ($actor->email ?? $actor->id) : 'fleet';
            if (Schema::hasColumn('cluster', 'z_updater')) {
                $changes['z_updater'] = $who;
            }
            if (Schema::hasColumn('cluster', 'z_updated')) {
                $changes['z_updated'] = gmdate('Y-m-d H:i:s');
            }
            DB::table('cluster')->where('id', $tenant->id)->update($changes);
            set_commit_dirty();
            Log::info('Tenant allowed numbers changed', [
                'tenant' => (string) $tenant->shortuid,
                'actor' => $who,
                'before' => $before,
                'after' => $after,
            ]);
            $tenant->refresh();
        }

        return response()->json($this->payload($tenant));
    }

    /** @return list<string> */
    public static function list(object $tenant): array
    {
        return preg_split('/\s+/', trim((string) ($tenant->allowed_numbers ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> */
    public static function parse(object $tenant, mixed $input): array
    {
        if ($input === null) {
            return [];
        }
        if (is_string($input)) {
            if (strlen($input) > 100000) {
                throw new \InvalidArgumentException('The allowed numbers list is too long.');
            }
            $input = preg_split('/[\r\n,;]+/', $input) ?: [];
        }
        if (! is_array($input)) {
            throw new \InvalidArgumentException('Enter one complete phone number per line.');
        }

        $numbers = [];
        foreach ($input as $entry) {
            if (! is_string($entry)) {
                throw new \InvalidArgumentException('Enter one complete phone number per line.');
            }
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $normalized = null;
            if (strlen($entry) <= 64 && preg_match('/^\+?[0-9 ().-]+$/D', $entry)) {
                $normalized = ForwardingDestination::derive($tenant, $entry);
            }
            if ($normalized === null || ! self::complete($normalized)) {
                throw new \InvalidArgumentException(
                    '"'.mb_substr($entry, 0, 64).'" is not a complete phone number. Enter one complete number per line, preferably in +E.164 format.'
                );
            }
            $numbers[$normalized] = true;
            if (count($numbers) > 1000) {
                throw new \InvalidArgumentException('A tenant can have up to 1000 allowed numbers.');
            }
        }

        return array_map('strval', array_keys($numbers));
    }

    private static function complete(string $number): bool
    {
        if (! preg_match('/^\+[1-9][0-9]{6,14}$/D', $number)) {
            return false;
        }
        $digits = substr($number, 1);
        if ($digits[0] === '1') {
            return preg_match('/^1[2-9][0-9]{9}$/D', $digits) === 1;
        }
        // National number lengths for the supported country presets.
        $lengths = [
            '353' => [6, 10],
            '44' => [8, 10],
            '33' => [9, 9],
            '31' => [8, 9],
            '49' => [5, 13],
        ];
        foreach ($lengths as $cc => [$min, $max]) {
            $cc = (string) $cc;
            if (str_starts_with($digits, $cc)) {
                $len = strlen($digits) - strlen($cc);

                return $len >= $min && $len <= $max;
            }
        }

        return true;
    }

    private function available(Tenant $tenant): bool
    {
        return trim((string) ($tenant->getAttribute('serving_country') ?? '')) !== ''
            && array_key_exists('allowed_numbers', $tenant->getAttributes());
    }

    private function payload(Tenant $tenant): array
    {
        return [
            'available' => $this->available($tenant),
            'numbers' => self::list((object) $tenant->getAttributes()),
        ];
    }

    private function error(string $message)
    {
        return response()->json(['message' => $message, 'errors' => ['numbers' => [$message]]], 422);
    }
}
