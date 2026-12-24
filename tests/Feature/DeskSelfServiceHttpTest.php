<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['database.default' => 'sqlite']);
    config(['database.connections.sqlite.database' => ':memory:']);
    config(['database.connections.sqlite.prefix' => '']);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->json('abilities')->nullable();
        $table->json('allowed_clusters')->nullable();
        $table->boolean('portable')->default(true);
        $table->string('endpoint')->nullable();
        $table->string('extension_id')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id();
        $table->morphs('tokenable');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });

    Schema::create('cluster', function (Blueprint $table) {
        $table->string('id')->nullable();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
    });

    Schema::create('ipphone', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('desc')->nullable();
        $table->string('cname')->nullable();
        $table->string('cellphone')->nullable();
        $table->string('celltwin')->nullable();
        $table->string('vmailfwd')->nullable();
        $table->string('dvrvmail')->nullable();
        $table->string('technology')->nullable();
        $table->string('device')->nullable();
        $table->string('callerid')->nullable();
    });

    DB::table('cluster')->insert([
        'id' => 'tenantaksuid00000000000001',
        'shortuid' => 'tenanta1',
        'pkey' => 'TenantA',
    ]);

    DB::table('ipphone')->insert([
        'id' => 'extid000000000000000000001',
        'shortuid' => 'desk0001',
        'pkey' => '101',
        'cluster' => 'tenanta1',
        'desc' => 'Alice',
        'dvrvmail' => '101',
        'technology' => 'SIP',
        'device' => 'General SIP',
        'celltwin' => 'OFF',
    ]);
});

afterEach(function () {
    Schema::dropIfExists('ipphone');
    Schema::dropIfExists('cluster');
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('users');
});

function deskAdmin(): User
{
    return User::query()->create([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['admin'],
        'portable' => false,
    ]);
}

test('admin can create a desk user linked to an extension', function () {
    Sanctum::actingAs(deskAdmin(), ['admin']);

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Alice Desk',
        'email' => 'alice@example.com',
        'password' => 'Secret1!',
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'extension_id' => 'extid000000000000000000001',
    ]);

    $response->assertCreated();
    $user = User::query()->where('email', 'alice@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->extension_id)->toBe('extid000000000000000000001')
        ->and($user->abilities)->toBe(['desk']);
});

test('desk ability requires a linked extension', function () {
    Sanctum::actingAs(deskAdmin(), ['admin']);

    $this->postJson('/api/auth/register', [
        'name' => 'No Desk',
        'email' => 'nodesk@example.com',
        'password' => 'Secret1!',
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
    ])->assertStatus(422);
});

test('one extension cannot link to two users', function () {
    Sanctum::actingAs(deskAdmin(), ['admin']);

    $this->postJson('/api/auth/register', [
        'name' => 'Alice Desk',
        'email' => 'alice@example.com',
        'password' => 'Secret1!',
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'extension_id' => 'extid000000000000000000001',
    ])->assertCreated();

    $this->postJson('/api/auth/register', [
        'name' => 'Bob Desk',
        'email' => 'bob@example.com',
        'password' => 'Secret1!',
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'extension_id' => 'extid000000000000000000001',
    ])->assertStatus(422);
});

test('desk user cannot list tenant extensions', function () {
    $desk = User::query()->create([
        'name' => 'Alice Desk',
        'email' => 'alice@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
        'extension_id' => 'extid000000000000000000001',
    ]);
    Sanctum::actingAs($desk, ['desk']);

    $this->getJson('/api/extensions')->assertForbidden();
    $this->getJson('/api/auth/users')->assertForbidden();
});

test('desk user whoami includes desk summary and hides leftover endpoint', function () {
    $desk = User::query()->create([
        'name' => 'Alice Desk',
        'email' => 'alice@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
        'endpoint' => '101',
        'extension_id' => 'extid000000000000000000001',
    ]);
    Sanctum::actingAs($desk, ['desk']);

    $this->getJson('/api/auth/whoami')
        ->assertOk()
        ->assertJsonPath('extension_id', 'extid000000000000000000001')
        ->assertJsonPath('desk.pkey', '101')
        ->assertJsonMissingPath('endpoint');
});

test('tenant user without desk ability cannot open my-desk', function () {
    $tenant = User::query()->create([
        'name' => 'Tenant',
        'email' => 'tenant@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['tenant'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
        'extension_id' => 'extid000000000000000000001',
    ]);
    Sanctum::actingAs($tenant, ['tenant']);

    $this->getJson('/api/my-desk')->assertForbidden();
});

test('admin with a linked desk can open my-desk', function () {
    $admin = deskAdmin();
    $admin->extension_id = 'extid000000000000000000001';
    $admin->save();
    Sanctum::actingAs($admin, ['admin']);

    $this->getJson('/api/my-desk')
        ->assertOk()
        ->assertJsonPath('desk.pkey', '101');
});

test('tenant plus desk can open my-desk and keep tenant panels', function () {
    $user = User::query()->create([
        'name' => 'Tenant Desk',
        'email' => 'tenantdesk@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['tenant', 'desk'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
        'extension_id' => 'extid000000000000000000001',
    ]);
    Sanctum::actingAs($user, ['tenant', 'desk']);

    $this->getJson('/api/my-desk')->assertOk()->assertJsonPath('desk.pkey', '101');
    $this->getJson('/api/extensions')->assertOk();
});

test('desk user cannot originate via admin AMI', function () {
    $desk = User::query()->create([
        'name' => 'Alice Desk',
        'email' => 'alice@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
        'extension_id' => 'extid000000000000000000001',
    ]);
    Sanctum::actingAs($desk, ['desk']);

    $this->postJson('/api/astamis/originate', [
        'channel' => 'PJSIP/desk0001',
        'exten' => '102',
        'context' => 'tenanta1',
    ])->assertForbidden();
    $this->getJson('/api/helpcore')->assertForbidden();
    $this->getJson('/api/cdr')->assertForbidden();
    $this->getJson('/api/recordings')->assertForbidden();
});
