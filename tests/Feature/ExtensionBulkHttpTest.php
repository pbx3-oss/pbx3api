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
        $table->integer('operator')->default(100);
        $table->integer('sysop')->nullable();
        $table->string('blind_busy')->nullable();
        $table->string('routeoverride')->nullable();
        $table->integer('int_ring_delay')->default(20);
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

    Schema::create('ipphone', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable()->unique();
        $table->string('pkey');
        $table->integer('abstimeout')->nullable();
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

    Schema::create('inroutes', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('cluster')->nullable();
        $table->string('openroute')->nullable();
        $table->string('closeroute')->nullable();
        $table->string('entry_dest')->nullable();
    });

    Schema::create('queue', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('cluster')->nullable();
        $table->string('members')->nullable();
        $table->string('outcome')->nullable();
    });

    Schema::create('ivrmenu', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('cluster')->nullable();
        $table->string('option0')->nullable();
        $table->string('timeout')->nullable();
    });

    Schema::create('ipphonecosopen', function (Blueprint $table) {
        $table->string('cluster')->nullable();
        $table->string('ipphone_pkey');
        $table->string('cos_pkey');
    });

    Schema::create('users', function (Blueprint $table) {
        $table->increments('id');
        $table->string('cluster')->nullable();
        $table->string('endpoint')->nullable();
        $table->string('email')->nullable();
        $table->string('name')->nullable();
        $table->string('password')->nullable();
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'pkey' => 'global',
        'fqdn' => 'lab.pbx3.com',
        'fqdnprov' => 'NO',
        'mycommit' => 'NO',
    ]);

    DB::table('cluster')->insert([
        'id' => 'tenantaksuid00000000000001',
        'shortuid' => 'tenanta1',
        'pkey' => 'TenantA',
        'ext_len' => 3,
        'operator' => 201,
        'sysop' => 201,
        'int_ring_delay' => 20,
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

test('bulk create increments extension numbers', function () {
    $this->postJson('/api/extensions/bulk', [
        'pkey' => '210',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'blksize' => 3,
    ])->assertCreated()->assertJsonPath('count', 3);

    expect(DB::table('ipphone')->where('cluster', 'tenanta1')->orderBy('pkey')->pluck('pkey')->all())
        ->toBe(['210', '211', '212']);
});

test('bulk create assigns mac list in order', function () {
    $this->postJson('/api/extensions/bulk', [
        'pkey' => '300',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'macblock' => "001122334455\n001122334466",
    ])->assertCreated()->assertJsonPath('count', 2);

    expect(DB::table('ipphone')->where('pkey', '300')->value('macaddr'))->toBe('001122334455');
    expect(DB::table('ipphone')->where('pkey', '301')->value('macaddr'))->toBe('001122334466');
});

test('bulk create rejects quantity over cap', function () {
    $this->postJson('/api/extensions/bulk', [
        'pkey' => '210',
        'cluster' => 'TenantA',
        'extensionType' => 'WebRTC',
        'blksize' => 65,
    ])->assertStatus(422);
});
