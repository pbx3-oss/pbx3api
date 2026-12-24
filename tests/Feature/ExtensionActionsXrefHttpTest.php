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

    Schema::create('cluster', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey')->nullable();
        $table->integer('operator')->nullable();
        $table->integer('sysop')->nullable();
        $table->string('blind_busy')->nullable();
    });

    Schema::create('ipphone', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable()->unique();
        $table->string('pkey');
        $table->string('cluster')->default('default');
        $table->string('device')->nullable();
        $table->string('technology')->default('SIP');
        $table->string('dvrvmail')->nullable();
        $table->string('description')->nullable();
        $table->string('desc')->nullable();
    });

    Schema::create('inroutes', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('cname')->nullable();
        $table->string('openroute')->nullable();
        $table->string('closeroute')->nullable();
        $table->string('entry_dest')->nullable();
    });

    Schema::create('queue', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('cname')->nullable();
        $table->string('members')->nullable();
        $table->string('outcome')->nullable();
    });

    Schema::create('ivrmenu', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('cname')->nullable();
        $table->string('timeout')->nullable();
        for ($i = 0; $i <= 11; $i++) {
            $table->string('option'.$i)->nullable();
        }
    });

    Schema::create('appl', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey');
        $table->string('cluster')->nullable();
        $table->string('cname')->nullable();
    });

    DB::table('cluster')->insert([
        'id' => 'tenantaksuid00000000000001',
        'shortuid' => 'tenanta1',
        'pkey' => 'TenantA',
        'operator' => 201,
        'sysop' => 201,
    ]);

    DB::table('ipphone')->insert([
        [
            'id' => 'extksuid000000000000000001',
            'shortuid' => 'exta201',
            'pkey' => '201',
            'cluster' => 'TenantA',
            'device' => 'General SIP',
            'technology' => 'SIP',
            'dvrvmail' => '201',
            'description' => 'Desk',
        ],
        [
            'id' => 'extksuid000000000000000002',
            'shortuid' => 'exta202',
            'pkey' => '202',
            'cluster' => 'TenantA',
            'device' => 'WebRTC',
            'technology' => 'SIP',
            'dvrvmail' => '201',
            'description' => 'Uses 201 box',
        ],
        [
            'id' => 'extksuid000000000000000003',
            'shortuid' => 'exta203',
            'pkey' => '203',
            'cluster' => 'TenantA',
            'device' => 'General SIP',
            'technology' => 'SIP',
            'dvrvmail' => 'None',
            'description' => 'No VM',
        ],
    ]);

    DB::table('inroutes')->insert([
        'id' => 'didksuid000000000000000001',
        'shortuid' => 'dida201',
        'pkey' => '441onal',
        'cluster' => 'TenantA',
        'cname' => 'Main',
        'openroute' => '201',
        'closeroute' => 'None',
        'entry_dest' => null,
    ]);

    DB::table('queue')->insert([
        'id' => 'queueksuid0000000000000001',
        'shortuid' => 'quea201',
        'pkey' => '800',
        'cluster' => 'TenantA',
        'cname' => 'Sales',
        'members' => '201 202',
        'outcome' => '201',
    ]);

    DB::table('ivrmenu')->insert([
        'id' => 'ivrksuid000000000000000001',
        'shortuid' => 'ivra201',
        'pkey' => 'ivr1',
        'cluster' => 'TenantA',
        'cname' => 'Main IVR',
        'timeout' => '20',
        'option0' => '201',
        'option1' => 'AppOne',
    ]);

    DB::table('appl')->insert([
        'id' => 'appksuid000000000000000001',
        'shortuid' => 'appa201',
        'pkey' => 'AppOne',
        'cluster' => 'tenanta1',
        'cname' => 'Night app',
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

test('extension xref lists same-tenant references', function () {
    $res = $this->getJson('/api/extensions/exta201/xref');
    $res->assertOk();
    $labels = collect($res->json('refs'))->pluck('label')->all();
    expect($labels)->toContain('Extension 202 uses this voicemail box');
    expect($labels)->toContain('Inbound Main (openroute)');
    expect($labels)->toContain('Queue Sales (outcome)');
    expect($labels)->toContain('Queue Sales (members)');
    expect($labels)->toContain('IVR Main IVR (option0)');
    expect($labels)->toContain('Tenant TenantA (operator)');
});

test('custom app xref lists ivr destination', function () {
    $res = $this->getJson('/api/customapps/appa201/xref');
    $res->assertOk();
    $labels = collect($res->json('refs'))->pluck('label')->all();
    expect($labels)->toContain('IVR Main IVR (option1)');
});

test('voicemail context is tenant shortuid', function () {
    $vm = new \App\Support\VoicemailAdmin();
    expect($vm->tenantContext('TenantA'))->toBe('tenanta1');
    expect($vm->tenantContext('tenanta1'))->toBe('tenanta1');
});

test('voicemail delete rejects extension with no mailbox', function () {
    $this->postJson('/api/extensions/exta203/voicemail-delete')
        ->assertStatus(422);
});

test('phone notify rejects webrtc', function () {
    $this->postJson('/api/extensions/exta202/phone-notify')
        ->assertStatus(422);
});
