<?php
// Copyright (c) Aelintra Telecom Limited
// Licensed under the Apache License, Version 2.0.

/**
 * Serving-country presets shared by the installer, fleet commissioning and pbx3api.
 *
 *   serving-country.php list
 *   serving-country.php prepare OUTPUT.json     (PBX3_COUNTRY / PBX3_COUNTRY_CONFIG or prompt)
 *   serving-country.php pending DB
 *   serving-country.php apply DB [PREPARED.json|-]
 *   serving-country.php check DB [PREPARED.json|-]
 *   serving-country.php status DB
 */

if (! class_exists('Pbx3ServingCountry', false)) {
final class Pbx3ServingCountry
{
    public static function presets(): array
    {
        $out = [];
        $rows = [
            ['GB', 'United Kingdom', '44', '0', '00', '999 112'],
            ['IE', 'Ireland', '353', '0', '00', '112 999'],
            ['US', 'United States', '1', '1', '011', '911'],
            ['CA', 'Canada', '1', '1', '011', '911'],
            ['FR', 'France', '33', '0', '00', '15 17 18 112'],
            ['DE', 'Germany', '49', '0', '00', '110 112'],
            ['NL', 'Netherlands', '31', '0', '00', '112'],
        ];
        foreach ($rows as [$code, $name, $cc, $national, $idd, $emergency]) {
            $out[$code] = self::build($code, $name, $cc, $national, $idd, $emergency);
        }

        return $out;
    }

    private static function build(string $code, string $name, string $cc, string $national, string $idd, string $emergency): array
    {
        $transforms = [$idd.':+'];
        if ($cc === '1' && $national === '1') {
            $transforms[] = '1:+1';
            for ($d = 2; $d <= 9; $d++) {
                $transforms[] = $d.':+1'.$d;
            }
            $dialplan = '_NXXXXXXXXX _1NXXXXXXXXX _'.$idd.'XXX.';
        } elseif ($national === '') {
            // Closed numbering plan: retain every digit, including a leading zero (Italy).
            for ($d = 0; $d <= 9; $d++) {
                $transforms[] = $d.':+'.$cc.$d;
            }
            $dialplan = '_NXXXXXX. _'.$idd.'XXX.';
        } else {
            $transforms[] = $national.':+'.$cc;
            $dialplan = ($national === '0' && $idd === '00')
                ? '_0XXX. _00XX.'
                : '_'.$national.'XXX. _'.$idd.'XXX.';
        }
        $transform = implode(' ', $transforms);

        return [
            'country' => $code,
            'name' => $name,
            'dial_code' => $cc,
            'national_prefix' => $national,
            'international_prefix' => $idd,
            'dialplan' => $dialplan,
            'transform' => $transform,
            'inbound_transform' => $transform,
            'emergency' => $emergency,
        ];
    }

    private static function fail(string $message): void
    {
        throw new InvalidArgumentException($message);
    }

    private static function value(array $input, string $key, bool $required = true): string
    {
        if (! array_key_exists($key, $input)) {
            if ($required) {
                self::fail("Missing {$key}.");
            }

            return '';
        }
        $v = $input[$key];
        if ($v === null) {
            return '';
        }
        if (! is_string($v) && ! is_int($v)) {
            self::fail("{$key} must be text.");
        }

        return trim(preg_replace('/\s+/', ' ', (string) $v) ?? '');
    }

    public static function normalizeCode($code): string
    {
        if (! is_string($code)) {
            self::fail('Choose a serving country.');
        }
        $code = strtoupper(trim($code));
        if ($code === 'UK') {
            $code = 'GB';
        }

        return $code;
    }

    /** Build and validate a selection. $input holds custom fields and optional preset overrides. */
    public static function resolve($code, array $input = []): array
    {
        $code = self::normalizeCode($code);
        $presets = self::presets();
        $allowed = ['dialplan', 'transform', 'inbound_transform', 'emergency'];

        if ($code === 'CUSTOM') {
            $allowed = array_merge($allowed, ['name', 'dial_code', 'national_prefix', 'international_prefix']);
            $name = self::value($input, 'name');
            if ($name === '' || strlen($name) > 80 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                self::fail('Enter the custom country name (up to 80 characters).');
            }
            $cc = ltrim(self::value($input, 'dial_code'), '+');
            if (! preg_match('/^[1-9][0-9]{0,2}$/D', $cc)) {
                self::fail('Dial code must be 1 to 3 digits and cannot start with 0.');
            }
            $national = self::value($input, 'national_prefix');
            $idd = self::value($input, 'international_prefix');
            if ($national !== '' && ! preg_match('/^[0-9]{1,4}$/D', $national)) {
                self::fail('National prefix must be 1 to 4 digits, or empty if the country has none.');
            }
            if (! preg_match('/^[0-9]{1,4}$/D', $idd)) {
                self::fail('International prefix must be 1 to 4 digits.');
            }
            if ($national !== '' && str_starts_with($national, $idd)) {
                self::fail('The national prefix must be distinguishable from the international prefix.');
            }
            foreach (['dialplan', 'emergency'] as $k) {
                if (self::value($input, $k) === '') {
                    self::fail("Enter {$k} for the custom country.");
                }
            }
            $c = self::build('CUSTOM', $name, $cc, $national, $idd, self::value($input, 'emergency'));
        } elseif (isset($presets[$code])) {
            $c = $presets[$code];
        } else {
            self::fail('Unsupported country "'.$code.'". Choose GB, IE, US, CA, FR, DE, NL or CUSTOM.');
        }

        foreach (array_keys($input) as $k) {
            if (! in_array($k, $allowed, true)) {
                self::fail("Unknown country setting: {$k}.");
            }
            $c[$k] = self::value($input, $k);
        }
        if ($code === 'CUSTOM') {
            $c['dial_code'] = ltrim($c['dial_code'], '+');
        }

        if ($c['dialplan'] === '' || strlen($c['dialplan']) > 1000) {
            self::fail('Enter outbound dialplan patterns (up to 1000 characters).');
        }
        foreach (explode(' ', $c['dialplan']) as $token) {
            if (! preg_match('/^_?(?:[0-9XZNxzn.*#+!]|\[(?:[0-9]|[0-9]-[0-9])+\])+$/D', $token)) {
                self::fail("Invalid outbound dialplan pattern: {$token}.");
            }
            $p = ltrim($token, '_');
            $p = preg_replace('/\[[^\]]*\]/', 'X', $p) ?? $p;
            if (strlen(str_replace('!', '', $p)) < 3) {
                self::fail("Dialplan pattern {$token} must match at least 3 characters.");
            }
        }
        foreach (['transform', 'inbound_transform'] as $k) {
            if ($k === 'inbound_transform' && $c[$k] === '') {
                continue;
            }
            if ($c[$k] === '' || strlen($c[$k]) > 1000) {
                self::fail("Enter a valid {$k}.");
            }
            foreach (explode(' ', $c[$k]) as $token) {
                if (! preg_match('/^[0-9+*#]{0,32}:[0-9+*#]{0,32}$/D', $token) || $token === ':') {
                    self::fail("Invalid {$k} rule: {$token}. Use left:right pairs separated by spaces.");
                }
            }
        }
        if ($c['emergency'] === '' || strlen($c['emergency']) > 120) {
            self::fail('Enter emergency numbers separated by spaces.');
        }
        foreach (explode(' ', $c['emergency']) as $n) {
            if (! preg_match('/^[0-9]{2,6}$/D', $n)) {
                self::fail('Emergency numbers must be 2 to 6 digits, separated by spaces.');
            }
        }

        return $c;
    }

    public static function columns(PDO $db, string $table): array
    {
        return $db->query('SELECT name FROM pragma_table_info('.$db->quote($table).')')->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function migrate(PDO $db): void
    {
        $map = [
            'globals' => ['serving_country_state', 'serving_country', 'serving_country_config'],
            'cluster' => ['serving_country', 'serving_country_config', 'serving_country_prefixes', 'allowed_numbers'],
        ];
        foreach ($map as $table => $cols) {
            $have = self::columns($db, $table);
            if ($have === []) {
                throw new RuntimeException("Database table {$table} is missing.");
            }
            foreach ($cols as $col) {
                if (! in_array($col, $have, true)) {
                    $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} TEXT");
                }
            }
        }
    }

    public static function state(PDO $db): array
    {
        $cols = self::columns($db, 'globals');
        if (! in_array('serving_country_state', $cols, true)) {
            return ['state' => 'legacy', 'country' => null, 'config' => null];
        }
        $g = $db->query('SELECT serving_country_state, serving_country, serving_country_config FROM globals LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        if (! $g) {
            throw new RuntimeException('Instance globals are missing.');
        }
        $state = (string) ($g['serving_country_state'] ?? '');
        $config = json_decode((string) ($g['serving_country_config'] ?? ''), true);
        if ($state === 'selected' && ! is_array($config)) {
            throw new RuntimeException('Stored serving country configuration is invalid.');
        }

        return [
            'state' => in_array($state, ['pending', 'selected'], true) ? $state : 'legacy',
            'country' => $state === 'selected' ? $g['serving_country'] : null,
            'config' => $state === 'selected' ? $config : null,
        ];
    }

    public static function markPending(PDO $db): void
    {
        self::migrate($db);
        $db->beginTransaction();
        try {
            $db->exec("UPDATE globals SET serving_country_state='pending', serving_country=NULL, serving_country_config=NULL, default_outbound_dialplan='', emergency='', mycommit='YES'");
            $db->exec("UPDATE cluster SET countrycode=NULL, emergency='', serving_country=NULL, serving_country_config=NULL, serving_country_prefixes=NULL");
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function prefixes(array $c): string
    {
        return $c['international_prefix'].':'.$c['national_prefix'];
    }

    /** Check whether a selection can be applied without changing the database. */
    public static function check(PDO $db, ?array $c): array
    {
        $s = self::state($db);
        if ($s['state'] === 'legacy') {
            if ($c !== null) {
                self::fail('This is an existing installation. Its current numbering settings are preserved; country migration is a separate step.');
            }

            return $s;
        }
        if ($s['state'] === 'pending') {
            if ($c === null) {
                self::fail('A serving country is required. Choose GB, IE, US, CA, FR, DE, NL or CUSTOM.');
            }

            return $s;
        }
        if ($c !== null && $c['country'] !== $s['country']) {
            self::fail('This instance already serves '.$s['country'].'. Changing an existing country is a separate step.');
        }
        if ($c !== null && $c['country'] === 'CUSTOM') {
            foreach (['name', 'dial_code', 'national_prefix', 'international_prefix'] as $k) {
                if ((string) $c[$k] !== (string) ($s['config'][$k] ?? '')) {
                    self::fail('This instance already has a different custom country.');
                }
            }
        }

        return $s;
    }

    /** Apply the initial selection. Repeating the same selection preserves operator edits. */
    public static function apply(PDO $db, array $c): array
    {
        $own = ! $db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $s = self::check($db, $c);
            if ($s['state'] === 'pending') {
                $json = json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $q = $db->prepare("UPDATE globals SET serving_country_state='selected', serving_country=?, serving_country_config=?, default_outbound_dialplan=?, emergency=?, mycommit='YES', z_updated=datetime('now'), z_updater='serving-country' WHERE serving_country_state='pending'");
                $q->execute([$c['country'], $json, $c['dialplan'], $c['emergency']]);
                if ($q->rowCount() !== 1) {
                    self::fail('The serving country was changed by another request.');
                }
                $q = $db->prepare('UPDATE cluster SET countrycode=?, emergency=?, serving_country=?, serving_country_config=?, serving_country_prefixes=?');
                $q->execute([(int) $c['dial_code'], $c['emergency'], $c['country'], $json, self::prefixes($c)]);
                $q = $db->prepare("UPDATE trunks SET transform=? WHERE pkey IN ('Egress','EgressFailover') AND (transform IS NULL OR transform='')");
                $q->execute([$c['transform']]);
            }
            $result = self::state($db);
            if ($own) {
                $db->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function fromPrepared($data): array
    {
        if (! is_array($data) || ! isset($data['country'], $data['settings']) || ! is_array($data['settings'])) {
            self::fail('Invalid country selection.');
        }

        return self::resolve($data['country'], $data['settings']);
    }

    public static function prepared(array $c): array
    {
        $settings = [];
        $keys = ['dialplan', 'transform', 'inbound_transform', 'emergency'];
        if ($c['country'] === 'CUSTOM') {
            $keys = array_merge(['name', 'dial_code', 'national_prefix', 'international_prefix'], $keys);
        }
        foreach ($keys as $k) {
            $settings[$k] = $c[$k];
        }

        return ['country' => $c['country'], 'settings' => $settings];
    }

    public static function printList(): void
    {
        foreach (self::presets() as $c) {
            fwrite(STDERR, sprintf("  %-6s %s (+%s)\n", $c['country'], $c['name'], $c['dial_code']));
        }
        fwrite(STDERR, "  CUSTOM Another country\n");
    }

    private static function ask(string $label, bool $allowEmpty = false): string
    {
        while (true) {
            fwrite(STDERR, $label.': ');
            $line = fgets(STDIN);
            if ($line === false) {
                self::fail('No serving country was entered.');
            }
            $line = trim($line);
            if ($line !== '' || $allowEmpty) {
                return $line;
            }
        }
    }

    public static function prepareFromEnvironment(): ?array
    {
        $code = getenv('PBX3_COUNTRY');
        $code = $code === false ? '' : trim($code);
        $file = getenv('PBX3_COUNTRY_CONFIG');
        $file = $file === false ? '' : trim($file);

        if ($code !== '' && strtoupper($code) === 'DEFER') {
            if ($file !== '') {
                self::fail('PBX3_COUNTRY_CONFIG cannot be used with PBX3_COUNTRY=DEFER.');
            }

            return null;
        }

        if ($code !== '') {
            $input = [];
            if ($file !== '') {
                if (! is_readable($file)) {
                    self::fail("Cannot read PBX3_COUNTRY_CONFIG: {$file}");
                }
                $input = json_decode((string) file_get_contents($file), true);
                if (! is_array($input) || ($input !== [] && array_is_list($input))) {
                    self::fail('PBX3_COUNTRY_CONFIG must contain a JSON object.');
                }
            }

            return self::resolve($code, $input);
        }
        if ($file !== '') {
            self::fail('Set PBX3_COUNTRY when using PBX3_COUNTRY_CONFIG.');
        }
        if (! stream_isatty(STDIN)) {
            self::fail('A serving country is required for a new installation. Set PBX3_COUNTRY to GB, IE, US, CA, FR, DE, NL or CUSTOM (with PBX3_COUNTRY_CONFIG). Use DEFER only to choose the country later during fleet commissioning or in Instance Globals.');
        }

        fwrite(STDERR, "Serving country (required):\n");
        self::printList();
        while (true) {
            $choice = self::ask('Country code');
            try {
                if (strtoupper($choice) === 'CUSTOM') {
                    $input = [
                        'name' => self::ask('Country name'),
                        'dial_code' => self::ask('Dial code, e.g. 34'),
                        'national_prefix' => self::ask('National prefix, e.g. 0 (press Enter if none)', true),
                        'international_prefix' => self::ask('International prefix, e.g. 00'),
                        'dialplan' => self::ask('Outbound patterns, e.g. _NXXXXXXXX _00XXX.'),
                        'emergency' => self::ask('Emergency numbers separated by spaces'),
                    ];

                    return self::resolve('CUSTOM', $input);
                }

                return self::resolve($choice);
            } catch (InvalidArgumentException $e) {
                if (feof(STDIN)) {
                    throw $e;
                }
                fwrite(STDERR, $e->getMessage()."\n");
            }
        }
    }
}
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $cmd = $argv[1] ?? '';
        if ($cmd === 'list') {
            Pbx3ServingCountry::printList();
            exit(0);
        }
        if ($cmd === 'prepare' && isset($argv[2])) {
            $c = Pbx3ServingCountry::prepareFromEnvironment();
            $data = $c === null ? ['deferred' => true] : Pbx3ServingCountry::prepared($c);
            if (file_put_contents($argv[2], json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Cannot write country selection.');
            }
            exit(0);
        }
        if (! in_array($cmd, ['pending', 'apply', 'check', 'status', 'migrate'], true) || ! isset($argv[2])) {
            throw new InvalidArgumentException('Usage: serving-country.php list|prepare OUTPUT|pending DB|apply DB [FILE|-]|check DB [FILE|-]|status DB|migrate DB');
        }
        $path = $argv[2];
        if (! is_file($path)) {
            throw new RuntimeException("Database not found: {$path}");
        }
        $db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=5000');
        if ($cmd === 'migrate') {
            Pbx3ServingCountry::migrate($db);
        } elseif ($cmd === 'pending') {
            Pbx3ServingCountry::markPending($db);
        } elseif ($cmd === 'status') {
            $s = Pbx3ServingCountry::state($db);
            echo $s['state'], '|', $s['country'] ?? '', "\n";
        } else {
            $c = null;
            if (isset($argv[3])) {
                $raw = $argv[3] === '-' ? stream_get_contents(STDIN) : @file_get_contents($argv[3]);
                $data = json_decode((string) $raw, true);
                if (! (is_array($data) && ($data['deferred'] ?? false) === true)) {
                    $c = Pbx3ServingCountry::fromPrepared($data);
                }
            }
            if ($cmd === 'check') {
                Pbx3ServingCountry::check($db, $c);
            } elseif ($c !== null) {
                $s = Pbx3ServingCountry::apply($db, $c);
                echo 'Serving country: ', $s['config']['name'], ' (+', $s['config']['dial_code'], ")\n";
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n");
        exit(1);
    }
}
