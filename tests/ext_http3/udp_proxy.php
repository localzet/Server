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
$captureRetryInitialFile = $argv[6] ?? '';
$captureCidFile = $argv[7] ?? '';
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
$longHeaderCids = static function (string $datagram): ?array {
    $length = strlen($datagram);
    if ($length < 7 || (ord($datagram[0]) & 0x80) === 0) {
        return null;
    }
    $version = unpack('Nvalue', substr($datagram, 1, 4))['value'];
    $offset = 5;
    $dcidLength = ord($datagram[$offset++]);
    if ($dcidLength > 20 || $offset + $dcidLength >= $length) {
        return null;
    }
    $dcid = substr($datagram, $offset, $dcidLength);
    $offset += $dcidLength;
    $scidLength = ord($datagram[$offset++]);
    if ($scidLength > 20 || $offset + $scidLength > $length) {
        return null;
    }
    return [
        'version' => $version,
        'type' => (ord($datagram[0]) >> 4) & 0x03,
        'dcid' => bin2hex($dcid),
        'scid' => bin2hex(substr($datagram, $offset, $scidLength)),
        'offset' => $offset + $scidLength,
    ];
};
$isRetryPacket = static function (string $datagram) use ($longHeaderCids): bool {
    $header = $longHeaderCids($datagram);
    return $header !== null
        && (($header['version'] === 1 && $header['type'] === 3)
            || ($header['version'] === 0x6b3343cf && $header['type'] === 0));
};
$hasRetryToken = static function (string $datagram): bool {
    $length = strlen($datagram);
    if ($length < 7 || (ord($datagram[0]) & 0x80) === 0) {
        return false;
    }
    $version = unpack('Nvalue', substr($datagram, 1, 4))['value'];
    $type = (ord($datagram[0]) >> 4) & 0x03;
    if (!(($version === 1 && $type === 0) || ($version === 0x6b3343cf && $type === 1))) {
        return false;
    }
    $offset = 5;
    $dcidLength = ord($datagram[$offset++]);
    if ($dcidLength > 20 || $offset + $dcidLength >= $length) {
        return false;
    }
    $offset += $dcidLength;
    $scidLength = ord($datagram[$offset++]);
    if ($scidLength > 20 || $offset + $scidLength >= $length) {
        return false;
    }
    $offset += $scidLength;
    $prefix = ord($datagram[$offset]);
    $varintLength = 1 << ($prefix >> 6);
    if ($offset + $varintLength > $length) {
        return false;
    }
    $tokenLength = $prefix & 0x3f;
    for ($i = 1; $i < $varintLength; $i++) {
        $tokenLength = ($tokenLength << 8) | ord($datagram[$offset + $i]);
    }
    $offset += $varintLength;
    return $tokenLength > 0 && $offset + $tokenLength <= $length;
};
$initialLengthByScid = [];
$recordClientDatagram = static function (string $datagram, string $remote) use (
    &$initialLengthByScid,
    $captureCidFile,
    $longHeaderCids,
): void {
    $header = $longHeaderCids($datagram);
    if ($header === null) {
        return;
    }
    $isInitial = ($header['version'] === 1 && $header['type'] === 0)
        || ($header['version'] === 0x6b3343cf && $header['type'] === 1);
    if ($isInitial) {
        $initialLengthByScid[$header['scid']] = min(
            $initialLengthByScid[$header['scid']] ?? PHP_INT_MAX,
            strlen($datagram),
        );
    }
    if ($captureCidFile !== '') {
        file_put_contents(
            $captureCidFile,
            $remote . "\t" . $header['dcid'] . "\n",
            FILE_APPEND | LOCK_EX,
        );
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
            if ($isRetryPacket($datagram)) {
                $header = $longHeaderCids($datagram);
                $triggerLength = $header !== null
                    ? ($initialLengthByScid[$header['dcid']] ?? 0)
                    : 0;
                if ($triggerLength > 0 && strlen($datagram) < $triggerLength
                    && strlen($datagram) <= 3 * $triggerLength) {
                    echo "RETRY_WITHIN_AMPLIFICATION_LIMIT\n";
                } else {
                    echo $triggerLength > 0
                        ? "RETRY_AMPLIFICATION_LIMIT_VIOLATED\n"
                        : "RETRY_TRIGGER_UNMATCHED\n";
                }
                fflush(STDOUT);
            }
            $send($datagram, $client);
        }
        continue;
    }

    $client = $remote;
    if ($captureRetryInitialFile !== '' && $hasRetryToken($datagram)) {
        file_put_contents($captureRetryInitialFile, $datagram, LOCK_EX);
    }
    if (!$droppedInitial) {
        $droppedInitial = true;
        if ($captureFile !== '') {
            file_put_contents($captureFile, $datagram, LOCK_EX);
        }
        if ($mode === 'reorder-first-retry') {
            $heldInitial = $datagram;
        } elseif ($mode === 'corrupt-first') {
            $datagram[strlen($datagram) - 1] = chr(ord($datagram[strlen($datagram) - 1]) ^ 1);
            $send($datagram, $target);
            echo "CORRUPTED_FIRST_CLIENT_DATAGRAM\n";
            fflush(STDOUT);
        } else {
            echo "DROPPED_FIRST_CLIENT_DATAGRAM\n";
            fflush(STDOUT);
        }
        continue;
    }
    $send($datagram, $target);
    $recordClientDatagram($datagram, $remote);
    if ($heldInitial !== null) {
        $send($heldInitial, $target);
        $recordClientDatagram($heldInitial, $remote);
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
