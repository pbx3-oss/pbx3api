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
        $table->string('clusterclid')->nullable();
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
        'clusterclid' => '01924919766',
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
});

test('tenant CLID accepts national digits and +E.164', function () {
    $this->putJson('/api/tenants/default', [
        'clusterclid' => '01924919766',
    ])->assertSuccessful();
    expect(DB::table('cluster')->where('pkey', 'default')->value('clusterclid'))->toBe('01924919766');

    $this->putJson('/api/tenants/default', [
        'clusterclid' => '+441924919766',
    ])->assertSuccessful();
    expect(DB::table('cluster')->where('pkey', 'default')->value('clusterclid'))->toBe('+441924919766');
});

test('tenant CLID rejects letters and misplaced plus', function () {
    $this->putJson('/api/tenants/default', [
        'clusterclid' => 'ABC',
    ])->assertStatus(422);

    $this->putJson('/api/tenants/default', [
        'clusterclid' => '44+1924919766',
    ])->assertStatus(422);

    expect(DB::table('cluster')->where('pkey', 'default')->value('clusterclid'))->toBe('01924919766');
});
