<?php

uses(Tests\TestCase::class);

use App\Services\Cdr\CdrDirectionClassifier;
use App\Services\Cdr\CdrIndexService;
use Tests\TestCase;

test('CdrDirectionClassifier reads trunk legs and skips Local fan-out', function () {
    $c = new CdrDirectionClassifier(['Egress', 'aelpbx3t']);

    expect($c->peerFromChannel('PJSIP/Egress-0000001a'))->toBe('egress')
        ->and($c->direction('PJSIP/aelpbx3t-0001', 'PJSIP/k16798-0002'))->toBe('inbound')
        ->and($c->direction('PJSIP/k16798-0001', 'PJSIP/Egress-0002'))->toBe('outbound')
        ->and($c->direction('PJSIP/k16798-0001', 'PJSIP/g14gsg-0002'))->toBe('internal')
        ->and($c->direction('PJSIP/k16798-0001', 'PJSIP/SbcSiteOut92d527-0002'))->toBe('outbound')
        ->and($c->isHomeOriginChannel('Local/1000@from-queue-0001;1'))->toBeFalse()
        ->and($c->isHomeOriginChannel('PJSIP/Egress-0001'))->toBeTrue();
});

test('Home CDR aggregates split inbound load and outbound dest', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-dir-'.bin2hex(random_bytes(4)).'.db';
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE cdr (
        calldate TEXT, clid TEXT, src TEXT, dst TEXT, dcontext TEXT,
        channel TEXT, dstchannel TEXT, lastapp TEXT, lastdata TEXT,
        duration INTEGER, billsec INTEGER, disposition TEXT, amaflags INTEGER,
        accountcode TEXT, uniqueid TEXT, userfield TEXT, linkedid TEXT
    )');
    $ins = $pdo->prepare('INSERT INTO cdr (calldate, src, dst, channel, dstchannel, disposition, accountcode, uniqueid)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    $ins->execute([$today, '1001', '1002', 'PJSIP/k16798-0001', 'PJSIP/g14gsg-0002', 'ANSWERED', 't1', 'int']);
    $ins->execute([$today, '44111', '1000', 'PJSIP/aelpbx3t-0001', 'PJSIP/k16798-0002', 'ANSWERED', 't1', 'in-ok']);
    $ins->execute([$today, '44112', '1000', 'PJSIP/aelpbx3t-0003', '', 'NO ANSWER', 't1', 'in-miss']);
    $ins->execute([$today, '1001', '01924910444', 'PJSIP/k16798-0004', 'PJSIP/aelpbx3t-0005', 'ANSWERED', 't1', 'out']);
    $ins->execute([$today, '1001', '1000', 'Local/1000@from-queue-0001;1', 'PJSIP/k16798-0006', 'NO ANSWER', 't1', 'fan']);

    config([
        'pbx3_cdr.sqlite_path' => $path,
        'pbx3_cdr.site_timezone' => 'UTC',
        'pbx3_cdr.home_country_code' => '44',
        'pbx3_cdr.trunk_peers' => ['aelpbx3t'],
        'pbx3_ops.velocity_prefixes' => '0900',
    ]);

    $svc = new CdrIndexService;
    $dir = $svc->directionToday();
    expect($dir['inbound'])->toBe(2)
        ->and($dir['internal'])->toBe(1)
        ->and($dir['outbound'])->toBe(1)
        ->and($dir['total'])->toBe(4);

    $out = $svc->outcomeToday();
    expect($out['answered'])->toBe(3)
        ->and($out['no_answer'])->toBe(1)
        ->and($out['inbound']['answered'])->toBe(1)
        ->and($out['inbound']['no_answer'])->toBe(1);

    $vol = $svc->volumeLast24h();
    expect(array_sum($vol['answered']))->toBe(3)
        ->and(array_sum($vol['other']))->toBe(1)
        ->and(array_sum($vol['inbound_answered']))->toBe(1)
        ->and(array_sum($vol['inbound_other']))->toBe(1);

    $dest = $svc->destWhereToday();
    expect($dest['domestic'])->toBe(1)
        ->and($dest['internal'])->toBe(0)
        ->and($dest['total'])->toBe(1);

    @unlink($path);
});

test('Home CDR collapses linked queue attempts into one inbound call', function () {
    $path = sys_get_temp_dir().'/pbx3-cdr-link-'.bin2hex(random_bytes(4)).'.db';
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE cdr (
        calldate TEXT, clid TEXT, src TEXT, dst TEXT, dcontext TEXT,
        channel TEXT, dstchannel TEXT, lastapp TEXT, lastdata TEXT,
        duration INTEGER, billsec INTEGER, disposition TEXT, amaflags INTEGER,
        accountcode TEXT, uniqueid TEXT, userfield TEXT, linkedid TEXT
    )');
    $ins = $pdo->prepare('INSERT INTO cdr (calldate, src, dst, channel, dstchannel, disposition, accountcode, uniqueid, linkedid)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    $ins->execute([$today, '44111', '1000', 'PJSIP/aelpbx3t-0001', 'Local/1000@from-queue-0001;1', 'NO ANSWER', 't1', 'inq', 'inq']);
    $ins->execute([$today, '44111', '1000', 'PJSIP/aelpbx3t-0001', 'Local/1000@from-queue-0001;1', 'ANSWERED', 't1', 'inq', 'inq']);
    $ins->execute([$today, '1001', '1000', 'Local/1000@from-queue-0001;1', 'PJSIP/k16798-0002', 'NO ANSWER', 't1', 'fan1', 'inq']);
    $ins->execute([$today, '1001', '1000', 'Local/1000@from-queue-0001;1', 'PJSIP/k16798-0002', 'ANSWERED', 't1', 'fan2', 'inq']);
    $ins->execute([$today, '44111', '1002', 'PJSIP/aelpbx3t-0003', 'PJSIP/g14gsg-0004', 'ANSWERED', 't1', 'in2', 'fwd']);
    $ins->execute([$today, '1002', '01924910444', 'PJSIP/g14gsg-0005', 'PJSIP/aelpbx3t-0006', 'ANSWERED', 't1', 'out2', 'fwd']);

    config([
        'pbx3_cdr.sqlite_path' => $path,
        'pbx3_cdr.site_timezone' => 'UTC',
        'pbx3_cdr.home_country_code' => '44',
        'pbx3_cdr.trunk_peers' => ['aelpbx3t'],
        'pbx3_ops.velocity_prefixes' => '0900',
    ]);

    $svc = new CdrIndexService;
    $dir = $svc->directionToday();
    expect($dir['inbound'])->toBe(2)
        ->and($dir['outbound'])->toBe(1)
        ->and($dir['internal'])->toBe(0)
        ->and($dir['total'])->toBe(3);

    $out = $svc->outcomeToday();
    expect($out['inbound']['answered'])->toBe(2)
        ->and($out['inbound']['no_answer'])->toBe(0)
        ->and($out['answered'])->toBe(3);

    $dest = $svc->destWhereToday();
    expect($dest['domestic'])->toBe(1)
        ->and($dest['total'])->toBe(1);

    @unlink($path);
});
