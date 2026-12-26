<?php

namespace App\Services\Cdr;

use App\Support\SiteTimezone;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Phase 6: read Asterisk cdr_sqlite3_custom master.db (search HoR).
 * calldate is UTC at rest; day buckets / date filters use site TZ.
 */
class CdrIndexService
{
    public function path(): string
    {
        return (string) config('pbx3_cdr.sqlite_path', '/var/log/asterisk/master.db');
    }

    public function isAvailable(): bool
    {
        $path = $this->path();

        return is_file($path) && is_readable($path);
    }

    /**
     * @param  array{
     *   from?: string|null,
     *   to?: string|null,
     *   search?: string|null,
     *   accountcode?: string|null,
     *   accountcodes?: list<string>|null,
     *   disposition?: string|null,
     *   desk_parties?: list<string>|null,
     *   limit?: int|null,
     *   offset?: int|null
     * }  $filters
     * @return array{
     *   available: bool,
     *   path: string,
     *   timezone: string,
     *   total: int,
     *   limit: int,
     *   offset: int,
     *   rows: list<array<string, mixed>>
     * }
     */
    public function list(array $filters = []): array
    {
        $path = $this->path();
        $timezone = SiteTimezone::id();
        $limit = max(1, min(
            (int) ($filters['limit'] ?? config('pbx3_cdr.default_limit', 100)),
            (int) config('pbx3_cdr.max_limit', 500)
        ));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        if (! $this->isAvailable()) {
            return [
                'available' => false,
                'path' => $path,
                'timezone' => $timezone,
                'total' => 0,
                'limit' => $limit,
                'offset' => $offset,
                'rows' => [],
            ];
        }

        $pdo = $this->openReadOnly();

        [$whereSql, $params] = $this->buildWhere($filters);

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM cdr'.$whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = 'SELECT * FROM cdr'.$whereSql
            .' ORDER BY calldate DESC, rowid DESC'
            .' LIMIT '.$limit.' OFFSET '.$offset;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'available' => true,
            'path' => $path,
            'timezone' => $timezone,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => array_map([$this, 'normalizeRow'], $rows),
        ];
    }

    /**
     * Hourly call volume for the last 24 hours (Home pulse).
     *
     * @param  array{
     *   accountcode?: string|null,
     *   accountcodes?: list<string>|null
     * }  $filters
     * @return array{
     *   available: bool,
     *   timezone: string,
     *   labels: list<string>,
     *   answered: list<int>,
     *   other: list<int>,
     *   inbound_answered: list<int>,
     *   inbound_other: list<int>
     * }
     */
    public function volumeLast24h(array $filters = []): array
    {
        $timezone = SiteTimezone::id();
        $empty = [
            'available' => false,
            'timezone' => $timezone,
            'labels' => [],
            'answered' => [],
            'other' => [],
            'inbound_answered' => [],
            'inbound_other' => [],
        ];

        if (! $this->isAvailable()) {
            return $empty;
        }

        $utc = new DateTimeZone('UTC');
        $site = SiteTimezone::zone();
        $now = new DateTimeImmutable('now', $utc);
        $startHour = $now->setTime((int) $now->format('H'), 0, 0)->modify('-23 hours');
        $startBound = $startHour->format('Y-m-d H:i:s');

        $aggFilters = array_merge($filters, [
            'from' => $startBound,
        ]);

        $direction = new CdrDirectionClassifier;
        $byBucket = [];
        foreach ($this->homeOriginRows($aggFilters) as $row) {
            $bucket = substr((string) ($row['calldate'] ?? ''), 0, 13).':00:00';
            if (! isset($byBucket[$bucket])) {
                $byBucket[$bucket] = [
                    'answered' => 0,
                    'other' => 0,
                    'inbound_answered' => 0,
                    'inbound_other' => 0,
                ];
            }
            $answered = strtoupper((string) ($row['disposition'] ?? '')) === 'ANSWERED';
            if ($answered) {
                $byBucket[$bucket]['answered']++;
            } else {
                $byBucket[$bucket]['other']++;
            }
            if ($direction->direction($row['channel'] ?? '', $row['dstchannel'] ?? '') === 'inbound') {
                if ($answered) {
                    $byBucket[$bucket]['inbound_answered']++;
                } else {
                    $byBucket[$bucket]['inbound_other']++;
                }
            }
        }

        $labels = [];
        $answered = [];
        $other = [];
        $inboundAnswered = [];
        $inboundOther = [];
        for ($i = 0; $i < 24; $i++) {
            $hour = $startHour->modify('+'.$i.' hours');
            $key = $hour->format('Y-m-d H:00:00');
            $labels[] = $hour->setTimezone($site)->format('H:00');
            $answered[] = (int) ($byBucket[$key]['answered'] ?? 0);
            $other[] = (int) ($byBucket[$key]['other'] ?? 0);
            $inboundAnswered[] = (int) ($byBucket[$key]['inbound_answered'] ?? 0);
            $inboundOther[] = (int) ($byBucket[$key]['inbound_other'] ?? 0);
        }

        return [
            'available' => true,
            'timezone' => $timezone,
            'labels' => $labels,
            'answered' => $answered,
            'other' => $other,
            'inbound_answered' => $inboundAnswered,
            'inbound_other' => $inboundOther,
        ];
    }

    /**
     * Disposition buckets for calls since site-local midnight (Home pulse).
     * Compared against UTC calldate strings.
     *
     * @param  array{
     *   accountcode?: string|null,
     *   accountcodes?: list<string>|null
     * }  $filters
     * @return array{
     *   available: bool,
     *   timezone: string,
     *   answered: int,
     *   no_answer: int,
     *   busy: int,
     *   failed: int,
     *   other: int,
     *   inbound: array{answered: int, no_answer: int, busy: int, failed: int, other: int}
     * }
     */
    public function outcomeToday(array $filters = []): array
    {
        $timezone = SiteTimezone::id();
        $emptyDisp = $this->emptyDispositionCounts();
        $empty = array_merge([
            'available' => false,
            'timezone' => $timezone,
        ], $emptyDisp, [
            'inbound' => $emptyDisp,
        ]);

        if (! $this->isAvailable()) {
            return $empty;
        }

        $aggFilters = array_merge($filters, [
            'from' => SiteTimezone::todayStartUtc(),
        ]);

        $direction = new CdrDirectionClassifier;
        $out = array_merge([
            'available' => true,
            'timezone' => $timezone,
        ], $emptyDisp, [
            'inbound' => $emptyDisp,
        ]);

        foreach ($this->homeOriginRows($aggFilters) as $row) {
            $this->bumpDisposition($out, (string) ($row['disposition'] ?? ''));
            if ($direction->direction($row['channel'] ?? '', $row['dstchannel'] ?? '') === 'inbound') {
                $this->bumpDisposition($out['inbound'], (string) ($row['disposition'] ?? ''));
            }
        }

        return $out;
    }

    /**
     * Home calls today by direction (inbound / internal / outbound).
     *
     * @param  array{
     *   accountcode?: string|null,
     *   accountcodes?: list<string>|null
     * }  $filters
     * @return array{
     *   available: bool,
     *   timezone: string,
     *   inbound: int,
     *   internal: int,
     *   outbound: int,
     *   total: int
     * }
     */
    public function directionToday(array $filters = []): array
    {
        $timezone = SiteTimezone::id();
        $empty = [
            'available' => false,
            'timezone' => $timezone,
            'inbound' => 0,
            'internal' => 0,
            'outbound' => 0,
            'total' => 0,
        ];

        if (! $this->isAvailable()) {
            return $empty;
        }

        $aggFilters = array_merge($filters, [
            'from' => SiteTimezone::todayStartUtc(),
        ]);

        $classifier = new CdrDirectionClassifier;
        $out = [
            'available' => true,
            'timezone' => $timezone,
            'inbound' => 0,
            'internal' => 0,
            'outbound' => 0,
            'total' => 0,
        ];

        foreach ($this->homeOriginRows($aggFilters) as $row) {
            $bucket = $classifier->direction($row['channel'] ?? '', $row['dstchannel'] ?? '');
            $out[$bucket]++;
            $out['total']++;
        }

        return $out;
    }

    /**
     * Where outbound calls went today (Home dest pie).
     *
     * Buckets: internal / high_cost / international / domestic.
     *
     * @param  array{
     *   accountcode?: string|null,
     *   accountcodes?: list<string>|null
     * }  $filters
     * @return array{
     *   available: bool,
     *   timezone: string,
     *   home_country_code: string,
     *   internal: int,
     *   high_cost: int,
     *   international: int,
     *   domestic: int,
     *   empty: int,
     *   total: int
     * }
     */
    public function destWhereToday(array $filters = []): array
    {
        $timezone = SiteTimezone::id();
        $home = preg_replace('/\D+/', '', (string) config('pbx3_cdr.home_country_code', '44')) ?: '44';
        $empty = [
            'available' => false,
            'timezone' => $timezone,
            'home_country_code' => $home,
            'internal' => 0,
            'high_cost' => 0,
            'international' => 0,
            'domestic' => 0,
            'empty' => 0,
            'total' => 0,
        ];

        if (! $this->isAvailable()) {
            return $empty;
        }

        $aggFilters = array_merge($filters, [
            'from' => SiteTimezone::todayStartUtc(),
        ]);

        $direction = new CdrDirectionClassifier;
        $classifier = new CdrDestClassifier;
        $out = [
            'available' => true,
            'timezone' => $timezone,
            'home_country_code' => $home,
            'internal' => 0,
            'high_cost' => 0,
            'international' => 0,
            'domestic' => 0,
            'empty' => 0,
            'total' => 0,
        ];

        foreach ($this->homeOriginRows($aggFilters) as $row) {
            if ($direction->direction($row['channel'] ?? '', $row['dstchannel'] ?? '') !== 'outbound') {
                continue;
            }
            $bucket = $classifier->classify((string) ($row['dst'] ?? ''));
            if (! isset($out[$bucket])) {
                $bucket = 'domestic';
            }
            $out[$bucket]++;
            if ($bucket !== 'empty') {
                $out['total']++;
            }
        }

        return $out;
    }

    /**
     * Home origin rows: skip Local fan-out; keep cluster / day filters.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function homeOriginRows(array $filters): array
    {
        $pdo = $this->openReadOnly();
        [$whereSql, $params] = $this->buildWhere($filters);
        $sql = 'SELECT calldate, dst, channel, dstchannel, disposition, uniqueid, linkedid FROM cdr'.$whereSql
            .' ORDER BY calldate ASC, rowid ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $direction = new CdrDirectionClassifier;
        $origin = [];
        foreach ($rows as $row) {
            if ($direction->isHomeOriginChannel($row['channel'] ?? '')) {
                $origin[] = $row;
            }
        }

        return $this->collapseHomeLogicalCalls($origin, $direction);
    }

    /**
     * One Home count per linkedid + direction. ANSWERED wins over unanswered queue attempts.
     * Inbound and outbound legs that share a linkedid stay two logical calls.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function collapseHomeLogicalCalls(array $rows, CdrDirectionClassifier $direction): array
    {
        $groups = [];
        $anon = 0;
        foreach ($rows as $row) {
            $lid = trim((string) ($row['linkedid'] ?? ''));
            if ($lid === '') {
                $lid = trim((string) ($row['uniqueid'] ?? ''));
            }
            if ($lid === '') {
                $lid = 'anon-'.$anon;
                $anon++;
            }
            $bucket = $direction->direction($row['channel'] ?? '', $row['dstchannel'] ?? '');
            $groups[$lid.'|'.$bucket][] = $row;
        }

        $out = [];
        foreach ($groups as $group) {
            $out[] = $this->pickHomeLogicalRow($group);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $group
     * @return array<string, mixed>
     */
    private function pickHomeLogicalRow(array $group): array
    {
        $best = $group[0];
        $bestRank = $this->dispositionRank((string) ($best['disposition'] ?? ''));
        $earliest = (string) ($best['calldate'] ?? '');
        foreach ($group as $i => $row) {
            if ($i === 0) {
                continue;
            }
            $rank = $this->dispositionRank((string) ($row['disposition'] ?? ''));
            if ($rank > $bestRank) {
                $best = $row;
                $bestRank = $rank;
            }
            $when = (string) ($row['calldate'] ?? '');
            if ($when !== '' && ($earliest === '' || $when < $earliest)) {
                $earliest = $when;
            }
        }
        $best['calldate'] = $earliest !== '' ? $earliest : ($best['calldate'] ?? '');

        return $best;
    }

    private function dispositionRank(string $disposition): int
    {
        $disp = strtoupper(trim($disposition));
        if ($disp === 'ANSWERED') {
            return 5;
        }
        if ($disp === 'BUSY') {
            return 4;
        }
        if ($disp === 'NO ANSWER') {
            return 3;
        }
        if ($disp === 'FAILED' || $disp === 'CONGESTION') {
            return 2;
        }

        return 1;
    }

    /**
     * @return array{answered: int, no_answer: int, busy: int, failed: int, other: int}
     */
    private function emptyDispositionCounts(): array
    {
        return [
            'answered' => 0,
            'no_answer' => 0,
            'busy' => 0,
            'failed' => 0,
            'other' => 0,
        ];
    }

    /**
     * @param  array{answered: int, no_answer: int, busy: int, failed: int, other: int}  $out
     */
    private function bumpDisposition(array &$out, string $disposition): void
    {
        $disp = strtoupper(trim($disposition));
        if ($disp === 'ANSWERED') {
            $out['answered']++;
        } elseif ($disp === 'NO ANSWER') {
            $out['no_answer']++;
        } elseif ($disp === 'BUSY') {
            $out['busy']++;
        } elseif ($disp === 'FAILED' || $disp === 'CONGESTION') {
            $out['failed']++;
        } else {
            $out['other']++;
        }
    }

    /**
     * Create helpful indexes (safe while Asterisk holds the writer; run from prune).
     */
    public function ensureIndexes(): void
    {
        $pdo = $this->openReadWrite();
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_calldate ON cdr(calldate)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_src ON cdr(src)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_dst ON cdr(dst)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_uniqueid ON cdr(uniqueid)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_accountcode ON cdr(accountcode)');
    }

    /**
     * Open read-write briefly for index/prune only.
     */
    public function openReadWrite(): PDO
    {
        $path = $this->path();
        if (! is_file($path)) {
            throw new \RuntimeException("CDR SQLite not found: {$path}");
        }

        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    private function openReadOnly(): PDO
    {
        $path = $this->path();
        $uri = 'file:'.$path.'?mode=ro';

        try {
            $pdo = new PDO('sqlite:'.$uri, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            // Fallback without URI mode (older SQLite builds)
            $pdo = new PDO('sqlite:'.$path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA query_only = ON');
        }
        $pdo->exec('PRAGMA busy_timeout = 3000');

        return $pdo;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildWhere(array $filters): array
    {
        $clauses = [];
        $params = [];

        $from = isset($filters['from']) ? trim((string) $filters['from']) : '';
        $to = isset($filters['to']) ? trim((string) $filters['to']) : '';
        if ($from !== '') {
            $clauses[] = 'calldate >= :from';
            $params['from'] = $this->normalizeBound($from, false);
        }
        if ($to !== '') {
            $clauses[] = 'calldate <= :to';
            $params['to'] = $this->normalizeBound($to, true);
        }

        $accountcodes = [];
        if (isset($filters['accountcodes']) && is_array($filters['accountcodes'])) {
            foreach ($filters['accountcodes'] as $code) {
                $code = trim((string) $code);
                if ($code !== '') {
                    $accountcodes[$code] = true;
                }
            }
        }
        $account = isset($filters['accountcode']) ? trim((string) $filters['accountcode']) : '';
        if ($account !== '') {
            $accountcodes[$account] = true;
        }
        $accountcodes = array_keys($accountcodes);

        if (count($accountcodes) === 1) {
            $clauses[] = 'accountcode = :accountcode';
            $params['accountcode'] = $accountcodes[0];
        } elseif (count($accountcodes) > 1) {
            $placeholders = [];
            foreach ($accountcodes as $i => $code) {
                $key = 'ac'.$i;
                $placeholders[] = ':'.$key;
                $params[$key] = $code;
            }
            $clauses[] = 'accountcode IN ('.implode(', ', $placeholders).')';
        }

        $disp = isset($filters['disposition']) ? trim((string) $filters['disposition']) : '';
        if ($disp !== '') {
            $clauses[] = 'disposition = :disposition';
            $params['disposition'] = strtoupper($disp);
        }

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $clauses[] = '(clid LIKE :q ESCAPE \'\\\' OR src LIKE :q ESCAPE \'\\\''
                .' OR dst LIKE :q ESCAPE \'\\\' OR uniqueid LIKE :q ESCAPE \'\\\''
                .' OR accountcode LIKE :q ESCAPE \'\\\')';
            $params['q'] = $like;
        }

        $parties = [];
        if (isset($filters['desk_parties']) && is_array($filters['desk_parties'])) {
            foreach ($filters['desk_parties'] as $party) {
                $party = trim((string) $party);
                if ($party !== '') {
                    $parties[$party] = true;
                }
            }
        }
        $parties = array_keys($parties);
        if ($parties !== []) {
            $partyClauses = [];
            foreach ($parties as $i => $party) {
                $srcKey = 'dsrc'.$i;
                $dstKey = 'ddst'.$i;
                $chKey = 'dch'.$i;
                $partyClauses[] = '(src = :'.$srcKey.' OR dst = :'.$dstKey
                    .' OR channel LIKE :'.$chKey.' ESCAPE \'\\\')';
                $params[$srcKey] = $party;
                $params[$dstKey] = $party;
                $params[$chKey] = 'PJSIP/'.$this->escapeLike($party).'%';
            }
            $clauses[] = '('.implode(' OR ', $partyClauses).')';
        }

        $whereSql = $clauses === [] ? '' : ' WHERE '.implode(' AND ', $clauses);

        return [$whereSql, $params];
    }

    private function normalizeBound(string $raw, bool $endOfDay): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return SiteTimezone::calendarDayBoundUtc($raw, $endOfDay);
        }

        return $raw;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        foreach (['duration', 'billsec', 'amaflags', 'sequence'] as $intKey) {
            if (array_key_exists($intKey, $row) && $row[$intKey] !== null && $row[$intKey] !== '') {
                $row[$intKey] = (int) $row[$intKey];
            }
        }

        return $row;
    }
}
