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
        $table->increments('id');
        $table->string('name')->nullable();
        $table->string('email')->nullable();
        $table->string('password')->nullable();
        $table->string('abilities')->nullable();
    });

    Schema::create('trunks', function (Blueprint $table) {
        $table->string('pkey')->primary();
        $table->string('active')->nullable();
    });

    DB::table('users')->insert([
        'id' => 1,
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'password' => Hash::make('Secret1!'),
        'abilities' => json_encode(['admin']),
    ]);
});

function pbx3FactoryAdmin(): void
{
    $user = User::query()->find(1);
    Sanctum::actingAs($user, ['admin']);
}

function pbx3FactoryTenant(): void
{
    $user = new User([
        'name' => 'Tenant User',
        'email' => 'tenantuser@example.com',
        'abilities' => ['tenant'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => false,
    ]);
    $user->id = 2;
    Sanctum::actingAs($user, ['tenant']);
}

test('tenant cannot factory reset', function () {
    pbx3FactoryTenant();
    $this->postJson('/api/factory-reset', [
        'password' => 'Secret1!',
        'logs' => true,
    ])->assertForbidden();
});

test('factory reset requires current password', function () {
    pbx3FactoryAdmin();
    $this->postJson('/api/factory-reset', [
        'password' => 'wrong-password',
        'logs' => true,
    ])->assertStatus(422);
});

test('factory reset requires at least one flag', function () {
    pbx3FactoryAdmin();
    $this->postJson('/api/factory-reset', [
        'password' => 'Secret1!',
    ])->assertStatus(422);
});
