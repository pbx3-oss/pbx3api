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
        ['globals', 'emergency', "TEXT DEFAULT '999 112 911'"],
        ['globals', 'language', "TEXT DEFAULT 'en-gb'"],
        ['globals', 'z_updated', 'TEXT'],
        ['globals', 'z_updater', 'TEXT'],
        ['cluster', 'countrycode', 'INTEGER DEFAULT 44'],
        ['cluster', 'emergency', "TEXT DEFAULT '999 112 911'"],
        ['trunks', 'transform', 'TEXT'],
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

test('administrator saves twenty allowed numbers and removes them', function () {
    $numbers = [];
    for ($i = 0; $i < 20; $i++) {
        $numbers[] = sprintf('+1876555%04d', 100 + $i);
    }
    $input = implode("\n", $numbers)."\n0018765550100, 020 7946 0018";
    $expected = array_merge($numbers, ['+442079460018']);

    $this->putJson('/api/tenants/gbtenant', ['allowed_numbers' => $input])->assertSuccessful();
    expect(DB::table('cluster')->where('shortuid', 'gbtenant')->value('allowed_numbers'))
        ->toBe(implode(' ', $expected));
    expect(DB::table('cluster')->where('shortuid', 'ietenant')->value('allowed_numbers'))->toBeNull();
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');

    $this->getJson('/api/tenants/gbtenant/allowed-numbers')->assertOk()
        ->assertJson(['available' => true, 'numbers' => $expected]);

    $this->putJson('/api/tenants/gbtenant', ['description' => 'Other change'])->assertSuccessful();
    expect(DB::table('cluster')->where('shortuid', 'gbtenant')->value('allowed_numbers'))
        ->toBe(implode(' ', $expected));

    $this->putJson('/api/tenants/gbtenant', ['allowed_numbers' => ''])->assertSuccessful();
    expect((string) DB::table('cluster')->where('shortuid', 'gbtenant')->value('allowed_numbers'))->toBe('');
});

test('allowed numbers reject prefixes wildcards and invalid entries without saving', function (mixed $bad) {
    DB::table('cluster')->where('shortuid', 'gbtenant')->update(['allowed_numbers' => '+18765550100']);
    $value = is_string($bad) ? "+18765550101\n".$bad : $bad;

    $this->putJson('/api/tenants/gbtenant', ['allowed_numbers' => $value, 'description' => 'Changed'])
        ->assertStatus(422);
    $this->putJson('/api/tenants/gbtenant/allowed-numbers', ['numbers' => $value])->assertStatus(422);

    $row = DB::table('cluster')->where('shortuid', 'gbtenant')->first();
    expect($row->allowed_numbers)->toBe('+18765550100')
        ->and($row->description)->toBeNull();
})->with([
    '+1876', '+1876555', '+1876*', '_001876.', 'abc', '+4420',
    '+18765550100 +18765550101',
]);

test('allowed numbers reject non-string entries', function () {
    $this->putJson('/api/tenants/gbtenant/allowed-numbers', ['numbers' => ['+18765550100', 123]])
        ->assertStatus(422);
    expect(DB::table('cluster')->where('shortuid', 'gbtenant')->value('allowed_numbers'))->toBeNull();
});

test('only administrators can change allowed numbers', function () {
    $user = new User(['name' => 'User', 'email' => 'user@example.com', 'abilities' => ['tenant'], 'allowed_clusters' => [], 'portable' => false]);
    $user->id = 2;
    Sanctum::actingAs($user, ['tenant']);

    $this->putJson('/api/tenants/gbtenant', ['allowed_numbers' => '+18765550100'])->assertForbidden();
    $this->putJson('/api/tenants/gbtenant/allowed-numbers', ['numbers' => ['+18765550100']])->assertForbidden();
    expect(DB::table('cluster')->where('shortuid', 'gbtenant')->value('allowed_numbers'))->toBeNull();
});

test('fleet service manages allowed numbers for a tenant', function () {
    config(['pbx3_fleet.service_token' => 'test-fleet-token']);
    $url = '/api/fleet/tenants/gbtenant/allowed-numbers';
    $this->putJson($url, ['numbers' => ['+18765550100']])->assertUnauthorized();

    $headers = ['Authorization' => 'Bearer test-fleet-token'];
    $this->putJson($url, ['numbers' => ['0018765550100']], $headers)->assertOk()
        ->assertJson(['numbers' => ['+18765550100']]);
    $this->putJson($url, [], $headers)->assertStatus(422);
    $this->putJson($url, ['numbers' => []], $headers)->assertOk()->assertJson(['numbers' => []]);
    $this->putJson('/api/fleet/tenants/oldtenant/allowed-numbers', ['numbers' => ['+18765550100']], $headers)
        ->assertStatus(409);
});
