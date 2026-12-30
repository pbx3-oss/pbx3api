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
        $table->string('cos_map')->nullable();
        $table->string('send_pai')->nullable();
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

test('solo trunk P-Asserted-Identity can be enabled and disabled', function () {
    $this->putJson('/api/trunks/trunk1', ['send_pai' => 'YES'])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('send_pai'))->toBe('YES');

    $this->putJson('/api/trunks/trunk1', ['description' => 'Updated'])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('send_pai'))->toBe('YES');

    $this->putJson('/api/trunks/trunk1', ['send_pai' => 'maybe'])
        ->assertStatus(422)->assertJsonStructure(['send_pai']);

    $this->putJson('/api/trunks/trunk1', ['send_pai' => 'NO'])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('send_pai'))->toBe('NO');

    $this->postJson('/api/trunks', [
        'pkey' => 'NewCarrier', 'technology' => 'SIP',
        'username' => 'NewCarrier', 'host' => '192.0.2.10',
        'send_pai' => 'YES',
    ])->assertSuccessful();
    expect(DB::table('trunks')->where('pkey', 'NewCarrier')->value('send_pai'))->toBe('YES');
});

test('older databases still allow trunk updates without P-Asserted-Identity setting', function () {
    Schema::table('trunks', fn (Blueprint $table) => $table->dropColumn('send_pai'));
    $this->putJson('/api/trunks/trunk1', ['description' => 'Updated'])->assertOk();
    $this->putJson('/api/trunks/trunk1', ['send_pai' => 'YES'])
        ->assertStatus(422)->assertJsonStructure(['send_pai']);
});

test('fleet egress identity remains controlled by the SBC', function () {
    config(['pbx3_fleet.mode' => true]);
    DB::table('trunks')->insert([
        'id' => 'egress', 'shortuid' => 'egress', 'pkey' => 'Egress',
        'active' => 'YES', 'transform' => '00:+ 0:+44',
    ]);
    $this->putJson('/api/trunks/egress', ['send_pai' => 'NO', 'description' => 'Fleet'])->assertOk();
    expect(DB::table('trunks')->where('id', 'egress')->value('send_pai'))->toBeNull();
});
