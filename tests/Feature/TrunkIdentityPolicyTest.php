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
        $table->string('pkey');
        $table->string('cosstart')->default('ON');
        $table->string('mycommit')->default('NO');
    });
    Schema::create('cluster', function (Blueprint $table) {
        $table->string('pkey');
        $table->string('shortuid');
    });
    Schema::create('trunks', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->default('testtn01');
        $table->string('active')->default('YES');
        $table->string('technology')->default('SIP');
        $table->string('peername')->nullable();
        $table->string('description')->nullable();
        $table->string('host')->nullable();
        $table->string('username')->nullable();
        $table->string('trunkname')->nullable();
        $table->string('transform')->nullable();
        $table->string('identity_policy')->nullable();
        foreach (['callprogress', 'closeroute', 'moh', 'openroute', 'swoclip', 'pjsipreg'] as $column) {
            $table->string($column)->nullable();
        }
    });
    DB::table('globals')->insert(['pkey' => 'global', 'cosstart' => 'ON']);
    DB::table('cluster')->insert(['pkey' => 'default', 'shortuid' => 'testtn01']);
    DB::table('trunks')->insert([
        'id' => 'trunk1', 'shortuid' => 'trunk1', 'pkey' => 'Carrier',
        'peername' => 'Carrier', 'transform' => '00:+ 0:+44',
    ]);

    $admin = new User([
        'name' => 'Admin', 'email' => 'admin@example.com',
        'abilities' => ['admin'], 'allowed_clusters' => [], 'portable' => false,
    ]);
    $admin->id = 1;
    Sanctum::actingAs($admin, ['admin']);
});

test('solo trunk identity policy can be saved', function () {
    $policy = 'direct_pai=pbx;same_from=original;cross_pai=tenant;diversion=omit;from_format=national';
    $this->putJson('/api/trunks/trunk1', ['identity_policy' => $policy])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('identity_policy'))->toBe($policy);

    $this->putJson('/api/trunks/trunk1', ['identity_policy' => 'direct_from=nobody'])
        ->assertStatus(422)->assertJsonStructure(['identity_policy']);
});

test('fleet egress identity policy stays on the SBC', function () {
    config(['pbx3_fleet.mode' => true]);
    DB::table('trunks')->insert([
        'id' => 'egress', 'shortuid' => 'egress', 'pkey' => 'Egress',
        'active' => 'YES', 'transform' => '00:+ 0:+44',
    ]);
    $this->putJson('/api/trunks/egress', [
        'identity_policy' => 'direct_pai=pbx',
        'description' => 'Fleet',
    ])->assertOk();
    expect(DB::table('trunks')->where('id', 'egress')->value('identity_policy'))->toBeNull();
});
