<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

test('tenant cannot remove lets encrypt certificate', function () {
    $user = new User([
        'name' => 'Tenant User',
        'email' => 'tenantuser@example.com',
        'abilities' => ['tenant'],
        'allowed_clusters' => ['tenanta1'],
        'portable' => false,
    ]);
    $user->id = 2;
    Sanctum::actingAs($user, ['tenant']);

    $this->deleteJson('/api/certificates/letsencrypt')->assertForbidden();
});
