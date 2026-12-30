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

require_once dirname(__DIR__, 2).'/resources/pbx3/serving-country.php';

function pendingServingCountry(): void
{
    Pbx3ServingCountry::markPending(DB::connection()->getPdo());
    DB::table('trunks')->insert(['pkey' => 'Egress', 'cluster' => 'default', 'active' => 'NO', 'transform' => '']);
}

test('country preset seeds the instance and new tenants', function (string $country, int $dial, string $emergency) {
    pendingServingCountry();

    $this->postJson('/api/tenants', ['pkey' => 'blocked', 'description' => 'Blocked'])->assertStatus(422);
    $this->getJson('/api/serving-country')->assertOk()
        ->assertJsonPath('state', 'pending')
        ->assertJsonCount(7, 'presets');

    $this->postJson('/api/serving-country', ['country' => $country])->assertOk()
        ->assertJsonPath('country', $country);

    $response = $this->postJson('/api/tenants', ['pkey' => 'office', 'description' => 'Office']);
    $response->assertSuccessful();
    $tenant = DB::table('cluster')->where('pkey', 'office')->first();
    expect($tenant->serving_country)->toBe($country)
        ->and((int) $tenant->countrycode)->toBe($dial)
        ->and($tenant->emergency)->toBe($emergency);

    $preset = Pbx3ServingCountry::presets()[$country];
    expect(DB::table('route')->where('cluster', $tenant->shortuid)->value('dialplan'))->toBe($preset['dialplan'])
        ->and(DB::table('trunks')->where('pkey', 'Egress')->value('transform'))->toBe($preset['transform'])
        ->and((int) DB::table('cluster')->where('pkey', 'default')->value('countrycode'))->toBe($dial)
        ->and(DB::table('globals')->value('language'))->toBe('en-gb');

    $rules = DB::table('cos')->where('cluster', $tenant->shortuid)->pluck('dialplan', 'pkey');
    if ($country === 'GB') {
        expect($rules->has('HR_UK070'))->toBeTrue()
            ->and($rules['HR_OFFSHORE'])->not->toContain('+4470');
    } else {
        expect($rules->has('HR_UK070'))->toBeFalse()
            ->and($rules['HR_OFFSHORE'])->toContain('+4470');
    }

    $cdr = new CdrDestClassifier;
    $idd = $preset['international_prefix'];
    $foreign = $dial === 1 ? '442079460900' : '12125551234';
    expect($cdr->isInternational('+'.$foreign))->toBeTrue()
        ->and($cdr->isInternational($idd.$foreign))->toBeTrue()
        ->and($cdr->isInternational('+'.$dial.'123456789'))->toBeFalse();

    $this->postJson('/api/serving-country', ['country' => $country === 'GB' ? 'FR' : 'GB'])->assertStatus(409);
})->with([
    ['GB', 44, '999 112'],
    ['IE', 353, '112 999'],
    ['US', 1, '911'],
    ['CA', 1, '911'],
    ['FR', 33, '15 17 18 112'],
    ['DE', 49, '110 112'],
    ['NL', 31, '112'],
]);

test('custom country and preset overrides are stored', function () {
    pendingServingCountry();
    $custom = [
        'name' => 'Italy',
        'dial_code' => '39',
        'national_prefix' => '',
        'international_prefix' => '00',
        'dialplan' => '_NXXXXXXXX _0XXXXXXXXX _00XXX.',
        'emergency' => '112 113',
    ];
    $this->postJson('/api/serving-country/preview', ['country' => 'CUSTOM', 'settings' => $custom])
        ->assertOk()->assertJsonPath('config.dial_code', '39');
    $this->getJson('/api/serving-country')->assertJsonPath('state', 'pending');

    $this->postJson('/api/serving-country', ['country' => 'CUSTOM', 'settings' => $custom])->assertOk();
    $this->postJson('/api/tenants', ['pkey' => 'office', 'description' => 'Office', 'emergency' => '112'])
        ->assertSuccessful();
    $tenant = DB::table('cluster')->where('pkey', 'office')->first();
    expect($tenant->serving_country)->toBe('CUSTOM')
        ->and($tenant->serving_country_prefixes)->toBe('00:')
        ->and((int) $tenant->countrycode)->toBe(39)
        ->and($tenant->emergency)->toBe('112');

    $this->postJson('/api/tenants', ['pkey' => 'other', 'description' => 'Other', 'serving_country' => 'FR'])
        ->assertStatus(422);
    $this->putJson('/api/tenants/default', ['countrycode' => 44])->assertStatus(422);
});

test('invalid country choices leave the instance pending', function () {
    pendingServingCountry();
    foreach ([
        [],
        ['country' => 'ES'],
        ['country' => 'CUSTOM'],
        ['country' => 'FR', 'settings' => ['dialplan' => '_0XXX.,1,Hangup()']],
        ['country' => 'FR', 'settings' => ['emergency' => '']],
    ] as $body) {
        $this->postJson('/api/serving-country', $body)->assertStatus(422);
    }
    $this->getJson('/api/serving-country')->assertJsonPath('state', 'pending');

    $this->postJson('/api/serving-country', [
        'country' => 'FR',
        'settings' => ['dialplan' => '_0XXXXXXXXX', 'transform' => '00:+ 0:+33'],
    ])->assertOk()->assertJsonPath('config.dialplan', '_0XXXXXXXXX');
});

test('country selection respects the CoS seed switch and admin permissions', function () {
    pendingServingCountry();
    $user = new User([
        'name' => 'Tenant',
        'email' => 'tenant@example.com',
        'abilities' => ['tenant'],
        'allowed_clusters' => [],
        'portable' => false,
    ]);
    $user->id = 2;
    Sanctum::actingAs($user, ['tenant']);
    $this->getJson('/api/serving-country')->assertOk();
    $this->postJson('/api/serving-country', ['country' => 'FR'])->assertForbidden();

    $user->abilities = ['admin'];
    Sanctum::actingAs($user, ['admin']);
    $this->postJson('/api/serving-country', ['country' => 'FR'])->assertOk();
    config(['pbx3_ops.cos_highrisk_seed' => false]);
    $this->postJson('/api/tenants', ['pkey' => 'office', 'description' => 'Office'])->assertSuccessful();
    expect(DB::table('cos')->count())->toBe(0);
});

test('existing installations retain their numbering settings', function () {
    $this->getJson('/api/serving-country')->assertOk()->assertJsonPath('state', 'legacy');
    Pbx3ServingCountry::migrate(DB::connection()->getPdo());
    $this->postJson('/api/serving-country', ['country' => 'FR'])->assertStatus(409);
    $this->postJson('/api/tenants', ['pkey' => 'office', 'description' => 'Office', 'countrycode' => 44])
        ->assertSuccessful();

    $tenant = DB::table('cluster')->where('pkey', 'office')->first();
    expect((int) $tenant->countrycode)->toBe(44)
        ->and($tenant->serving_country)->toBeNull();
});
