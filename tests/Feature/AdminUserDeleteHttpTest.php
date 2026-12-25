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
});

afterEach(function () {
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('users');
});

function deleteTestAdmin(): User
{
    return User::query()->create([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['admin'],
        'portable' => false,
    ]);
}

test('admin user cannot be deleted', function () {
    $admin = deleteTestAdmin();
    Sanctum::actingAs($admin, ['admin']);

    $this->deleteJson('/api/auth/users/'.$admin->id)
        ->assertStatus(422)
        ->assertJson(['message' => 'Admin users cannot be deleted.']);

    expect(User::query()->find($admin->id))->not->toBeNull();
});

test('second admin user cannot be deleted', function () {
    $admin = deleteTestAdmin();
    $otherAdmin = User::query()->create([
        'name' => 'Ops',
        'email' => 'ops@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['admin'],
        'portable' => false,
    ]);
    Sanctum::actingAs($admin, ['admin']);

    $this->deleteJson('/api/auth/users/'.$otherAdmin->id)
        ->assertStatus(422)
        ->assertJson(['message' => 'Admin users cannot be deleted.']);

    expect(User::query()->find($otherAdmin->id))->not->toBeNull();
});

test('non-admin user can still be deleted', function () {
    $admin = deleteTestAdmin();
    $desk = User::query()->create([
        'name' => 'Lab Desk',
        'email' => 'desk@example.com',
        'password' => Hash::make('password'),
        'abilities' => ['desk'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => true,
    ]);
    Sanctum::actingAs($admin, ['admin']);

    $this->deleteJson('/api/auth/users/'.$desk->id)
        ->assertOk()
        ->assertJson(['message' => 'Successfully deleted user '.$desk->id]);

    expect(User::query()->find($desk->id))->toBeNull()
        ->and(User::query()->find($admin->id))->not->toBeNull();
});

test('admin tokens can still be revoked', function () {
    $admin = deleteTestAdmin();
    Sanctum::actingAs($admin, ['admin']);

    $this->deleteJson('/api/auth/users/revoke/'.$admin->id)
        ->assertOk();

    expect(User::query()->find($admin->id))->not->toBeNull();
});
