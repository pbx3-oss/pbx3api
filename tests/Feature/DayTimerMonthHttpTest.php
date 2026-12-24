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
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('globals', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('pkey')->default('global');
        $table->string('mycommit')->default('NO');
    });

    Schema::create('cluster', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->string('pkey')->nullable();
    });

    Schema::create('dateseg', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('shortuid')->nullable();
        $table->integer('pkey')->nullable();
        $table->string('cluster')->nullable();
        $table->string('active')->default('YES');
        $table->string('cname')->nullable();
        $table->string('description')->nullable();
        $table->string('dayofweek')->nullable();
        $table->string('datemonth')->nullable();
        $table->string('month')->nullable();
        $table->string('mode')->nullable();
        $table->integer('priority')->default(0);
        $table->string('timespan')->nullable();
        $table->string('state')->nullable();
    });

    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'pkey' => 'global',
        'mycommit' => 'NO',
    ]);

    DB::table('cluster')->insert([
        'id' => 'defaultksuid000000000000001',
        'shortuid' => 'default1',
        'pkey' => 'default',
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

test('day timer create stores month and date of month', function () {
    $this->postJson('/api/daytimers', [
        'cluster' => 'default',
        'dayofweek' => 'mon-fri',
        'month' => 'dec',
        'datemonth' => '25',
        'timespan' => '09:00-17:00',
        'mode' => 'closed',
        'priority' => 1,
    ])->assertSuccessful();

    $row = DB::table('dateseg')->first();
    expect($row->month)->toBe('dec');
    expect($row->datemonth)->toBe('25');
});

test('day timer create defaults month and date to any', function () {
    $this->postJson('/api/daytimers', [
        'cluster' => 'default',
        'dayofweek' => '*',
        'timespan' => '*',
        'mode' => 'open',
    ])->assertSuccessful();

    $row = DB::table('dateseg')->first();
    expect($row->month)->toBe('*');
    expect($row->datemonth)->toBe('*');
});
