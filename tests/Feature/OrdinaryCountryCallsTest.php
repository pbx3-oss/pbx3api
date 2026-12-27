<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use App\Services\Cdr\CdrDestClassifier;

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

test('new destinations are saved as E.164 using the owning tenant', function () {
    $response = $this->postJson('/api/queues', [
        'pkey' => '700', 'cluster' => 'gb', 'members' => '1101 02079460900 0035315550123',
        'outcome' => '020 7946 0901', 'divert' => '*1101',
    ]);
    $response->assertSuccessful();
    $q = DB::table('queue')->where('pkey', '700')->first();
    expect($q->members)->toBe('1101 +442079460900 +35315550123')
        ->and($q->outcome)->toBe('+442079460901')
        ->and($q->divert)->toBe('*1101');

    expect(\App\Services\Tenant\ForwardingDestination::normalize('ietenant', '015550123'))->toBe('+35315550123')
        ->and(\App\Services\Tenant\ForwardingDestination::normalize('oldtenant', '02079460900'))->toBe('02079460900')
        ->and(\App\Services\Tenant\ForwardingDestination::normalize('gbtenant', '999'))->toBe('999')
        ->and(\App\Services\Tenant\ForwardingDestination::normalize('gbtenant', 'None'))->toBe('None');

    $phone = \App\Models\Extension::find('phone1');
    $phone->cellphone = '07700900123';
    $phone->save();
    expect($phone->fresh()->cellphone)->toBe('+447700900123');

    $ivr = new \App\Models\Ivr;
    $ivr->id = 'ivr1';
    $ivr->cluster = 'ietenant';
    $ivr->option1 = '015550124';
    $ivr->timeout = '1101';
    $ivr->save();
    expect($ivr->fresh()->option1)->toBe('+35315550124')->and($ivr->fresh()->timeout)->toBe('1101');

    $in = new \App\Models\InboundRoute;
    $in->id = 'in1';
    $in->cluster = 'gbtenant';
    $in->openroute = '02079460902';
    $in->save();
    expect($in->fresh()->openroute)->toBe('+442079460902');

    $line = new \App\Models\RouteProfileLine;
    $line->id = 'line1';
    $line->cluster = 'gbtenant';
    $line->destination = '02079460903';
    $line->save();
    expect($line->fresh()->destination)->toBe('+442079460903');
});

test('editing a queue preserves existing destinations and normalizes added ones', function () {
    DB::table('queue')->insert([
        'id' => 'q1', 'shortuid' => 'queue001', 'pkey' => '701', 'cluster' => 'gbtenant',
        'members' => '02079460900', 'outcome' => '02079460901',
    ]);
    $this->putJson('/api/queues/queue001', [
        'members' => '02079460900 02079460902', 'outcome' => '02079460901',
    ])->assertSuccessful();
    $q = DB::table('queue')->where('id', 'q1')->first();
    expect($q->members)->toBe('02079460900 +442079460902')->and($q->outcome)->toBe('02079460901');

    $this->putJson('/api/queues/queue001', ['outcome' => '02079460903'])->assertSuccessful();
    expect(DB::table('queue')->where('id', 'q1')->value('outcome'))->toBe('+442079460903');
});

test('runtime forwarding preserves unchanged values and normalizes new ones', function () {
    $ami = new class {
        public array $db = ['cfim/ext00001' => '02079460900'];
        public function GetDB($family, $key) { return $this->db[$family.'/'.$key] ?? null; }
    };
    $n = \App\Services\Tenant\ForwardingDestination::class;
    expect($n::runtime($ami, 'cfim', 'ext00001', '1101', 'gbtenant', '02079460900'))->toBe('02079460900')
        ->and($n::runtime($ami, 'cfim', 'ext00001', '1101', 'gbtenant', '02079460901'))->toBe('+442079460901')
        ->and($n::runtime($ami, 'cfim', 'ext00001', '1101', 'gbtenant', '1101'))->toBe('1101')
        ->and($n::runtime($ami, 'cfim', 'ext00001', '1101', 'gbtenant', null))->toBeNull();
});

test('country warnings report missing caller ID and local dialing collisions', function () {
    $r = $this->getJson('/api/serving-country/tenant-warnings?'.http_build_query([
        'tenant' => 'gbtenant', 'clusterclid' => '', 'localarea' => '01924', 'localdplan' => '_X.',
    ]))->assertOk();
    expect(array_column($r->json('warnings'), 'type'))->toBe(['callerid', 'local_emergency', 'local_extension']);

    $this->getJson('/api/serving-country/tenant-warnings?'.http_build_query([
        'tenant' => 'gbtenant', 'clusterclid' => '02079460100', 'localarea' => '01924', 'localdplan' => '_9XXXXX',
    ]))->assertOk()->assertJsonCount(0, 'warnings');

    $this->getJson('/api/serving-country/tenant-warnings?tenant=oldtenant')
        ->assertOk()->assertJsonCount(0, 'warnings');
});

test('shared trunk warning depends on countries and inbound format', function () {
    DB::table('trunks')->insert(['pkey' => 'Shared', 'shortuid' => 'trunk001', 'cluster' => 'gbtenant', 'active' => 'YES']);
    DB::table('route')->insert(['id' => 'r1', 'pkey' => 'R1', 'cluster' => 'ietenant', 'active' => 'YES', 'path1' => 'Shared']);
    DB::table('inroutes')->insert(['id' => 'd1', 'pkey' => '+442079460900', 'cluster' => 'gbtenant']);

    $query = ['trunk' => 'trunk001', 'inbound_transform' => '00:+ 0:+44'];
    $this->getJson('/api/serving-country/trunk-warnings?'.http_build_query($query))
        ->assertOk()->assertJsonPath('warnings.0.type', 'shared_trunk');
    $query['inbound_transform'] = '';
    $this->getJson('/api/serving-country/trunk-warnings?'.http_build_query($query))
        ->assertOk()->assertJsonCount(0, 'warnings');

    DB::table('inroutes')->insert(['id' => 'd2', 'pkey' => '015550123', 'cluster' => 'ietenant']);
    $this->getJson('/api/serving-country/trunk-warnings?'.http_build_query($query))
        ->assertOk()->assertJsonPath('warnings.0.type', 'shared_trunk');

    DB::table('cluster')->where('shortuid', 'ietenant')->update(['serving_country' => 'GB', 'countrycode' => 44]);
    $query['inbound_transform'] = '00:+ 0:+44';
    $this->getJson('/api/serving-country/trunk-warnings?'.http_build_query($query))
        ->assertOk()->assertJsonCount(0, 'warnings');
});
