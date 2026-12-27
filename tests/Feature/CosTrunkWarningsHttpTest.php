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

test('saving a trunk and checking commit report CoS warnings', function () {
    $this->getJson('/api/syscommands/commitstatus')->assertOk()->assertJsonMissing(['cos_warnings']);

    $res = $this->putJson('/api/trunks/trunk1', ['transform' => '']);
    $res->assertOk();
    expect($res->json('cos_warnings.0'))->toContain("Trunk 'Carrier'");

    $status = $this->getJson('/api/syscommands/commitstatus')->assertOk();
    expect($status->json('cos_warnings.0'))->toContain('separate +E.164');

    DB::table('trunks')->insert(['id' => 'egress', 'pkey' => 'Egress', 'transform' => '']);
    $status = $this->getJson('/api/syscommands/commitstatus')->assertOk();
    expect(implode(' ', $status->json('cos_warnings')))->toContain('fleet calls');

    DB::table('globals')->update(['cosstart' => 'OFF']);
    $this->getJson('/api/syscommands/commitstatus')->assertOk()->assertJsonMissing(['cos_warnings']);
});

test('trunk CoS mappings are validated and saved', function () {
    $map = "101\n5551234=+4419245551234";
    $this->putJson('/api/trunks/trunk1', ['cos_map' => $map])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('cos_map'))->toBe($map);

    foreach (['01924910444', '101=101', '555=abc', '101 101', str_repeat('1', 1024)] as $bad) {
        $this->putJson('/api/trunks/trunk1', ['cos_map' => $bad])
            ->assertStatus(422)->assertJsonStructure(['cos_map']);
    }

    $this->putJson('/api/trunks/trunk1', ['cos_map' => null])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('cos_map'))->toBeNull();
});

test('older databases can still save trunks', function () {
    Schema::table('trunks', fn (Blueprint $table) => $table->dropColumn('cos_map'));
    $this->putJson('/api/trunks/trunk1', ['description' => 'Updated'])->assertOk();
    $this->putJson('/api/trunks/trunk1', ['cos_map' => '101'])
        ->assertStatus(422)->assertJsonStructure(['cos_map']);
});

test('creating a trunk returns a CoS warning', function () {
    $res = $this->postJson('/api/trunks', [
        'pkey' => 'NewCarrier', 'technology' => 'SIP',
        'username' => 'NewCarrier', 'host' => '192.0.2.10',
        'cos_map' => '101',
    ]);
    $res->assertSuccessful();
    expect($res->json('cos_warnings.0'))->toContain("Trunk 'NewCarrier'");
    expect(DB::table('trunks')->where('pkey', 'NewCarrier')->value('cos_map'))->toBe('101');
});
