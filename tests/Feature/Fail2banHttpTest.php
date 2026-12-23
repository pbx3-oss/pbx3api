<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

function pbx3Fail2banAdmin(): void
{
    $user = new User([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'abilities' => ['admin'],
        'allowed_clusters' => [],
        'portable' => false,
    ]);
    $user->id = 1;
    Sanctum::actingAs($user, ['admin']);
}

function pbx3Fail2banTenant(): void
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

test('tenant cannot read instance fail2ban', function () {
    pbx3Fail2banTenant();
    $this->getJson('/api/fail2ban')->assertForbidden();
});

test('admin unban rejects cidr and garbage', function (string $bad) {
    pbx3Fail2banAdmin();
    $this->postJson('/api/fail2ban/unban', ['ip' => $bad])->assertStatus(422);
})->with([
    'cidr' => ['203.0.113.10/32'],
    'ipv6' => ['2001:db8::1'],
    'injection' => ['1.2.3.4; reboot'],
    'empty' => [''],
]);

test('admin whitelist rejects ipv6 and injection', function (string $bad) {
    pbx3Fail2banAdmin();
    $this->postJson('/api/fail2ban/whitelist', ['ip' => $bad])->assertStatus(422);
})->with([
    'ipv6' => ['2001:db8::1'],
    'overflow' => ['10.0.0.0/99'],
    'injection' => ['1.2.3.4 && reboot'],
]);
