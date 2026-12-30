<?php

use App\Models\User;
use App\Services\Tenant\SeedCosHighRiskOnTenantCreate;
use App\Services\Tenant\TenantCountryMobility;
use App\Services\Tenant\TenantMobilityService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 2).'/resources/pbx3/serving-country.php';

function countryChangeTenant(string $id, string $pkey, ?string $country, int $dial): void
{
    $c = $country !== null ? Pbx3ServingCountry::presets()[$country] : null;
    DB::table('cluster')->insert([
        'id' => $id.'id',
        'shortuid' => $id,
        'pkey' => $pkey,
        'description' => ucfirst($pkey),
        'active' => 'YES',
        'countrycode' => $dial,
        'emergency' => $c['emergency'] ?? '999 112 911',
        'serving_country' => $country,
        'serving_country_config' => $c ? Pbx3ServingCountry::json($c) : null,
        'serving_country_prefixes' => $c ? Pbx3ServingCountry::prefixes($c) : null,
    ]);
}

beforeEach(function () {
    $dir = sys_get_temp_dir().'/pbx3-country-change-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $this->countryDir = $dir;
    $sql = dirname(__DIR__, 2).'/../pbx3/pbx3-1/opt/pbx3/db/db_sql';
    $db = new PDO('sqlite:'.$dir.'/db.sqlite');
    foreach (['instance', 'tenant', 'laravel'] as $name) {
        $db->exec(file_get_contents("{$sql}/sqlite_create_{$name}.sql"));
    }
    $db = null;
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $dir.'/db.sqlite',
        'database.connections.sqlite.prefix' => '',
        'pbx3_fleet.mode' => false,
        'pbx3_fleet.service_token' => 'test-fleet-token',
        'pbx3_directory.tenant_schema_sql' => $sql.'/sqlite_create_tenant.sql',
        'pbx3_directory.tenant_export_dir' => $dir,
        'pbx3_directory.tenant_sounds_root' => $dir.'/sounds',
        'pbx3_directory.tenant_moh_root' => $dir.'/moh',
    ]);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    $gb = Pbx3ServingCountry::presets()['GB'];
    DB::table('globals')->insert([
        'id' => 'globalksuid0000000000000001',
        'pkey' => 'global',
        'emergency' => '999 112',
        'default_outbound_dialplan' => $gb['dialplan'],
        'serving_country_state' => 'selected',
        'serving_country' => 'GB',
        'serving_country_config' => Pbx3ServingCountry::json($gb),
        'mycommit' => 'NO',
    ]);
    countryChangeTenant('default1', 'default', 'GB', 44);
    countryChangeTenant('office01', 'office', 'GB', 44);
    DB::table('trunks')->insert([
        'id' => 'trunk1', 'pkey' => 'OfficeTrunk', 'cluster' => 'office01', 'active' => 'YES',
        'transform' => $gb['transform'], 'inbound_transform' => $gb['inbound_transform'],
        'password' => 'secret-trunk-password',
    ]);
    DB::table('route')->insert([
        ['id' => 'route1', 'pkey' => 'MainOut', 'cluster' => 'office01', 'dialplan' => $gb['dialplan'], 'path1' => 'OfficeTrunk', 'active' => 'YES'],
        ['id' => 'route2', 'pkey' => 'CustomOut', 'cluster' => 'office01', 'dialplan' => $gb['dialplan'].' _12345', 'path1' => 'OfficeTrunk', 'active' => 'YES'],
    ]);
    $seed = app(SeedCosHighRiskOnTenantCreate::class);
    $uk = $seed->loadDialplanSections('uk');
    DB::table('cos')->insert([
        ['id' => 'cos1', 'pkey' => 'HR_OFFSHORE', 'cluster' => 'office01', 'dialplan' => $uk['OFFSHORE'], 'active' => 'YES'],
        ['id' => 'cos2', 'pkey' => 'HR_UK070', 'cluster' => 'office01', 'dialplan' => $uk['PERSONAL'], 'active' => 'YES'],
    ]);

    $admin = new User(['name' => 'Admin', 'email' => 'admin@example.com', 'abilities' => ['admin'], 'allowed_clusters' => [], 'portable' => false]);
    $admin->id = 1;
    Sanctum::actingAs($admin, ['admin']);
});

afterEach(function () {
    DB::disconnect('sqlite');
    $dir = $this->countryDir;
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
});

test('country change previews and preserves customized settings unless accepted', function () {
    $us = Pbx3ServingCountry::presets()['US'];
    $gb = Pbx3ServingCountry::presets()['GB'];
    $preview = $this->postJson('/api/serving-country/tenants/office01/preview', ['country' => 'US'])
        ->assertOk()->json();
    $changes = collect($preview['changes']);
    expect($changes->pluck('category')->unique()->all())->toContain('routes', 'transforms', 'cos', 'emergency');
    $custom = $changes->firstWhere('label', 'Outbound route CustomOut');
    expect($custom['customized'])->toBeTrue()->and($custom['default_apply'])->toBeFalse();
    expect(DB::table('cluster')->where('shortuid', 'office01')->value('serving_country'))->toBe('GB');

    $accept = $changes->where('default_apply', true)->pluck('id')->values()->all();
    $this->putJson('/api/serving-country/tenants/office01', [
        'country' => 'US', 'preview_token' => $preview['preview_token'], 'accept' => $accept,
    ])->assertOk();

    $t = DB::table('cluster')->where('shortuid', 'office01')->first();
    expect($t->serving_country)->toBe('US')
        ->and((int) $t->countrycode)->toBe(1)
        ->and($t->emergency)->toBe($us['emergency'])
        ->and(DB::table('route')->where('id', 'route1')->value('dialplan'))->toBe($us['dialplan'])
        ->and(DB::table('route')->where('id', 'route2')->value('dialplan'))->toBe($gb['dialplan'].' _12345')
        ->and(DB::table('trunks')->where('id', 'trunk1')->value('transform'))->toBe($us['transform'])
        ->and(DB::table('cos')->where('id', 'cos2')->value('active'))->toBe('NO')
        ->and(DB::table('globals')->value('serving_country'))->toBe('GB')
        ->and(DB::table('globals')->value('mycommit'))->toBe('YES');

    $this->getJson('/api/serving-country/tenants/office01')->assertOk()
        ->assertJsonPath('history.0.actor', 'admin@example.com')
        ->assertJsonPath('history.0.from_country', 'GB')
        ->assertJsonPath('history.0.to_country', 'US');
});

test('country change rejects stale previews and direct updates', function () {
    $preview = $this->postJson('/api/serving-country/tenants/office01/preview', ['country' => 'US'])->assertOk()->json();
    DB::table('route')->where('id', 'route1')->update(['dialplan' => '_0XXX. _00XX. _55555']);
    $this->putJson('/api/serving-country/tenants/office01', [
        'country' => 'US', 'preview_token' => $preview['preview_token'], 'accept' => [],
    ])->assertStatus(409);
    $this->putJson('/api/serving-country/tenants/office01', ['country' => 'US'])->assertStatus(422);
    $this->putJson('/api/tenants/office01', ['serving_country' => 'US'])->assertStatus(422);
    expect(DB::table('cluster')->where('shortuid', 'office01')->value('serving_country'))->toBe('GB');
});

test('changing one tenant keeps shared trunks unchanged', function () {
    $gb = Pbx3ServingCountry::presets()['GB'];
    $ie = Pbx3ServingCountry::presets()['IE'];
    DB::table('route')->insert([
        'id' => 'route3', 'pkey' => 'MainOut', 'cluster' => 'default1', 'dialplan' => $gb['dialplan'],
        'path1' => 'OfficeTrunk', 'active' => 'YES',
    ]);
    $preview = $this->postJson('/api/serving-country/tenants/office01/preview', ['country' => 'IE'])->assertOk()->json();
    $accept = collect($preview['changes'])->where('default_apply', true)->pluck('id')->values()->all();
    expect($accept)->toContain('tenant:transform');
    $this->putJson('/api/serving-country/tenants/office01', [
        'country' => 'IE', 'preview_token' => $preview['preview_token'], 'accept' => $accept,
    ])->assertOk();
    expect(DB::table('trunks')->where('id', 'trunk1')->value('transform'))->toBe($gb['transform'])
        ->and(DB::table('cluster')->where('shortuid', 'office01')->value('serving_country_transform'))->toBe($ie['transform']);
});

test('tenant administrators can only view their own tenant country', function () {
    $user = new User(['name' => 'Tenant', 'email' => 'tenant@example.com', 'abilities' => ['tenant'], 'allowed_clusters' => ['office01'], 'portable' => false]);
    $user->id = 2;
    Sanctum::actingAs($user, ['tenant']);
    $response = $this->getJson('/api/serving-country/tenants/office01')->assertOk()
        ->assertJsonPath('can_edit', false)->assertJsonPath('serving_country', 'GB');
    expect($response->json())->not->toHaveKey('history');
    $this->getJson('/api/serving-country/tenants/default1')->assertForbidden();
    $this->postJson('/api/serving-country/tenants/office01/preview', ['country' => 'FR'])->assertForbidden();
    $this->putJson('/api/serving-country/tenants/office01', ['country' => 'FR'])->assertForbidden();
    $this->getJson('/api/serving-country/unresolved')->assertForbidden();
});

test('fleet administrator previews and changes a tenant country', function () {
    $url = '/api/fleet/tenants/office01/serving-country';
    $headers = ['Authorization' => 'Bearer test-fleet-token'];
    $this->postJson($url.'/preview', ['country' => 'DE'])->assertUnauthorized();
    $preview = $this->postJson($url.'/preview', ['country' => 'DE'], $headers)->assertOk()->json();
    $this->putJson($url, [
        'country' => 'DE', 'preview_token' => $preview['preview_token'], 'accept' => [], 'fleet_actor' => 'fleet@example.com',
    ], $headers)->assertOk();
    $this->getJson($url.'?include_portability=1', $headers)->assertOk()
        ->assertJsonPath('serving_country', 'DE')
        ->assertJsonPath('country_history.0.from_country', 'GB')
        ->assertJsonPath('country_history.0.to_country', 'DE');
    expect(DB::table('serving_country_audit')->value('actor'))->toBe('fleet:fleet@example.com');
});

test('upgrade assigns unique dial codes and asks about shared ones', function () {
    DB::table('globals')->update(['serving_country_state' => null, 'serving_country' => null, 'serving_country_config' => null]);
    DB::table('cluster')->update(['serving_country' => null, 'serving_country_config' => null, 'serving_country_prefixes' => null]);
    countryChangeTenant('america1', 'america', null, 1);
    countryChangeTenant('russia01', 'russia', null, 7);
    $routes = DB::table('route')->get()->toJson();
    $trunks = DB::table('trunks')->get()->toJson();
    $cos = DB::table('cos')->get()->toJson();

    $result = Pbx3ServingCountry::upgrade(DB::connection()->getPdo());
    expect($result['assigned'])->toBe(['default1' => 'GB', 'office01' => 'GB'])
        ->and($result['needs_choice'])->toBe(['america1', 'russia01'])
        ->and(DB::table('route')->get()->toJson())->toBe($routes)
        ->and(DB::table('trunks')->get()->toJson())->toBe($trunks)
        ->and(DB::table('cos')->get()->toJson())->toBe($cos)
        ->and(DB::table('cluster')->where('shortuid', 'office01')->value('emergency'))->toBe('999 112')
        ->and(DB::table('globals')->value('serving_country'))->toBe('GB');

    expect(Pbx3ServingCountry::upgrade(DB::connection()->getPdo())['assigned'])->toBe([]);
    $this->getJson('/api/serving-country/unresolved')->assertOk()
        ->assertJsonCount(2, 'tenants')
        ->assertJsonPath('tenants.0.choices', ['US', 'CA'])
        ->assertJsonPath('tenants.1.choices', []);

    $preview = $this->postJson('/api/serving-country/tenants/america1/preview', ['country' => 'CA'])->assertOk()->json();
    expect($preview['initial_assignment'])->toBeTrue();
    expect(collect($preview['changes'])->where('default_apply', true)->count())->toBe(0);
    $this->putJson('/api/serving-country/tenants/america1', [
        'country' => 'CA', 'preview_token' => $preview['preview_token'], 'accept' => [],
    ])->assertOk();
    expect(DB::table('cluster')->where('shortuid', 'america1')->value('serving_country'))->toBe('CA')
        ->and(DB::table('cluster')->where('shortuid', 'america1')->value('emergency'))->toBe('999 112 911');
});

test('tenant export and import preserve country emergency numbers and transforms', function () {
    config(['pbx3_fleet.mode' => true]);
    $gb = Pbx3ServingCountry::presets()['GB'];
    $fr = Pbx3ServingCountry::presets()['FR'];
    DB::table('trunks')->insert([
        'id' => 'egress', 'pkey' => 'Egress', 'cluster' => 'default', 'active' => 'YES', 'transform' => $gb['transform'],
    ]);
    DB::table('cluster')->where('shortuid', 'office01')->update([
        'emergency' => null,
        'serving_country_transform' => '0:+44 00:+ 8:+448',
    ]);

    $mobility = app(TenantMobilityService::class);
    $export = $mobility->export('office01');
    $meta = $export['manifest']['serving_country'];
    expect($meta['country'])->toBe('GB')
        ->and($meta['emergency'])->toBe('999 112')
        ->and($meta['tenant_transform'])->toBe('0:+44 00:+ 8:+448')
        ->and(json_encode($export['manifest']))->not->toContain('secret-trunk-password');

    DB::table('trunks')->where('id', 'egress')->update(['transform' => $fr['transform']]);
    DB::table('globals')->update(['emergency' => '15 17 18 112']);
    $result = $mobility->import($export['zip_path'], ['replace' => true, 'skip_media' => true]);
    $t = DB::table('cluster')->where('shortuid', 'office01')->first();
    expect($t->serving_country)->toBe('GB')
        ->and($t->emergency)->toBe('999 112')
        ->and($t->serving_country_transform)->toBe('0:+44 00:+ 8:+448')
        ->and($result['serving_country']['country'])->toBe('GB')
        ->and(DB::table('trunks')->where('id', 'egress')->value('transform'))->toBe($fr['transform']);

    // A transform inherited from the source trunk becomes tenant-specific on a different destination.
    DB::table('cluster')->where('shortuid', 'office01')->update(['serving_country_transform' => null]);
    DB::table('trunks')->where('id', 'egress')->update(['transform' => $gb['transform']]);
    $second = $mobility->export('office01', ['output_path' => $this->countryDir.'/second.zip']);
    DB::table('trunks')->where('id', 'egress')->update(['transform' => $fr['transform']]);
    $mobility->import($second['zip_path'], ['replace' => true, 'skip_media' => true]);
    expect(DB::table('cluster')->where('shortuid', 'office01')->value('serving_country_transform'))->toBe($gb['transform']);

    $headers = ['Authorization' => 'Bearer test-fleet-token'];
    $this->postJson('/api/fleet/serving-country/preflight', ['portability' => $meta], $headers)
        ->assertOk()->assertJsonPath('ok', true);
    DB::table('trunks')->where('id', 'egress')->update(['active' => 'NO']);
    $this->postJson('/api/fleet/serving-country/preflight', ['portability' => $meta], $headers)
        ->assertOk()->assertJsonPath('ok', false);
    expect(fn () => $mobility->import($export['zip_path'], ['replace' => true, 'skip_media' => true]))
        ->toThrow(RuntimeException::class, 'Destination has no active carrier trunk');
    expect(DB::table('cluster')->where('shortuid', 'office01')->exists())->toBeTrue();
});

test('import refuses a destination that would lose country settings', function () {
    config(['pbx3_fleet.mode' => true]);
    DB::table('trunks')->insert([
        'id' => 'egress', 'pkey' => 'Egress', 'cluster' => 'default', 'active' => 'YES', 'transform' => '00:+ 0:+44',
    ]);
    $mobility = app(TenantMobilityService::class);
    $export = $mobility->export('office01');
    DB::statement('ALTER TABLE cluster DROP COLUMN serving_country_transform');
    expect(fn () => $mobility->import($export['zip_path'], ['replace' => true, 'skip_media' => true]))
        ->toThrow(RuntimeException::class, 'Upgrade the destination instance');
    expect(DB::table('cluster')->where('shortuid', 'office01')->exists())->toBeTrue();
});
