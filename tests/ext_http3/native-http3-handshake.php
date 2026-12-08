<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

use Localzet\Server\Native\Http3Endpoint;

[$script, $remote, $certificate, $untrusted, $settings] = $argv;

function verifyHttp3Handshake(string $remote, string $ca, string $name, bool $success, string $settings): void
{
    if (is_file($settings)) {
        unlink($settings);
    }
    $endpoint = new Http3Endpoint([
        'client' => 1,
        'ca_file' => $ca,
        'max_connections' => 1,
        'max_half_open_connections' => 1,
        'idle_timeout_ms' => 3000,
    ]);
    $socket = stream_socket_client('udp://' . $remote, $errno, $error, 2);
    if (!is_resource($socket)) {
        throw new RuntimeException($error, $errno);
    }
    try {
        stream_set_blocking($socket, false);
        $local = stream_socket_get_name($socket, false);
        if (!is_string($local)) {
            throw new RuntimeException('Unable to determine local UDP address.');
        }
        try {
            $endpoint->connect($remote, $local, '127.0.0.1');
            throw new RuntimeException('IP address accepted as TLS DNS name.');
        } catch (ValueError) {
        }
        $id = $endpoint->connect($remote, $local, $name);
        $connected = false;
        $firstOutput = true;
        $deadline = hrtime(true) + 8_000_000_000;
        while (hrtime(true) < $deadline) {
            $packets = $endpoint->drainOutput();
            if ($firstOutput && ($packets === [] || strlen($packets[0]['datagram']) < 1200)) {
                throw new RuntimeException('HTTP/3 client did not emit a padded Initial.');
            }
            $firstOutput = false;
            foreach ($packets as $packet) {
                if ($packet['address'] !== $remote || fwrite($socket, $packet['datagram']) !== strlen($packet['datagram'])) {
                    throw new RuntimeException('HTTP/3 client UDP output failed.');
                }
            }
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 10000) === false) {
                throw new RuntimeException('HTTP/3 client UDP select failed.');
            }
            if ($read !== []) {
                $packet = stream_socket_recvfrom($socket, 65535);
                if (is_string($packet) && $packet !== '') {
                    $endpoint->receive($packet, $remote, $local);
                }
            }
            if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
                $endpoint->handleTimeout();
            }
            foreach ($endpoint->pollEvents() as $event) {
                if ($event['connection_id'] !== $id) {
                    throw new RuntimeException('Unexpected HTTP/3 client connection ID.');
                }
                if ($event['type'] === 'connected') {
                    if (!$success || $connected) {
                        throw new RuntimeException('Unexpected verified HTTP/3 handshake.');
                    }
                    $connected = true;
                    try {
                        $endpoint->submitResponse($id, 0, 200, [], '');
                        throw new RuntimeException('Client accepted server response submission.');
                    } catch (LogicException) {
                    }
                } elseif ($event['type'] === 'closed') {
                    if ($success || $connected) {
                        throw new RuntimeException('Verified HTTP/3 client closed before SETTINGS: ' . json_encode($event));
                    }
                    if ($endpoint->getRoutingStats() !== ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0]) {
                        throw new RuntimeException('Rejected HTTP/3 handshake leaked routing entries.');
                    }
                    return;
                } else {
                    throw new RuntimeException('Unexpected HTTP/3 client event: ' . json_encode($event));
                }
            }
            // TLS success недостаточен: независимый peer должен разобрать SETTINGS.
            clearstatcache(true, $settings);
            if ($connected && is_file($settings) && file_get_contents($settings) === 'ok') {
                $endpoint->closeConnection($id);
                foreach ($endpoint->drainOutput() as $packet) {
                    fwrite($socket, $packet['datagram']);
                }
                if ($endpoint->getRoutingStats() !== ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0]) {
                    throw new RuntimeException('HTTP/3 close leaked routing entries.');
                }
                return;
            }
        }
        throw new RuntimeException('HTTP/3 client test exceeded deadline.');
    } finally {
        fclose($socket);
    }
}

foreach ([
    ['client' => 2],
    ['client' => 1, 'alpn' => 'raw'],
    ['client' => 1, 'certificate' => $certificate],
] as $options) {
    try {
        new Http3Endpoint($options);
        throw new RuntimeException('Invalid HTTP/3 client options were accepted.');
    } catch (ValueError) {
    }
}

verifyHttp3Handshake($remote, $certificate, 'localhost', true, $settings);
echo "HTTP3_NATIVE_CLIENT_RETRY_SETTINGS=ok\n";
verifyHttp3Handshake($remote, $certificate, 'wrong.example', false, $settings);
echo "HTTP3_NATIVE_CLIENT_HOSTNAME_REJECTED=ok\n";
verifyHttp3Handshake($remote, $untrusted, 'localhost', false, $settings);
echo "HTTP3_NATIVE_CLIENT_UNTRUSTED_REJECTED=ok\n";
