<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

$listenPort = (int)($argv[1] ?? 0);
$targetPort = (int)($argv[2] ?? 0);
$readyFile = $argv[3] ?? '';
$mode = $argv[4] ?? 'drop-first';
$captureFile = $argv[5] ?? '';
$socket = stream_socket_server("udp://127.0.0.1:$listenPort", $errorCode, $errorMessage, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    fwrite(STDERR, "Unable to start UDP proxy: $errorMessage ($errorCode)\n");
    exit(1);
}

stream_set_blocking($socket, false);
$boundAddress = stream_socket_get_name($socket, false);
$separator = is_string($boundAddress) ? strrchr($boundAddress, ':') : false;
$boundPort = is_string($separator) ? (int)substr($separator, 1) : 0;
if ($boundPort < 1) {
    fwrite(STDERR, "Unable to determine the bound UDP proxy port.\n");
    exit(1);
}
if ($readyFile !== '') {
    file_put_contents($readyFile, "$boundPort\n", LOCK_EX);
}
$target = "127.0.0.1:$targetPort";
$client = null;
$droppedInitial = false;
$heldInitial = null;
$deadline = microtime(true) + 15;
$send = static function (string $datagram, string $address) use ($socket): void {
    $sent = stream_socket_sendto($socket, $datagram, 0, $address);
    if ($sent !== strlen($datagram)) {
        fwrite(STDERR, "UDP proxy failed to forward a complete datagram.\n");
        exit(1);
    }
};

while (microtime(true) < $deadline) {
    $read = [$socket];
    $write = $except = [];
    if (stream_select($read, $write, $except, 0, 100_000) !== 1) {
        continue;
    }

    $remote = '';
    $datagram = stream_socket_recvfrom($socket, 65535, 0, $remote);
    if (!is_string($datagram) || $datagram === '' || $remote === '') {
        continue;
    }

    if ($remote === $target) {
        if ($client !== null) {
            $send($datagram, $client);
        }
        continue;
    }

    $client = $remote;
    if (!$droppedInitial) {
        $droppedInitial = true;
        if ($captureFile !== '') {
            file_put_contents($captureFile, $datagram, LOCK_EX);
        }
        if ($mode === 'reorder-first-retry') {
            $heldInitial = $datagram;
        } else {
            echo "DROPPED_FIRST_CLIENT_DATAGRAM\n";
            fflush(STDOUT);
        }
        continue;
    }
    $send($datagram, $target);
    if ($heldInitial !== null) {
        $send($heldInitial, $target);
        $heldInitial = null;
        echo "REORDERED_NEXT_CLIENT_DATAGRAM_BEFORE_INITIAL\n";
        fflush(STDOUT);
    }
}

if (!$droppedInitial) {
    fwrite(STDERR, "UDP proxy did not receive an initial client datagram.\n");
    exit(1);
}
if ($mode === 'reorder-first-retry' && $heldInitial !== null) {
    fwrite(STDERR, "UDP proxy did not receive a retransmission to reorder.\n");
    exit(1);
}
