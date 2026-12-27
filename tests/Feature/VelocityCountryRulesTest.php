<?php

use App\Services\Cdr\CdrIndexService;
use App\Services\Cdr\CdrSchema;
use App\Services\Cdr\VelocityCdrQuery;
use App\Services\Ops\GatekeeperOpsClient;
use App\Services\Ops\VelocityIrsfScanner;
use App\Services\Ops\VelocityOffHoursClock;
use App\Services\Ops\VelocityOffHoursScanner;
use App\Services\Ops\VelocityPhoneActuator;
use App\Services\Ops\VelocityPhoneAttributor;
use App\Services\Ops\VelocityPolicyResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config(['database.default' => 'sqlite']);
    config(['database.connections.sqlite.database' => ':memory:']);
    config(['database.connections.sqlite.prefix' => '']);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('cluster', function (Blueprint $t) {
        $t->string('pkey');
        $t->string('shortuid');
        $t->string('countrycode')->nullable();
        $t->string('serving_country')->nullable();
        $t->string('serving_country_prefixes')->nullable();
    });
    $tenants = [
        ['gb', '44', 'GB', '00:0'],
        ['ie', '353', 'IE', '00:0'],
        ['us', '1', 'US', '011:1'],
        ['ca', '1', 'CA', '011:1'],
        ['fr', '33', 'FR', '00:0'],
        ['de', '49', 'DE', '00:0'],
        ['nl', '31', 'NL', '00:0'],
        ['custom', '61', 'CUSTOM', '0011:0'],
        ['legacy', '44', null, null],
    ];
    foreach ($tenants as [$id, $cc, $country, $prefixes]) {
        DB::table('cluster')->insert([
            'pkey' => $id, 'shortuid' => $id, 'countrycode' => $cc,
            'serving_country' => $country, 'serving_country_prefixes' => $prefixes,
        ]);
    }

    $this->cdrPath = sys_get_temp_dir().'/pbx3-vel-country-'.bin2hex(random_bytes(4)).'.db';
    $this->statePath = $this->cdrPath.'.json';
    $this->cdr = new PDO('sqlite:'.$this->cdrPath);
    CdrSchema::ensureTable($this->cdr);
    foreach (['dst_normalized', 'dst_normalized_alt', 'dst_tenant'] as $column) {
        $this->cdr->exec("ALTER TABLE cdr ADD COLUMN $column TEXT");
    }

    config([
        'pbx3_cdr.sqlite_path' => $this->cdrPath,
        'pbx3_ops.velocity_enabled' => true,
        'pbx3_ops.velocity_off_hours_enabled' => true,
        'pbx3_ops.velocity_act_enabled' => false,
        'pbx3_ops.velocity_policy_mode' => 'local',
        'pbx3_ops.velocity_threshold' => 3,
        'pbx3_ops.velocity_window_minutes' => 5,
        'pbx3_ops.velocity_off_hours_threshold' => 3,
        'pbx3_ops.velocity_off_hours_window_minutes' => 5,
        'pbx3_ops.velocity_off_hours_tz' => 'UTC',
        'pbx3_ops.velocity_off_hours_windows' => [
            ['dow' => [0, 1, 2, 3, 4, 5, 6], 'start' => '00:00', 'end' => '00:00'],
        ],
        'pbx3_ops.velocity_prefixes' => '0900,+44900,0044900',
        'pbx3_ops.velocity_state_path' => $this->statePath,
        'pbx3_ops.velocity_instance_id' => 'labinst01',
        'pbx3_ops.velocity_instance_fqdn' => 'lab.example',
        'pbx3_ops.gatekeeper_url' => 'https://control.example',
        'pbx3_ops.gatekeeper_token' => 'test-token',
    ]);
    Http::fake();
});

afterEach(function () {
    $this->cdr = null;
    @unlink($this->cdrPath);
    @unlink($this->statePath);
});

function velocityCountryCall(string $tenant, string $dst, ?string $normalized = null, ?string $alternate = null, ?string $owner = null): void
{
    $pdo = test()->cdr;
    $columns = $pdo->query("SELECT name FROM pragma_table_info('cdr')")->fetchAll(PDO::FETCH_COLUMN);
    $row = [
        'calldate' => date('Y-m-d H:i:s', time() - 10),
        'src' => '1001',
        'dst' => $dst,
        'dcontext' => $tenant,
        'channel' => 'PJSIP/phone01-00000001',
        'accountcode' => $tenant,
    ];
    if (in_array('dst_normalized', $columns, true)) {
        $row['dst_normalized'] = $normalized;
        $row['dst_normalized_alt'] = $alternate;
        $row['dst_tenant'] = $owner;
    }
    $sql = 'INSERT INTO cdr ('.implode(',', array_keys($row)).') VALUES ('.implode(',', array_fill(0, count($row), '?')).')';
    $pdo->prepare($sql)->execute(array_values($row));
}

test('velocity detects country premium and common high-risk destinations', function (string $tenant, string $dst, ?string $normalized, bool $expected) {
    velocityCountryCall($tenant, $dst, $normalized, null, $normalized !== null ? $tenant : null);

    $result = (new VelocityCdrQuery(new CdrIndexService))->candidates(5);

    expect($result['total'])->toBe($expected ? 1 : 0);
    if ($expected) {
        expect($result['rows'][0]['dst'])->toBe($dst);
    }
})->with([
    'UK premium' => ['gb', '09001234567', '+449001234567', true],
    'Ireland premium' => ['ie', '01520123456', '+3531520123456', true],
    'US premium' => ['us', '9002123456', '+19002123456', true],
    'Canada premium' => ['ca', '19002123456', '+19002123456', true],
    'France premium' => ['fr', '0891123456', '+33891123456', true],
    'Germany premium' => ['de', '09001234567', '+499001234567', true],
    'Netherlands premium' => ['nl', '09061234567', '+319061234567', true],
    'France common high risk' => ['fr', '00252612345678', '+252612345678', true],
    'US common high risk' => ['us', '011252612345678', '+252612345678', true],
    'custom common high risk' => ['custom', '0011252612345678', '+252612345678', true],
    'France ordinary call' => ['fr', '0142685300', '+33142685300', false],
    'France does not inherit UK premium' => ['fr', '00449001234567', '+449001234567', false],
    'old France CDR' => ['fr', '0891123456', null, true],
    'old US CDR' => ['us', '011252612345678', null, true],
    'old custom CDR' => ['custom', '0011252612345678', null, true],
    'old ordinary CDR' => ['fr', '0142685300', null, false],
    'internal call' => ['fr', '101', null, false],
    'emergency call' => ['fr', '112', null, false],
    'legacy premium' => ['legacy', '09001234567', null, true],
    'legacy retains configured prefixes' => ['legacy', '00252612345678', null, false],
]);

test('velocity prefers recorded destinations and the tenant responsible for a forwarded call', function () {
    velocityCountryCall('gb', '5551234', '+33891123456', null, 'fr');
    velocityCountryCall('fr', '0142685300', '+33142685300', '+33891123456', 'fr');
    velocityCountryCall('fr', '0891123456', '+33142685300', null, 'fr');
    velocityCountryCall('fr', '0891123456', '', null, 'fr');

    $result = (new VelocityCdrQuery(new CdrIndexService))->candidates(5);

    expect($result['total'])->toBe(2)
        ->and(array_column($result['rows'], 'dst'))->toBe(['5551234', '0142685300']);
});

test('velocity converts configured prefixes for each tenant', function () {
    config(['pbx3_ops.velocity_prefixes' => '+349123456,0142']);
    velocityCountryCall('fr', '0034912345678', '+34912345678', null, 'fr');
    velocityCountryCall('us', '01134912345678', '+34912345678', null, 'us');
    velocityCountryCall('fr', '0142685300', '+33142685300', null, 'fr');
    velocityCountryCall('gb', '02079460900', '+442079460900', null, 'gb');

    $query = new VelocityCdrQuery(new CdrIndexService);
    expect($query->candidates(5)['total'])->toBe(3);

    velocityCountryCall('fr', '0891123456', '+33891123456', null, 'fr');
    $explicit = $query->candidates(5, ['+349123456']);
    expect($explicit['total'])->toBe(2);
});

test('velocity derives destinations from CDRs before the schema migration', function () {
    $this->cdr->exec('DROP TABLE cdr');
    CdrSchema::ensureTable($this->cdr);
    velocityCountryCall('fr', '0891123456');
    velocityCountryCall('us', '9002123456');
    velocityCountryCall('legacy', '09001234567');

    expect((new VelocityCdrQuery(new CdrIndexService))->candidates(5)['total'])->toBe(3);
});

test('both velocity scanners alert on normalized country destinations', function () {
    velocityCountryCall('fr', '0891123456', '+33891123456', null, 'fr');
    velocityCountryCall('fr', '0033891123456', '+33891123456', null, 'fr');
    velocityCountryCall('fr', '+33891123456', '+33891123456', null, 'fr');

    $query = new VelocityCdrQuery(new CdrIndexService);
    $actuator = new VelocityPhoneActuator(new VelocityPhoneAttributor);
    $irsf = new VelocityIrsfScanner(new GatekeeperOpsClient, $query, $actuator, new VelocityPolicyResolver);
    $off = new VelocityOffHoursScanner(new GatekeeperOpsClient, $query, $actuator, new VelocityOffHoursClock);

    expect($irsf->run()['emitted'])->toBe(1)
        ->and($off->run()['emitted'])->toBe(1);
    Http::assertSentCount(2);
});

test('velocity retains legacy matching when no tenant has a serving country', function () {
    DB::table('cluster')->update(['serving_country' => null]);
    velocityCountryCall('fr', '0891123456');
    velocityCountryCall('gb', '09001234567');

    $result = (new VelocityCdrQuery(new CdrIndexService))->candidates(5);
    expect($result['total'])->toBe(1)
        ->and($result['rows'][0]['dst'])->toBe('09001234567');
});

test('velocity excludes only the exact allowed numbers of the responsible tenant', function () {
    Schema::table('cluster', fn (Blueprint $t) => $t->text('allowed_numbers')->nullable());
    DB::table('cluster')->where('shortuid', 'gb')->update([
        'allowed_numbers' => '+18765550100 +18765550101',
    ]);

    velocityCountryCall('gb', '0018765550100', '+18765550100', null, 'gb');
    velocityCountryCall('gb', '0018765550101');
    velocityCountryCall('gb', '0018765550102', '+18765550102', null, 'gb');
    velocityCountryCall('us', '18765550100', '+18765550100', null, 'us');
    velocityCountryCall('us', '0018765550100', '+18765550100', null, 'gb');
    velocityCountryCall('gb', '0018765550100', '+18765550100', '+18765550103', 'gb');

    $result = (new VelocityCdrQuery(new CdrIndexService))->candidates(5);
    expect($result['total'])->toBe(3)
        ->and(array_column($result['rows'], 'dst'))
        ->toBe(['0018765550102', '18765550100', '0018765550100']);

    DB::table('cluster')->where('shortuid', 'gb')->update(['allowed_numbers' => '']);
    expect((new VelocityCdrQuery(new CdrIndexService))->candidates(5)['total'])->toBe(6);
});
