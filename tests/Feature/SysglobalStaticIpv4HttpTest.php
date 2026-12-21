<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['database.default' => 'sqlite']);
    config(['database.connections.sqlite.database' => ':memory:']);
    config(['database.connections.sqlite.prefix' => '']);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('globals', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey')->default('global');
        $table->string('staticipv4')->nullable();
        $table->string('sitename')->nullable();
        $table->string('mycommit')->default('NO');
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'shortuid' => '08jzwn',
        'pkey' => 'global',
        'staticipv4' => null,
        'sitename' => 'lab',
        'mycommit' => 'NO',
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

test('admin can set and clear staticipv4', function () {
    $res = $this->putJson('/api/sysglobals', ['staticipv4' => '192.168.1.40']);
    $res->assertOk()->assertJsonFragment(['staticipv4' => '192.168.1.40']);
    expect(DB::table('globals')->value('staticipv4'))->toBe('192.168.1.40');
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');

    $clear = $this->putJson('/api/sysglobals', ['staticipv4' => '']);
    $clear->assertOk()->assertJsonFragment(['staticipv4' => null]);
    expect(DB::table('globals')->value('staticipv4'))->toBeNull();
});

test('rejects invalid staticipv4 values', function (string $bad) {
    $res = $this->putJson('/api/sysglobals', ['staticipv4' => $bad]);
    $res->assertStatus(422);
    expect($res->json())->toHaveKey('staticipv4');
    expect(DB::table('globals')->value('staticipv4'))->toBeNull();
})->with([
    'hostname' => ['pbx.example.com'],
    'cidr' => ['192.168.1.40/32'],
    'injection' => ['192.168.1.40; reboot'],
    'ipv6' => ['fe80::1'],
]);
