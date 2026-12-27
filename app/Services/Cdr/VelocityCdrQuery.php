<?php

namespace App\Services\Cdr;

use PDO;

/**
 * Velocity V1 — scanner input over master.db CDR.
 *
 * Window T + high-cost dst prefixes; excludes empty dst and obvious internal shapes.
 * Spec: FLEET_TOLL_FRAUD_VELOCITY_REQUIREMENTS.md § V1 query contract.
 */
final class VelocityCdrQuery
{
    public function __construct(
        private readonly CdrIndexService $index,
    ) {
    }

    /**
     * @param  list<string>|null  $prefixes  null = config PBX3_OPS_VELOCITY_PREFIXES
     * @return array{
     *   available: bool,
     *   path: string,
     *   window_minutes: int,
     *   prefixes: list<string>,
     *   from: string,
     *   total: int,
     *   rows: list<array<string, mixed>>,
     *   by_src: array<string, int>
     * }
     */
    public function candidates(?int $windowMinutes = null, ?array $prefixes = null): array
    {
        $windowMinutes = max(1, $windowMinutes ?? (int) config('pbx3_ops.velocity_window_minutes', 5));
        $includeDefaults = $prefixes === null;
        $prefixes = $this->normalizePrefixes($prefixes ?? $this->configPrefixes());
        $path = $this->index->path();
        $from = date('Y-m-d H:i:s', time() - ($windowMinutes * 60));

        $empty = [
            'available' => false,
            'path' => $path,
            'window_minutes' => $windowMinutes,
            'prefixes' => $prefixes,
            'from' => $from,
            'total' => 0,
            'rows' => [],
            'by_src' => [],
        ];

        if (! $this->index->isAvailable() || $prefixes === []) {
            return $empty;
        }

        $pdo = $this->openReadOnly($path);
        $countryRules = new VelocityCountryRules;
        if ($countryRules->load()) {
            $raw = $this->countryRows($pdo, $from, $prefixes, $countryRules, $includeDefaults);
        } else {
            [$whereSql, $params] = $this->buildWhere($from, $prefixes);

            $sql = 'SELECT calldate, clid, src, dst, dcontext, channel, dstchannel,'
                .' lastapp, duration, billsec, disposition, accountcode, uniqueid, linkedid'
                .' FROM cdr'.$whereSql
                .' ORDER BY calldate ASC, rowid ASC';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $raw = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $rows = [];
        $bySrc = [];
        foreach ($raw as $row) {
            if (array_key_exists('_country_match', $row)) {
                unset($row['_country_match']);
            } elseif ($this->isInternalDst((string) ($row['dst'] ?? ''))) {
                continue;
            }
            $rows[] = $row;
            $src = trim((string) ($row['src'] ?? ''));
            if ($src === '') {
                $src = '(unknown)';
            }
            $bySrc[$src] = ($bySrc[$src] ?? 0) + 1;
        }

        return [
            'available' => true,
            'path' => $path,
            'window_minutes' => $windowMinutes,
            'prefixes' => $prefixes,
            'from' => $from,
            'total' => count($rows),
            'rows' => $rows,
            'by_src' => $bySrc,
        ];
    }

    private function countryRows(PDO $pdo, string $from, array $prefixes, VelocityCountryRules $rules, bool $includeDefaults): array
    {
        $columns = $pdo->query("SELECT name FROM pragma_table_info('cdr')")->fetchAll(PDO::FETCH_COLUMN);
        $extra = '';
        foreach (['dst_normalized', 'dst_normalized_alt', 'dst_tenant'] as $column) {
            if (in_array($column, $columns, true)) {
                $extra .= ', '.$column;
            }
        }
        $stmt = $pdo->prepare(
            'SELECT calldate, clid, src, dst, dcontext, channel, dstchannel,'
            .' lastapp, duration, billsec, disposition, accountcode, uniqueid, linkedid'.$extra
            .' FROM cdr WHERE calldate >= :from ORDER BY calldate ASC, rowid ASC'
        );
        $stmt->execute(['from' => $from]);

        $out = [];
        $cache = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $dst = (string) ($row['dst'] ?? '');
            $tenant = $rules->tenant($row);
            if ($tenant === null) {
                if (trim($dst) === '') {
                    continue;
                }
                foreach ($prefixes as $prefix) {
                    $prefix = (string) $prefix;
                    if (strncasecmp($dst, $prefix, strlen($prefix)) === 0) {
                        $out[] = $row;
                        break;
                    }
                }

                continue;
            }

            $key = (string) $tenant->shortuid;
            if (! isset($cache[$key])) {
                $cache[$key] = $rules->rules($tenant, $prefixes, $includeDefaults);
            }
            $rule = $cache[$key];
            $allowed = \App\Http\Controllers\AllowedNumbersController::list($tenant);
            $normalized = trim((string) ($row['dst_normalized'] ?? ''));
            $alternate = trim((string) ($row['dst_normalized_alt'] ?? ''));
            $recorded = trim((string) ($row['dst_tenant'] ?? '')) !== '';

            if ($normalized !== '' || $alternate !== '') {
                $normalizedRisk = ! in_array($normalized, $allowed, true)
                    && VelocityCountryRules::matches($normalized, $rule['normalized']);
                $alternateRisk = ! in_array($alternate, $allowed, true)
                    && VelocityCountryRules::matches($alternate, $rule['normalized']);
                if ($normalizedRisk || $alternateRisk) {
                    $row['_country_match'] = true;
                    $out[] = $row;
                }

                continue;
            }

            // CAGI recorded this outbound call as an emergency, service or intersite call,
            // or could not derive a normalized destination.
            if ($recorded) {
                if (! $this->isInternalDst($dst) && VelocityCountryRules::matches($dst, $rule['literal'])) {
                    $row['_country_match'] = true;
                    $out[] = $row;
                }

                continue;
            }

            // Older CDRs and calls recorded before the CDR migration.
            if ($this->isInternalDst($dst)) {
                continue;
            }
            $derived = $rules->fallback($tenant, trim($dst));
            if ($derived !== null && in_array($derived, $allowed, true)) {
                continue;
            }
            $matched = $derived !== null
                ? VelocityCountryRules::matches($derived, $rule['normalized'])
                : VelocityCountryRules::matches($dst, $rule['literal']);
            if ($matched) {
                $row['_country_match'] = true;
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function configPrefixes(): array
    {
        $raw = (string) config('pbx3_ops.velocity_prefixes', '');

        return $this->normalizePrefixes(preg_split('/\s*,\s*/', $raw) ?: []);
    }

    /**
     * @param  list<string>|array<int, mixed>  $prefixes
     * @return list<string>
     */
    private function normalizePrefixes(array $prefixes): array
    {
        $out = [];
        foreach ($prefixes as $p) {
            $p = trim((string) $p);
            if ($p !== '') {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * @param  list<string>  $prefixes
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildWhere(string $from, array $prefixes): array
    {
        $params = ['from' => $from];
        $prefixClauses = [];
        foreach ($prefixes as $i => $prefix) {
            $key = 'p'.$i;
            // Escape LIKE metacharacters in the prefix itself; append % for prefix match.
            $prefixClauses[] = 'dst LIKE :'.$key.' ESCAPE \'\\\'';
            $params[$key] = $this->escapeLike($prefix).'%';
        }

        $where = ' WHERE calldate >= :from'
            .' AND dst IS NOT NULL AND TRIM(dst) != \'\''
            .' AND ('.implode(' OR ', $prefixClauses).')';

        return [$where, $params];
    }

    /**
     * Heuristic: shortuid-only / local extension shapes — not premium PSTN.
     * Documented for V2; keep conservative (false negatives OK for V1).
     */
    public function isInternalDst(string $dst): bool
    {
        $dst = trim($dst);
        if ($dst === '') {
            return true;
        }
        // 3–6 digit local / shortuid-style (no + or trunk digits)
        if (preg_match('/^\d{3,6}$/', $dst) === 1) {
            return true;
        }
        // Pure alphabetic / shortuid tokens
        if (preg_match('/^[a-z][a-z0-9]{4,7}$/i', $dst) === 1) {
            return true;
        }
        // PBX3 shortuids are 6 chars and may start with a digit.
        if (preg_match('/^(?=.*[a-z])[0-9bcdfghjkmnpqrstvwxyz]{6}$/i', $dst) === 1) {
            return true;
        }

        return false;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function openReadOnly(string $path): PDO
    {
        $uri = 'file:'.$path.'?mode=ro';

        try {
            $pdo = new PDO('sqlite:'.$uri, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException) {
            $pdo = new PDO('sqlite:'.$path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA query_only = ON');
        }
        $pdo->exec('PRAGMA busy_timeout = 3000');

        return $pdo;
    }
}
