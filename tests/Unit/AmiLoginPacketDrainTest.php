<?php

use App\CustomClasses\Ami;

/**
 * Attach a preloaded socket pair so AMI reads do not need a live Asterisk.
 *
 * @return array{0: Ami, 1: resource}
 */
function pbx3AmiWithPeerSocket(string $peerBytes): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->toBeArray();

    stream_set_timeout($pair[0], 1);
    stream_set_timeout($pair[1], 1);
    fwrite($pair[1], $peerBytes);

    $ami = new Ami(['server' => '127.0.0.1', 'port' => '5038']);
    $socket = new ReflectionProperty(Ami::class, '_socket');
    $socket->setAccessible(true);
    $socket->setValue($ami, $pair[0]);

    return [$ami, $pair[1]];
}

test('login drains the authentication packet so CoreStatus UntilBlankLine sees current calls', function () {
    $bannerAndLogin = "Asterisk Call Manager/9.0.0\r\n"
        ."Response: Success\r\n"
        ."Message: Authentication accepted\r\n"
        ."\r\n";
    $coreStatus = "Response: Success\r\n"
        ."CoreStartupDate: 2026-12-25\r\n"
        ."CoreCurrentCalls: 2\r\n"
        ."\r\n";

    [$ami, $peer] = pbx3AmiWithPeerSocket($bannerAndLogin.$coreStatus);

    expect($ami->login('pbx3', 'secret', ''))->toBeTrue();

    $raw = $ami->amiQueryUntilBlankLine("Action: CoreStatus\r\n");

    expect($raw)->toContain('CoreCurrentCalls: 2')
        ->and(trim($raw))->not->toBe('');

    fclose($peer);
});

test('amiQueryUntilBlankLine ignores a leftover blank line before the response packet', function () {
    $coreStatus = "\r\n"
        ."Response: Success\r\n"
        ."CoreCurrentCalls: 0\r\n"
        ."\r\n";

    [$ami, $peer] = pbx3AmiWithPeerSocket($coreStatus);

    $raw = $ami->amiQueryUntilBlankLine("Action: CoreStatus\r\n");

    expect($raw)->toContain('CoreCurrentCalls: 0');

    fclose($peer);
});
