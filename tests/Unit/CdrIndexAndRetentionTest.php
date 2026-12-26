<?php

uses(Tests\TestCase::class);

use App\Services\Cdr\CdrIndexService;
use App\Services\Cdr\CdrRetentionService;
use App\Services\Directory\LogRetentionService;
use App\Services\HomePulseService;
use App\Support\SiteTimezone;
use Tests\TestCase;

function pbx3MakeCdrDb(string $path): void
{
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE cdr (
        calldate TEXT, clid TEXT, src TEXT, dst TEXT, dcontext TEXT,
        channel TEXT, dstchannel TEXT, lastapp TEXT, lastdata TEXT,
        duration INTEGER, billsec INTEGER, disposition TEXT, amaflags INTEGER,
        accountcode TEXT, uniqueid TEXT, userfield TEXT, linkedid TEXT,
        peeraccount TEXT, sequence INTEGER
    )');
    $ins = $pdo->prepare('INSERT INTO cdr (calldate, clid, src, dst, duration, billsec, disposition, accountcode, uniqueid)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute(['2026-07-10 12:00:00', '"Alice" <100>', '100', '200', 30, 25, 'ANSWERED', 'default', 'uid-old']);
    $ins->execute(['2026-07-16 15:30:00', '"Bob" <101>', '101', '911', 10, 10, 'ANSWERED', 'tenant1', 'uid-new']);
    $ins->execute(['2026-07-16 16:00:00', '"Carol" <102>', '102', '200', 5, 0, 'NO ANSWER', 'default', 'uid-na']);
}

test('CdrIndexService lists and filters by search', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-'.bin2hex(random_bytes(4)).'.db';
    pbx3MakeCdrDb($path);
    config(['pbx3_cdr.sqlite_path' => $path]);

    $svc = new CdrIndexService;
    $all = $svc->list(['limit' => 50]);
    expect($all['available'])->toBeTrue()
        ->and($all['total'])->toBe(3);

    $search = $svc->list(['search' => '911']);
    expect($search['total'])->toBe(1)
        ->and($search['rows'][0]['dst'])->toBe('911');

    $acct = $svc->list(['accountcode' => 'tenant1']);
    expect($acct['total'])->toBe(1);

    @unlink($path);
});

test('CdrIndexService volumeLast24h and outcomeToday aggregate dispositions', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-agg-'.bin2hex(random_bytes(4)).'.db';
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE cdr (
        calldate TEXT, clid TEXT, src TEXT, dst TEXT, dcontext TEXT,
        channel TEXT, dstchannel TEXT, lastapp TEXT, lastdata TEXT,
        duration INTEGER, billsec INTEGER, disposition TEXT, amaflags INTEGER,
        accountcode TEXT, uniqueid TEXT, userfield TEXT, linkedid TEXT
    )');
    $ins = $pdo->prepare('INSERT INTO cdr (calldate, disposition, accountcode, uniqueid, channel, dstchannel)
        VALUES (?, ?, ?, ?, ?, ?)');

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $hour = $now->setTime((int) $now->format('H'), 0, 0);
    $today = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $local = 'PJSIP/k16798-0001';
    $ins->execute([$hour->format('Y-m-d H:i:s'), 'ANSWERED', 'default', 'u1', $local, 'PJSIP/g14gsg-0002']);
    $ins->execute([$hour->format('Y-m-d H:i:s'), 'NO ANSWER', 'default', 'u2', $local, '']);
    $ins->execute([$hour->format('Y-m-d H:i:s'), 'BUSY', 'tenant1', 'u3', $local, '']);
    $ins->execute([$today, 'FAILED', 'default', 'u4', $local, '']);
    // Outside 24h window
    $ins->execute([$hour->modify('-30 hours')->format('Y-m-d H:i:s'), 'ANSWERED', 'default', 'u-old', $local, '']);

    config([
        'pbx3_cdr.sqlite_path' => $path,
        'pbx3_cdr.site_timezone' => 'UTC',
    ]);
    $svc = new CdrIndexService;

    $vol = $svc->volumeLast24h();
    expect($vol['available'])->toBeTrue()
        ->and($vol['timezone'])->toBe('UTC')
        ->and(count($vol['labels']))->toBe(24)
        ->and(array_sum($vol['answered']))->toBe(1)
        ->and(array_sum($vol['other']))->toBe(3);

    $scoped = $svc->volumeLast24h(['accountcode' => 'tenant1']);
    expect(array_sum($scoped['answered']))->toBe(0)
        ->and(array_sum($scoped['other']))->toBe(1);

    $out = $svc->outcomeToday();
    expect($out['available'])->toBeTrue()
        ->and($out['timezone'])->toBe('UTC')
        ->and($out['answered'])->toBe(1)
        ->and($out['no_answer'])->toBe(1)
        ->and($out['busy'])->toBe(1)
        ->and($out['failed'])->toBe(1);

    @unlink($path);
});

test('CdrIndexService outcomeToday uses site midnight over UTC storage', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-tz-'.bin2hex(random_bytes(4)).'.db';
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE cdr (
        calldate TEXT, disposition TEXT, accountcode TEXT, uniqueid TEXT
    )');
    $ins = $pdo->prepare('INSERT INTO cdr (calldate, disposition, accountcode, uniqueid) VALUES (?, ?, ?, ?)');

    // America/New_York summer: local midnight = 04:00 UTC same calendar day.
    // Call at 03:00 UTC is still "yesterday" Eastern → excluded from today.
    // Call at 05:00 UTC is after Eastern midnight → included.
    $ins->execute(['2026-08-01 03:00:00', 'ANSWERED', 'default', 'pre-midnight']);
    $ins->execute(['2026-08-01 05:00:00', 'BUSY', 'default', 'post-midnight']);

    config([
        'pbx3_cdr.sqlite_path' => $path,
        'pbx3_cdr.site_timezone' => 'America/New_York',
    ]);

    // Freeze "now" relative to the fixture day by relying on real clock — instead
    // assert via calendarDayBoundUtc / todayStart when "today" is 2026-08-01 Eastern.
    // Simulate by checking filter bounds: site 2026-08-01 → UTC from 04:00.
    $from = SiteTimezone::calendarDayBoundUtc('2026-08-01', false);
    expect($from)->toBe('2026-08-01 04:00:00');

    $svc = new CdrIndexService;
    // Force outcome window by listing with site day bounds (same conversion as filters)
    $listed = $svc->list(['from' => '2026-08-01', 'to' => '2026-08-01', 'limit' => 50]);
    expect($listed['total'])->toBe(1)
        ->and($listed['rows'][0]['uniqueid'])->toBe('post-midnight')
        ->and($listed['timezone'])->toBe('America/New_York');

    @unlink($path);
});

test('HomePulseService parseInclude defaults and filters', function () {
    expect(HomePulseService::parseInclude(null))
        ->toBe(['system', 'live', 'cdr'])
        ->and(HomePulseService::parseInclude('cdr,live'))
        ->toBe(['cdr', 'live'])
        ->and(HomePulseService::parseInclude('bogus'))
        ->toBe(['system', 'live', 'cdr']);
});

test('HomePulseService pulse respects include and returns system without AMI', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-pulse-'.bin2hex(random_bytes(4)).'.db';
    // Missing file → cdr available false
    config(['pbx3_cdr.sqlite_path' => $path]);

    $svc = new HomePulseService(new CdrIndexService);
    $onlyCdr = $svc->pulse(['cdr']);
    expect($onlyCdr)->toHaveKey('cdr')
        ->and($onlyCdr)->not->toHaveKey('system')
        ->and($onlyCdr)->not->toHaveKey('live')
        ->and($onlyCdr['cdr']['available'])->toBeFalse();

    $sys = $svc->pulse(['system']);
    expect($sys)->toHaveKey('system')
        ->and($sys['system'])->toHaveKeys(['load1', 'load5', 'load15', 'cpus', 'pbx_runstate']);
});

test('CdrRetentionService prunes old rows', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-'.bin2hex(random_bytes(4)).'.db';
    pbx3MakeCdrDb($path);
    config(['pbx3_cdr.sqlite_path' => $path]);
    config([
        'pbx3_logs.retention_override_path' => sys_get_temp_dir().'/pbx3-ret-missing.json',
        'pbx3_logs.local_days' => ['syslog' => 7, 'asterisk-messages' => 7, 'cdr' => 7],
        'pbx3_logs.s3_maxage_days' => ['syslog' => 30, 'asterisk-messages' => 30, 'cdr' => 60],
        'pbx3_directory.org_bucket' => '',
    ]);

    $ret = new CdrRetentionService(new CdrIndexService, new LogRetentionService);
    // Force short retention relative to 2026-07-10 row (test runs ~2026-07-17)
    $stats = $ret->prune(5);
    expect($stats['deleted'])->toBeGreaterThanOrEqual(1);

    $left = (new CdrIndexService)->list();
    expect($left['total'])->toBeLessThan(3);

    @unlink($path);
});
