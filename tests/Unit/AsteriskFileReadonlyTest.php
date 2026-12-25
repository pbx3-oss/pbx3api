<?php

use App\Http\Controllers\AsteriskFileController;

test('generated ready files are read-only', function (string $filename) {
    expect(AsteriskFileController::isReadonly($filename))->toBeTrue();
})->with([
    'iax_ready_trunks.conf',
    'pjsip_ready_phones.conf',
    'pjsip_ready_trunks.conf',
    'pjsip_ready_webrtc.conf',
    'ready_parks.conf',
    'ready_queues.conf',
]);

test('operator-editable asterisk files stay writable', function () {
    expect(AsteriskFileController::isReadonly('acl.conf'))->toBeFalse()
        ->and(AsteriskFileController::isReadonly('sip.conf'))->toBeFalse();
});
