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

test('creating an extension honors explicit provisionwith', function () {
    $this->postJson('/api/extensions', [
        'pkey' => '210',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
        'provisionwith' => 'FQDN',
    ])->assertStatus(201)->assertJsonFragment(['pkey' => '210', 'provisionwith' => 'FQDN']);

    expect(DB::table('ipphone')->where('pkey', '210')->value('provisionwith'))->toBe('FQDN');
});

test('creating an extension defaults provisionwith from globals.fqdnprov', function () {
    DB::table('globals')->update(['fqdnprov' => 'YES']);

    $this->postJson('/api/extensions', [
        'pkey' => '211',
        'cluster' => 'TenantA',
        'extensionType' => 'SIP',
    ])->assertStatus(201)->assertJsonFragment(['provisionwith' => 'FQDN']);
});

test('updating provisionwith accepts IP or FQDN and rejects other values', function () {
    DB::table('ipphone')->insert([
        'id' => 'extksuid0000000000000000212',
        'shortuid' => 'ext212aa',
        'pkey' => '212',
        'cluster' => 'tenanta1',
        'provisionwith' => 'IP',
        'active' => 'YES',
        'device' => 'General SIP',
        'dvrvmail' => '212',
    ]);

    $this->putJson('/api/extensions/ext212aa', [
        'pkey' => '212',
        'cluster' => 'TenantA',
        'provisionwith' => 'FQDN',
    ])->assertOk()->assertJsonFragment(['provisionwith' => 'FQDN']);

    $this->putJson('/api/extensions/ext212aa', [
        'pkey' => '212',
        'cluster' => 'TenantA',
        'provisionwith' => 'DNS',
    ])->assertStatus(422);
});

test('renaming an extension pkey enforces ext_len and tenant uniqueness', function () {
    DB::table('ipphone')->insert([
        [
            'id' => 'extksuid0000000000000000213',
            'shortuid' => 'ext213aa',
            'pkey' => '213',
            'cluster' => 'tenanta1',
            'dvrvmail' => '213',
            'active' => 'YES',
            'device' => 'General SIP',
        ],
        [
            'id' => 'extksuid0000000000000000214',
            'shortuid' => 'ext214aa',
            'pkey' => '214',
            'cluster' => 'tenanta1',
            'dvrvmail' => '214',
            'active' => 'YES',
            'device' => 'General SIP',
        ],
    ]);

    $this->putJson('/api/extensions/ext213aa', [
        'pkey' => '21',
        'cluster' => 'TenantA',
    ])->assertStatus(422);

    $this->putJson('/api/extensions/ext213aa', [
        'pkey' => '214',
        'cluster' => 'TenantA',
    ])->assertStatus(422);

    $this->putJson('/api/extensions/ext213aa', [
        'pkey' => '215',
        'cluster' => 'TenantA',
    ])->assertOk()->assertJsonFragment(['pkey' => '215', 'dvrvmail' => '215']);

    expect(DB::table('ipphone')->where('shortuid', 'ext213aa')->value('pkey'))->toBe('215');
});

test('renaming an extension pkey rewrites same-tenant destinations and mailbox refs', function () {
    DB::table('ipphone')->insert([
        [
            'id' => 'extksuid0000000000000000220',
            'shortuid' => 'ext220aa',
            'pkey' => '220',
            'cluster' => 'tenanta1',
            'dvrvmail' => '220',
            'active' => 'YES',
            'device' => 'General SIP',
        ],
        [
            'id' => 'extksuid0000000000000000221',
            'shortuid' => 'ext221aa',
            'pkey' => '221',
            'cluster' => 'tenanta1',
            'dvrvmail' => '220',
            'active' => 'YES',
            'device' => 'General SIP',
        ],
    ]);
    DB::table('cluster')->where('pkey', 'TenantA')->update([
        'operator' => 220,
        'sysop' => 220,
        'routeoverride' => '220',
    ]);
    DB::table('inroutes')->insert([
        'id' => 'inrksuid000000000000000001',
        'cluster' => 'tenanta1',
        'openroute' => '220',
        'closeroute' => '*220',
        'entry_dest' => '220',
    ]);
    DB::table('queue')->insert([
        'id' => 'queueksuid0000000000000001',
        'cluster' => 'tenanta1',
        'members' => '220 221',
        'outcome' => '220',
    ]);
    DB::table('ivrmenu')->insert([
        'id' => 'ivrksuid000000000000000001',
        'cluster' => 'tenanta1',
        'option0' => '220',
        'timeout' => '*220',
    ]);
    DB::table('ipphonecosopen')->insert([
        'cluster' => 'tenanta1',
        'ipphone_pkey' => '220',
        'cos_pkey' => 'Staff',
    ]);
    DB::table('users')->insert([
        [
            'cluster' => 'tenanta1',
            'endpoint' => '220',
            'email' => 'desk@example.com',
            'name' => 'Desk',
            'password' => 'x',
        ],
        [
            'cluster' => 'tenantb1',
            'endpoint' => '220',
            'email' => 'other@example.com',
            'name' => 'Other',
            'password' => 'x',
        ],
    ]);

    $this->putJson('/api/extensions/ext220aa', [
        'pkey' => '222',
        'cluster' => 'TenantA',
        'dvrvmail' => '220',
    ])->assertOk()->assertJsonFragment(['pkey' => '222', 'dvrvmail' => '222']);

    expect(DB::table('ipphone')->where('shortuid', 'ext221aa')->value('dvrvmail'))->toBe('222');
    expect((int) DB::table('cluster')->where('pkey', 'TenantA')->value('operator'))->toBe(222);
    expect((int) DB::table('cluster')->where('pkey', 'TenantA')->value('sysop'))->toBe(222);
    expect(DB::table('cluster')->where('pkey', 'TenantA')->value('routeoverride'))->toBe('222');
    expect(DB::table('inroutes')->where('id', 'inrksuid000000000000000001')->value('openroute'))->toBe('222');
    expect(DB::table('inroutes')->where('id', 'inrksuid000000000000000001')->value('closeroute'))->toBe('*222');
    expect(DB::table('queue')->where('id', 'queueksuid0000000000000001')->value('members'))->toBe('222 221');
    expect(DB::table('queue')->where('id', 'queueksuid0000000000000001')->value('outcome'))->toBe('222');
    expect(DB::table('ivrmenu')->where('id', 'ivrksuid000000000000000001')->value('option0'))->toBe('222');
    expect(DB::table('ivrmenu')->where('id', 'ivrksuid000000000000000001')->value('timeout'))->toBe('*222');
    expect(DB::table('ipphonecosopen')->where('cos_pkey', 'Staff')->value('ipphone_pkey'))->toBe('222');
    expect(DB::table('users')->where('email', 'desk@example.com')->value('endpoint'))->toBe('222');
    expect(DB::table('users')->where('email', 'other@example.com')->value('endpoint'))->toBe('220');
});
