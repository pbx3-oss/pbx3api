<?php

use App\Support\Fail2banIp;

test('ipv4 host accepts dotted quad', function () {
    expect(Fail2banIp::isIpv4('203.0.113.10'))->toBeTrue()
        ->and(Fail2banIp::isIpv4('192.168.1.1'))->toBeTrue();
});

test('ipv4 host rejects cidr ipv6 and garbage', function () {
    expect(Fail2banIp::isIpv4('203.0.113.10/32'))->toBeFalse()
        ->and(Fail2banIp::isIpv4('2001:db8::1'))->toBeFalse()
        ->and(Fail2banIp::isIpv4('not-an-ip'))->toBeFalse()
        ->and(Fail2banIp::isIpv4(''))->toBeFalse();
});

test('whitelist accepts ipv4 host and cidr', function () {
    expect(Fail2banIp::isIpv4OrCidr('203.0.113.10'))->toBeTrue()
        ->and(Fail2banIp::isIpv4OrCidr('198.51.100.0/24'))->toBeTrue()
        ->and(Fail2banIp::isIpv4OrCidr('10.0.0.0/8'))->toBeTrue();
});

test('whitelist rejects ipv6 cidr overflow and injection', function () {
    expect(Fail2banIp::isIpv4OrCidr('2001:db8::/32'))->toBeFalse()
        ->and(Fail2banIp::isIpv4OrCidr('10.0.0.0/99'))->toBeFalse()
        ->and(Fail2banIp::isIpv4OrCidr('1.2.3.4; reboot'))->toBeFalse()
        ->and(Fail2banIp::isIpv4OrCidr(''))->toBeFalse();
});
