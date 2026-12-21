<?php

use App\Support\PrimaryLanIpv4;

test('local IP stays the LAN address when a static /32 is present', function () {
    $out = <<<'TXT'
2: eth0    inet 192.168.1.53/24 brd 192.168.1.255 scope global eth0
2: eth0    inet 192.168.1.40/32 scope global eth0
TXT;
    expect(PrimaryLanIpv4::fromIpOutput($out, '192.168.1.40'))->toBe('192.168.1.53');
});

test('local IP is the only address when static IPv4 is unset', function () {
    $out = '2: eth0    inet 192.168.1.53/24 brd 192.168.1.255 scope global eth0';
    expect(PrimaryLanIpv4::fromIpOutput($out, null))->toBe('192.168.1.53');
});

test('prefers a non-slash32 address even if the static appears first', function () {
    $out = <<<'TXT'
2: eth0    inet 192.168.1.40/32 scope global eth0
2: eth0    inet 192.168.1.53/24 brd 192.168.1.255 scope global eth0
TXT;
    expect(PrimaryLanIpv4::fromIpOutput($out, '192.168.1.40'))->toBe('192.168.1.53');
});
