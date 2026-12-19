<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $idpwgen = dirname(__DIR__, 2).'/../pbx3/pbx3-1/opt/pbx3/golang/idpwgen';
    if (is_executable($idpwgen)) {
        putenv('IDPWGEN_PATH='.$idpwgen);
        $_ENV['IDPWGEN_PATH'] = $idpwgen;
    }

    config(['database.default' => 'sqlite']);
    config(['database.connections.sqlite.database' => ':memory:']);
    config(['database.connections.sqlite.prefix' => '']);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('globals', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('pkey')->default('global');
        $table->string('fqdn')->nullable();
        $table->string('fqdnprov')->nullable();
        $table->string('mycommit')->default('NO');
    });

    Schema::create('cluster', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey')->nullable();
        $table->integer('ext_len')->default(3);
        $table->integer('abstimeout')->default(14400);
    });

    Schema::create('cos', function (Blueprint $table) {
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('defaultopen')->default('NO');
        $table->string('defaultclosed')->default('NO');
    });

    Schema::create('cos_profile', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('is_default')->default('NO');
    });

    // Keep legacy DEFAULT 1440 on the SQLite column to prove Extension::$attributes inserts explicit NULL.
    Schema::create('ipphone', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable()->unique();
        $table->string('pkey');
        $table->integer('abstimeout')->nullable()->default(1440);
        $table->string('active')->default('YES');
        $table->string('callbackto')->default('desk');
        $table->string('callerid')->nullable();
        $table->integer('callmax')->default(3);
        $table->string('cellphone')->nullable();
        $table->string('celltwin')->default('OFF');
        $table->string('cluster')->default('default');
        $table->string('cname')->nullable();
        $table->string('desc')->nullable();
        $table->string('description')->nullable();
        $table->string('device')->nullable();
        $table->string('devicerec')->default('default');
        $table->string('dvrvmail')->nullable();
        $table->string('extalert')->nullable();
        $table->string('macaddr')->nullable();
        $table->string('passwd')->nullable();
        $table->string('protocol')->default('IPV4');
        $table->text('provision')->nullable();
        $table->string('provisionwith')->default('IP');
        $table->string('sndcreds')->default('No');
        $table->string('technology')->default('SIP');
        $table->string('transport')->default('udp');
        $table->string('vmailfwd')->nullable();
        $table->text('pjsip_overlay')->nullable();
        $table->string('named_call_group')->default('ALL');
        $table->string('named_pickup_group')->default('ALL');
        $table->string('cos_profile')->nullable();
        $table->string('z_updater')->default('system');
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'pkey' => 'global',
        'fqdn' => 'lab.pbx3.com',
        'mycommit' => 'NO',
    ]);

    DB::table('cluster')->insert([
        'id' => 'tenantaksuid00000000000001',
        'shortuid' => 'tenanta1',
        'pkey' => 'TenantA',
        'ext_len' => 3,
        'abstimeout' => 14400,
    ]);

    $admin = new User([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'abilities' => ['admin'],
        'allowed_clusters' => [],
        'portable' => false,
    ]);
    $admin->id = 1;
    Sanctum::actingAs($admin, ['admin']);
});

test('creating an extension without abstimeout stores NULL even with legacy DEFAULT 1440', function () {
    $res = $this->postJson('/api/extensions', [
        'pkey' => '201',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
    ]);

    $res->assertStatus(201)->assertJsonFragment(['pkey' => '201', 'abstimeout' => null]);
    expect(DB::table('ipphone')->where('pkey', '201')->value('abstimeout'))->toBeNull();
});

test('creating an extension accepts 0 (barred) and positive integer abstimeout', function () {
    $resBarred = $this->postJson('/api/extensions', [
        'pkey' => '202',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'abstimeout' => 0,
    ]);
    $resBarred->assertStatus(201)->assertJsonFragment(['pkey' => '202', 'abstimeout' => 0]);
    expect((int) DB::table('ipphone')->where('pkey', '202')->value('abstimeout'))->toBe(0);

    $resCustom = $this->postJson('/api/extensions', [
        'pkey' => '203',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'abstimeout' => 3600,
    ]);
    $resCustom->assertStatus(201)->assertJsonFragment(['pkey' => '203', 'abstimeout' => 3600]);
    expect((int) DB::table('ipphone')->where('pkey', '203')->value('abstimeout'))->toBe(3600);
});

test('updating an extension sets 0, positive value, clears to null, and preserves when omitted', function () {
    DB::table('ipphone')->insert([
        'id' => 'extksuid0000000000000000204',
        'shortuid' => 'ext204aa',
        'pkey' => '204',
        'cluster' => 'tenanta1',
        'abstimeout' => 1440,
        'active' => 'YES',
        'device' => 'General SIP',
    ]);

    // Clear legacy 1440 -> NULL (inherit tenant)
    $this->putJson('/api/extensions/ext204aa', [
        'pkey' => '204',
        'cluster' => 'TenantA',
        'abstimeout' => null,
    ])->assertOk()->assertJsonFragment(['abstimeout' => null]);
    expect(DB::table('ipphone')->where('shortuid', 'ext204aa')->value('abstimeout'))->toBeNull();
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');

    // Set to 0 (barred)
    DB::table('globals')->update(['mycommit' => 'NO']);
    $this->putJson('/api/extensions/ext204aa', [
        'pkey' => '204',
        'cluster' => 'TenantA',
        'abstimeout' => 0,
    ])->assertOk()->assertJsonFragment(['abstimeout' => 0]);
    expect(DB::table('ipphone')->where('shortuid', 'ext204aa')->value('abstimeout'))->toBe(0);
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');

    // Omit abstimeout -> preserves 0
    $this->putJson('/api/extensions/ext204aa', [
        'pkey' => '204',
        'cluster' => 'TenantA',
        'desc' => 'Updated',
    ])->assertOk()->assertJsonFragment(['abstimeout' => 0, 'desc' => 'Updated']);

    // Clear with empty string -> NULL
    $this->putJson('/api/extensions/ext204aa', [
        'pkey' => '204',
        'cluster' => 'TenantA',
        'abstimeout' => '',
    ])->assertOk()->assertJsonFragment(['abstimeout' => null]);
    expect(DB::table('ipphone')->where('shortuid', 'ext204aa')->value('abstimeout'))->toBeNull();
});

test('rejects invalid abstimeout values on create and update', function (mixed $bad) {
    DB::table('ipphone')->insert([
        'id' => 'extksuid0000000000000000205',
        'shortuid' => 'ext205aa',
        'pkey' => '205',
        'cluster' => 'tenanta1',
        'abstimeout' => null,
    ]);

    $resCreate = $this->postJson('/api/extensions', [
        'pkey' => '206',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'abstimeout' => $bad,
    ]);
    $resCreate->assertStatus(422);
    expect($resCreate->json())->toHaveKey('abstimeout');

    $resUpdate = $this->putJson('/api/extensions/ext205aa', [
        'pkey' => '205',
        'cluster' => 'TenantA',
        'abstimeout' => $bad,
    ]);
    $resUpdate->assertStatus(422);
    expect($resUpdate->json())->toHaveKey('abstimeout');
})->with([
    'negative' => [-1],
    'over max' => [100000],
    'string' => ['abc'],
    'float' => [12.5],
]);
