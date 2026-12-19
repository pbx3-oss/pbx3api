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
        $table->string('edomain')->nullable();
        $table->string('sendedomain')->default('YES');
        $table->string('sitename')->nullable();
        $table->string('mycommit')->default('NO');
    });

    Schema::create('trunks', function (Blueprint $table) {
        $table->string('pkey');
        $table->string('active')->default('YES');
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'shortuid' => '08jzwn',
        'pkey' => 'global',
        'edomain' => null,
        'sendedomain' => 'YES',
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

test('admin can set edomain to an IPv4 address or hostname and toggle sendedomain', function () {
    $resIp = $this->putJson('/api/sysglobals', [
        'edomain' => '203.0.113.10',
        'sendedomain' => 'NO',
    ]);
    $resIp->assertOk()->assertJsonFragment([
        'edomain' => '203.0.113.10',
        'sendedomain' => 'NO',
    ]);
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');

    DB::table('globals')->update(['mycommit' => 'NO']);

    $resHost = $this->putJson('/api/sysglobals', [
        'edomain' => 'pbx.example.com',
        'sendedomain' => 'YES',
    ]);
    $resHost->assertOk()->assertJsonFragment([
        'edomain' => 'pbx.example.com',
        'sendedomain' => 'YES',
    ]);
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');
});

test('admin can clear edomain to null or empty string', function () {
    DB::table('globals')->update(['edomain' => '203.0.113.10']);

    $resNull = $this->putJson('/api/sysglobals', ['edomain' => null]);
    $resNull->assertOk()->assertJsonFragment(['edomain' => null]);
    expect(DB::table('globals')->value('edomain'))->toBeNull();

    DB::table('globals')->update(['edomain' => 'pbx.example.com', 'mycommit' => 'NO']);

    $resEmpty = $this->putJson('/api/sysglobals', ['edomain' => '']);
    $resEmpty->assertOk()->assertJsonFragment(['edomain' => null]);
    expect(DB::table('globals')->value('edomain'))->toBeNull();
    expect(DB::table('globals')->value('mycommit'))->toBe('YES');
});

test('omitting edomain and sendedomain preserves existing values', function () {
    DB::table('globals')->update([
        'edomain' => '203.0.113.10',
        'sendedomain' => 'NO',
    ]);

    $res = $this->putJson('/api/sysglobals', ['sitename' => 'updated']);
    $res->assertOk()->assertJsonFragment([
        'edomain' => '203.0.113.10',
        'sendedomain' => 'NO',
        'sitename' => 'updated',
    ]);
});

test('rejects invalid edomain values', function (string $bad) {
    $res = $this->putJson('/api/sysglobals', ['edomain' => $bad]);
    $res->assertStatus(422);
    expect($res->json())->toHaveKey('edomain');
    expect(DB::table('globals')->value('edomain'))->toBeNull();
})->with([
    'newline injection' => ["203.0.113.10\nfoo=bar"],
    'spaces' => ['203.0.113.10 extra'],
    'scheme' => ['https://pbx.example.com'],
    'port' => ['pbx.example.com:5060'],
    'double dot' => ['pbx..example.com'],
    'dollar sign' => ['$externip'],
    'semicolon' => ['203.0.113.10;comment'],
]);
