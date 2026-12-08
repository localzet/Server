<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

$packetPath = $argv[1] ?? '';
$target = $argv[2] ?? '';
$packet = $packetPath !== '' ? file_get_contents($packetPath) : false;
if (!is_string($packet) || $packet === '' || !str_starts_with($target, '127.0.0.1:')) {
    throw new RuntimeException('A captured Retry Initial and local UDP target are required.');
}

$socket = stream_socket_server('udp://127.0.0.1:0', $errorCode, $errorMessage, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException("Unable to create the Retry replay socket: $errorMessage ($errorCode)");
}
stream_set_blocking($socket, false);
$sent = stream_socket_sendto($socket, $packet, 0, $target);
if ($sent !== strlen($packet)) {
    throw new RuntimeException('Unable to send the captured Retry Initial from the alternate UDP address.');
}

$read = [$socket];
$write = $except = [];
if (stream_select($read, $write, $except, 1) !== 0) {
    throw new RuntimeException('The endpoint accepted a Retry token from a different UDP address.');
}

echo "HTTP3_RETRY_TOKEN_ADDRESS_BINDING=ok\n";
