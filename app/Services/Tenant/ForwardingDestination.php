<?php

namespace App\Services\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Normalize newly saved external destinations using the owning tenant's country. */
final class ForwardingDestination
{
    public static function tenant($cluster): ?object
    {
        $cluster = (string) $cluster;
        if ($cluster === '' || ! Schema::hasTable('cluster') || ! Schema::hasColumn('cluster', 'serving_country')) {
            return null;
        }
        $t = DB::table('cluster')->where('shortuid', $cluster)->first()
            ?? DB::table('cluster')->where('pkey', $cluster)->first();

        return $t && (string) ($t->serving_country ?? '') !== '' ? $t : null;
    }

    public static function aliases(object $tenant): array
    {
        return array_values(array_unique(array_filter([(string) $tenant->shortuid, (string) $tenant->pkey], fn ($v) => $v !== '')));
    }

    public static function match(string $pattern, string $number): bool
    {
        if ($pattern === '') {
            return false;
        }
        if ($pattern[0] !== '_') {
            return $pattern === $number;
        }
        $p = substr($pattern, 1);
        $re = '';
        for ($i = 0, $n = strlen($p); $i < $n; $i++) {
            $c = $p[$i];
            if ($c === '.') {
                $re .= '.+';
                break;
            } elseif ($c === '!') {
                $re .= '.*';
                break;
            } elseif ($c === '[') {
                $end = strpos($p, ']', $i + 1);
                if ($end === false) {
                    return false;
                }
                $set = substr($p, $i + 1, $end - $i - 1);
                if (! preg_match('/^[0-9A-Za-z*#+-]+$/D', $set)) {
                    return false;
                }
                $re .= '['.$set.']';
                $i = $end;
            } elseif ($c === 'X' || $c === 'x') {
                $re .= '[0-9]';
            } elseif ($c === 'Z' || $c === 'z') {
                $re .= '[1-9]';
            } elseif ($c === 'N' || $c === 'n') {
                $re .= '[2-9]';
            } else {
                $re .= preg_quote($c, '/');
            }
        }

        return preg_match('/^'.$re.'$/D', $number) === 1;
    }

    private static function build(string $cc, string $rest): ?string
    {
        if (! preg_match('/^[0-9]+$/D', $rest)) {
            return null;
        }
        $digits = $cc.$rest;
        if (! preg_match('/^[1-9][0-9]{1,14}$/D', $digits)) {
            return null;
        }

        return '+'.$digits;
    }

    public static function derive(object $tenant, string $number): ?string
    {
        $clean = '';
        $number = trim($number);
        for ($i = 0, $n = strlen($number); $i < $n; $i++) {
            $c = $number[$i];
            if (($c >= '0' && $c <= '9') || ($c === '+' && $i === 0)) {
                $clean .= $c;
            } elseif (! str_contains(' -().', $c)) {
                return null;
            }
        }
        if ($clean === '') {
            return null;
        }
        if ($clean[0] === '+') {
            return self::build('', substr($clean, 1));
        }
        $len = strlen($clean);
        if ($len <= 6) {
            return null;
        }

        $cc = (string) ($tenant->countrycode ?? '');
        if (! preg_match('/^[1-9][0-9]{0,2}$/D', $cc)) {
            return null;
        }
        $custom = (string) $tenant->serving_country === 'CUSTOM';
        if ($custom) {
            $prefixes = (string) ($tenant->serving_country_prefixes ?? '');
            if (! str_contains($prefixes, ':')) {
                return null;
            }
            [$idd, $national] = explode(':', $prefixes, 2);
            if ($idd === '') {
                return null;
            }
        } else {
            $idd = $cc === '1' ? '011' : ($cc === '7' ? '810' : '00');
            $national = $cc === '1' ? '1' : '0';
        }

        if ($cc === '1' && $national === '1') {
            if (str_starts_with($clean, $idd)) {
                return self::build('', substr($clean, strlen($idd)));
            }
            if ($len === 10 && $clean[0] >= '2') {
                return self::build($cc, $clean);
            }
            if ($len === 11 && $clean[0] === '1' && $clean[1] >= '2') {
                return self::build('', $clean);
            }

            return null;
        }
        if (! $custom && $cc === '7') {
            if (str_starts_with($clean, '810')) {
                return self::build('', substr($clean, 3));
            }
            if ($len === 11 && $clean[0] === '8') {
                return self::build($cc, substr($clean, 1));
            }
            if ($len === 11 && $clean[0] === '7') {
                return self::build('', $clean);
            }
            if ($len === 10 && $clean[0] !== '0') {
                return self::build($cc, $clean);
            }

            return null;
        }
        if (str_starts_with($clean, $idd)) {
            return self::build('', substr($clean, strlen($idd)));
        }

        $min = 4;
        $max = 14;
        $closed = false;
        if ($custom) {
            $max = 15 - strlen($cc);
            $closed = $national === '';
        } else {
            $ranges = [
                '44' => [8, 10, false], '353' => [6, 9, false],
                '33' => [9, 9, false], '31' => [9, 9, false],
                '49' => [4, 13, false], '34' => [9, 9, true],
                '39' => [5, 11, true], '45' => [8, 8, true], '47' => [8, 8, true],
                '351' => [8, 9, true], '48' => [8, 9, true], '420' => [8, 9, true],
                '30' => [8, 9, true], '65' => [8, 9, true], '852' => [8, 9, true],
            ];
            if (isset($ranges[$cc])) {
                [$min, $max, $closed] = $ranges[$cc];
            }
        }

        if ($closed) {
            if ($len >= $min && $len <= $max) {
                return self::build($cc, $clean);
            }
        } elseif (str_starts_with($clean, $national)) {
            $rest = substr($clean, strlen($national));
            if (strlen($rest) >= $min && strlen($rest) <= $max && ($custom || $rest[0] !== '0')) {
                return self::build($cc, $rest);
            }

            return null;
        }

        $known = ['44', '353', '33', '31', '49', '34', '39', '45', '47', '351', '48', '420', '30', '65', '852'];
        if (str_starts_with($clean, $cc) && $len > strlen($cc) && ($custom || in_array($cc, $known, true))) {
            $rest = substr($clean, strlen($cc));
            if (strlen($rest) >= $min && strlen($rest) <= $max && ($custom || $closed || $rest[0] !== '0')) {
                return self::build('', $clean);
            }
        }

        return null;
    }

    public static function normalize($cluster, $value)
    {
        if (! is_string($value) && ! is_int($value)) {
            return $value;
        }
        $v = trim((string) $value);
        if ($v === '' || strcasecmp($v, 'None') === 0) {
            return $value;
        }
        $tenant = self::tenant($cluster);
        if ($tenant === null) {
            return $value;
        }

        $aliases = self::aliases($tenant);
        foreach (['ipphone', 'queue', 'ivrmenu', 'greeting', 'conference'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $cols = Schema::getColumnListing($table);
            if (! in_array('cluster', $cols, true) || ! in_array('pkey', $cols, true)) {
                continue;
            }
            $q = DB::table($table)->whereIn('cluster', $aliases)->where(function ($q) use ($v, $cols) {
                $q->where('pkey', $v);
                if (in_array('shortuid', $cols, true)) {
                    $q->orWhere('shortuid', $v);
                }
            });
            if ($q->exists()) {
                return $value;
            }
        }
        if ($v === (string) $tenant->pkey || $v === (string) $tenant->shortuid) {
            return $value;
        }

        $derived = self::derive($tenant, $v);
        if ($derived !== null) {
            return $derived;
        }

        $area = (string) ($tenant->localarea ?? '');
        $plan = (string) ($tenant->localdplan ?? '');
        if (preg_match('/^[0-9]+$/D', $area) && preg_match('/^[0-9]+$/D', $v) && self::match($plan, $v)) {
            $derived = self::derive($tenant, $area.$v);
            if ($derived !== null) {
                return $derived;
            }
            $prefixes = (string) ($tenant->serving_country_prefixes ?? '');
            $national = str_contains($prefixes, ':') ? explode(':', $prefixes, 2)[1] : ((string) $tenant->countrycode === '1' ? '1' : '0');
            if ($national !== '' && ! str_starts_with($area, $national)) {
                $derived = self::derive($tenant, $national.$area.$v);
                if ($derived !== null) {
                    return $derived;
                }
            }
        }

        return $value;
    }

    public static function fields(Model $model): array
    {
        switch ($model->getTable()) {
            case 'ipphone':
                return ['cellphone'];
            case 'queue':
                return ['members', 'outcome', 'divert'];
            case 'ivrmenu':
                $f = ['timeout'];
                for ($i = 0; $i <= 11; $i++) {
                    $f[] = 'option'.$i;
                }

                return $f;
            case 'inroutes':
                return ['openroute', 'closeroute', 'entry_dest'];
            case 'route_profile_line':
                return ['destination'];
        }

        return [];
    }

    /** Normalize changed fields only; unchanged stored values remain as they were. */
    public static function model(Model $model): void
    {
        if ($model instanceof \App\Models\RouteProfileLine && $model->preserveDestination) {
            return;
        }
        $fields = self::fields($model);
        $changed = [];
        foreach ($fields as $f) {
            if (array_key_exists($f, $model->getAttributes()) && (! $model->exists || $model->isDirty($f))) {
                $changed[] = $f;
            }
        }
        if ($changed === []) {
            return;
        }
        $cluster = (string) $model->getAttribute('cluster');
        if (self::tenant($cluster) === null) {
            return;
        }
        foreach ($changed as $f) {
            $value = $model->getAttribute($f);
            if ($model->getTable() === 'queue' && $f === 'members' && is_string($value)) {
                $old = $model->exists
                    ? (preg_split('/\s+/', trim((string) $model->getOriginal('members')), -1, PREG_SPLIT_NO_EMPTY) ?: [])
                    : [];
                $parts = preg_split('/(\s+)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
                foreach ($parts as $i => $part) {
                    if ($part === '' || preg_match('/^\s+$/', $part) || in_array($part, $old, true)) {
                        continue;
                    }
                    $parts[$i] = self::normalize($cluster, $part);
                }
                $model->setAttribute($f, implode('', $parts));
            } else {
                $model->setAttribute($f, self::normalize($cluster, $value));
            }
        }
    }

    /** Normalize a runtime forwarding value, preserving an unchanged existing value. */
    public static function runtime($ami, string $family, string $key, string $legacy, $cluster, $value)
    {
        if ($value === null || $value === '' || self::tenant($cluster) === null) {
            return $value;
        }
        $current = $ami->GetDB($family, $key);
        if (($current === null || $current === '') && $legacy !== '' && $legacy !== $key) {
            $current = $ami->GetDB($family, $legacy);
        }
        if ((string) $current === (string) $value) {
            return $value;
        }

        return self::normalize($cluster, $value);
    }
}
