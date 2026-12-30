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
    config(['pbx3_fleet.mode' => false]);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('globals', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('pkey')->default('global');
        $table->string('domain')->nullable();
        $table->string('syspass')->nullable();
        $table->text('default_outbound_dialplan')->nullable();
        $table->string('mycommit')->default('NO');
    });

    Schema::create('cluster', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey')->nullable();
        $table->string('description')->nullable();
        $table->string('active')->default('YES');
        $table->string('syspass')->nullable();
        $table->string('domain')->nullable();
        $table->string('fqdn')->nullable();
        $table->string('callrecord_1')->nullable();
        $table->integer('abstimeout')->default(14400);
        $table->integer('chanmax')->default(3);
        $table->string('masteroclo')->default('AUTO');
        $table->integer('ext_len')->default(3);
        $table->integer('operator')->default(100);
        $table->integer('maxin')->nullable();
        $table->integer('maxout')->nullable();
    });

    Schema::create('route', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('cname')->nullable();
        $table->string('description')->nullable();
        $table->text('dialplan')->nullable();
        $table->string('path1')->nullable();
        $table->string('path2')->nullable();
        $table->string('path3')->nullable();
        $table->string('path4')->nullable();
        $table->string('active')->nullable();
        $table->string('auth')->nullable();
        $table->string('strategy')->nullable();
    });

    Schema::create('trunks', function (Blueprint $table) {
        $table->string('pkey')->primary();
        $table->string('cluster')->nullable();
        $table->string('active')->nullable();
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'pkey' => 'global',
        'domain' => 'lab.pbx3.com',
        'syspass' => '7788',
        'default_outbound_dialplan' => null,
        'mycommit' => 'NO',
    ]);

    DB::table('cluster')->insert([
        'id' => 'defaultksuid000000000000001',
        'shortuid' => 'default1',
        'pkey' => 'default',
        'description' => 'Default',
        'active' => 'YES',
        'syspass' => '7788',
        'callrecord_1' => 'None',
        'ext_len' => 3,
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

    foreach ([
        ["globals", "emergency", "TEXT DEFAULT '999 112 911'"],
        ["globals", "language", "TEXT DEFAULT 'en-gb'"],
        ["globals", "z_updated", "TEXT"],
        ["globals", "z_updater", "TEXT"],
        ["cluster", "countrycode", "INTEGER DEFAULT 44"],
        ["cluster", "emergency", "TEXT DEFAULT '999 112 911'"],
        ["trunks", "transform", "TEXT"],
    ] as [$table, $column, $definition]) {
        DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    Schema::create('cos', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster');
        $table->string('cname')->nullable();
        $table->string('description')->nullable();
        $table->text('dialplan')->nullable();
        $table->string('active')->default('YES');
        $table->string('defaultopen')->default('NO');
        $table->string('defaultclosed')->default('NO');
        $table->string('orideopen')->default('NO');
        $table->string('orideclosed')->default('NO');
        $table->string('z_updater')->nullable();
    });

    Schema::create('cos_profile', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster');
        $table->string('cname')->nullable();
        $table->string('description')->nullable();
        $table->string('active')->default('YES');
        $table->string('is_default')->default('NO');
        $table->string('z_updater')->nullable();
    });

    Schema::create('cos_profile_open', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('cluster')->nullable();
        $table->string('active')->default('YES');
        $table->string('profile_pkey');
        $table->string('cos_pkey');
    });

    Schema::create('cos_profile_closed', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('cluster')->nullable();
        $table->string('active')->default('YES');
        $table->string('profile_pkey');
        $table->string('cos_pkey');
    });

    config(['pbx3_ops.cos_highrisk_seed' => true, 'pbx3_ops.cos_highrisk_locale' => 'uk']);
});
beforeEach(function () {
    foreach ([
        ['cluster', 'clusterclid', 'TEXT'],
        ['cluster', 'localarea', 'TEXT'],
        ['cluster', 'localdplan', 'TEXT'],
        ['trunks', 'shortuid', 'TEXT'],
        ['trunks', 'inbound_transform', 'TEXT'],
    ] as [$table, $column, $definition]) {
        DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
    $tables = [
        'ipphone' => ['callerid', 'cellphone', 'celltwin', 'active'],
        'queue' => ['members', 'outcome', 'divert', 'description', 'active', 'devicerec', 'options', 'timeout'],
        'ivrmenu' => array_merge(['timeout', 'active', 'listenforext'], array_map(fn ($i) => 'option'.$i, range(0, 11))),
        'inroutes' => ['openroute', 'closeroute', 'entry_dest', 'trunkname', 'active', 'callprogress', 'moh', 'swoclip'],
        'route_profile_line' => ['profile', 'mode', 'destination'],
    ];
    foreach ($tables as $name => $columns) {
        Schema::create($name, function (Blueprint $table) use ($columns) {
            $table->string('id')->primary();
            $table->string('shortuid')->nullable();
            $table->string('pkey')->nullable();
            $table->string('cluster')->nullable();
            foreach ($columns as $c) {
                $table->string($c)->nullable();
            }
        });
    }
    require_once dirname(__DIR__, 2).'/resources/pbx3/serving-country.php';
    Pbx3ServingCountry::migrate(DB::connection()->getPdo());
    foreach ([['gbtenant', 'gb', 'GB', 44, '00:0'], ['ietenant', 'ie', 'IE', 353, '00:0'], ['oldtenant', 'old', null, 44, null]] as [$id, $p, $c, $cc, $pre]) {
        DB::table('cluster')->insert([
            'id' => $id, 'shortuid' => $id, 'pkey' => $p, 'serving_country' => $c,
            'countrycode' => $cc, 'serving_country_prefixes' => $pre, 'active' => 'YES',
        ]);
    }
    DB::table('ipphone')->insert([
        'id' => 'phone1', 'shortuid' => 'ext00001', 'pkey' => '1101', 'cluster' => 'gbtenant',
    ]);
});

beforeEach(function () {
    DB::table('cluster')->where('shortuid', 'ietenant')->update([
        'serving_country' => 'FR', 'countrycode' => 33, 'emergency' => '15 17 18 112',
    ]);
});

test('tenant emergency list can be edited and invalid lists are rejected', function () {
    $this->putJson('/api/tenants/ietenant', ['emergency' => '15, 17 18,18 112 191'])->assertSuccessful();
    expect(DB::table('cluster')->where('shortuid', 'ietenant')->value('emergency'))->toBe('15 17 18 112 191');

    foreach (['', '1', '1234567', '_15X', '+15', 'abc'] as $bad) {
        $this->putJson('/api/tenants/ietenant', ['emergency' => $bad])->assertStatus(422);
    }
    expect(DB::table('cluster')->where('shortuid', 'ietenant')->value('emergency'))->toBe('15 17 18 112 191');

    DB::table('cluster')->where('shortuid', 'ietenant')->update(['emergency' => '']);
    $this->putJson('/api/tenants/ietenant', ['emergency' => '', 'description' => 'Unchanged emergency list'])->assertSuccessful();
    expect(DB::table('cluster')->where('shortuid', 'ietenant')->value('emergency'))->toBe('');
});

test('only exact emergency numbers may be two-digit outbound routes', function () {
    $route = ['pkey' => 'Emergency', 'cluster' => 'ie', 'dialplan' => '15 17 18', 'active' => 'YES'];
    $created = $this->postJson('/api/routes', $route);
    expect($created->status())->toBeLessThan(300, $created->getContent());

    foreach (['16', '_15', '_1X', '15 16', '_1.', '1'] as $i => $bad) {
        $this->postJson('/api/routes', [
            'pkey' => 'Bad'.$i, 'cluster' => 'ie', 'dialplan' => $bad, 'active' => 'YES',
        ])->assertStatus(422);
    }
    $this->postJson('/api/routes', [
        'pkey' => 'OtherTenant', 'cluster' => 'gb', 'dialplan' => '15', 'active' => 'YES',
    ])->assertStatus(422);
    DB::table('cluster')->where('shortuid', 'oldtenant')->update(['emergency' => '15']);
    $this->postJson('/api/routes', [
        'pkey' => 'Legacy', 'cluster' => 'old', 'dialplan' => '15', 'active' => 'YES',
    ])->assertStatus(422);

    $saved = DB::table('route')->where('pkey', 'Emergency')->first();
    $this->putJson('/api/routes/'.$saved->shortuid, ['dialplan' => '16'])->assertStatus(422);
    $this->putJson('/api/routes/'.$saved->shortuid, ['dialplan' => '18'])->assertSuccessful();
    expect(DB::table('route')->where('pkey', 'Emergency')->value('dialplan'))->toBe('18');
});

test('emergency collisions are reported for the affected tenant', function () {
    DB::table('ipphone')->insert(['id' => 'p15', 'shortuid' => 'ext00015', 'pkey' => '15', 'cluster' => 'ietenant']);
    DB::table('queue')->insert(['id' => 'q17', 'shortuid' => 'queue017', 'pkey' => '17', 'cluster' => 'ietenant']);

    $r = $this->getJson('/api/serving-country/tenant-warnings?tenant=ietenant&clusterclid=%2B33142685300')->assertOk();
    $warnings = collect($r->json('warnings'))->where('type', 'emergency_collision')->values();
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['message'])->toContain('15 (extension)')
        ->and($warnings[0]['message'])->toContain('17 (queue or call group)');

    $this->getJson('/api/serving-country/tenant-warnings?tenant=ietenant&clusterclid=%2B33142685300&emergency=112')
        ->assertOk()->assertJsonCount(0, 'warnings');
    $this->getJson('/api/serving-country/extension-warnings?tenant=ietenant&number=15')
        ->assertOk()->assertJsonPath('warnings.0.type', 'emergency_collision');
    $this->getJson('/api/serving-country/extension-warnings?tenant=gbtenant&number=15')
        ->assertOk()->assertJsonCount(0, 'warnings');
    $this->getJson('/api/serving-country/extension-warnings?tenant=ietenant&number=101')
        ->assertOk()->assertJsonCount(0, 'warnings');

    $user = new User(['name' => 'User', 'email' => 'user@example.com', 'abilities' => ['user'], 'allowed_clusters' => [], 'portable' => false]);
    $user->id = 2;
    Sanctum::actingAs($user, ['user']);
    $this->getJson('/api/serving-country/extension-warnings?tenant=ietenant&number=15')->assertForbidden();
});

test('fleet service reads tenant country without exposing other tenant data', function () {
    config(['pbx3_fleet.service_token' => 'test-fleet-token']);
    $this->getJson('/api/fleet/tenants/ietenant/serving-country')->assertUnauthorized();
    $headers = ['Authorization' => 'Bearer test-fleet-token'];
    $this->getJson('/api/fleet/tenants/ietenant/serving-country', $headers)->assertOk()->assertExactJson([
        'shortuid' => 'ietenant',
        'instance_id' => 'globalksuid0000000000000001',
        'serving_country' => 'FR',
    ]);
    $this->getJson('/api/fleet/tenants/oldtenant/serving-country', $headers)
        ->assertOk()->assertJsonPath('serving_country', null);
    $this->getJson('/api/fleet/tenants/missing/serving-country', $headers)->assertNotFound();
});
