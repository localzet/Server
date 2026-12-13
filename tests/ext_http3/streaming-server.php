<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use localzet\Server;
use localzet\Server\Protocols\HttpStreamRequestInterface;
use localzet\Timer;

$server = new Server('https://127.0.0.1:' . (int)getenv('LOCALZET_H3_STREAM_PORT'), [
    'ssl' => [
        'local_cert' => (string)getenv('LOCALZET_H3_STREAM_CERT'),
        'local_pk' => (string)getenv('LOCALZET_H3_STREAM_KEY'),
    ],
]);
$server->name = 'http3-stream-integration';
$server->count = 1;
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request): void {
    $path = $request->getPath();
    $body = $request->getBodyStream();
    $key = (string)getenv('LOCALZET_H3_STREAM_MARKER');

    if ($path === '/early') {
        file_put_contents($key, "early\n", FILE_APPEND | LOCK_EX);
        $response = $request->respondStream(200, ['content-type' => 'text/plain']);
        $response->write('early');
        $response->finish();
        return;
    }

    if ($path === '/reset') {
        file_put_contents($key, "reset-requested\n", FILE_APPEND | LOCK_EX);
        $body->onReadable(static function () use ($body, $key): void {
            if ($body->isComplete()) {
                file_put_contents($key, "reset\n", FILE_APPEND | LOCK_EX);
            }
        });
        return;
    }

    if ($path === '/body-limit') {
        file_put_contents($key, "body-limit-started\n", FILE_APPEND | LOCK_EX);
        $consumed = 0;
        $recordedRead = false;
        $read = static function () use ($body, $key, &$consumed, &$recordedRead): void {
            while (true) {
                $chunk = $body->read(4096);
                if ($chunk === '') {
                    return;
                }
                if ($chunk === null) {
                    $state = $body->isCancelled() ? 'cancelled' : 'finished';
                    file_put_contents($key, "body-limit:$state:$consumed\n", FILE_APPEND | LOCK_EX);
                    $body->onReadable(null);
                    return;
                }
                $consumed += strlen($chunk);
                if (!$recordedRead) {
                    file_put_contents($key, "body-limit-reading\n", FILE_APPEND | LOCK_EX);
                    $recordedRead = true;
                }
            }
        };
        $body->onReadable($read);
        return;
    }

    if ($path === '/drain') {
        file_put_contents($key, "drain\n", FILE_APPEND | LOCK_EX);
        Timer::delay(0.7, static function () use ($request): void {
            $response = $request->respondStream(200, ['content-type' => 'text/plain']);
            $response->write('drained');
            $response->finish();
        });
        return;
    }

    $forbiddenStatuses = [
        '/forbidden-head' => 200,
        '/forbidden-204' => 204,
        '/forbidden-205' => 205,
        '/forbidden-304' => 304,
    ];
    if (isset($forbiddenStatuses[$path])) {
        $response = $request->respondStream($forbiddenStatuses[$path]);
        try {
            $response->write('forbidden');
            file_put_contents($key, "body-guard-missed:$path\n", FILE_APPEND | LOCK_EX);
        } catch (ValueError) {
            file_put_contents($key, "body-guard:$path\n", FILE_APPEND | LOCK_EX);
        }
        $response->finish();
        return;
    }

    if ($path !== '/upload') {
        return;
    }

    $hash = hash_init('sha256');
    $size = 0;
    $finished = false;
    $start = static function () use ($body, $request, $key, $hash, &$size, &$finished): void {
        if ($finished) {
            return;
        }
        while (true) {
            $chunk = $body->read(4096);
            if ($chunk === '') {
                return;
            }
            if ($chunk === null) {
                break;
            }
            $size += strlen($chunk);
            hash_update($hash, $chunk);
        }
        $finished = true;
        $digest = hash_final($hash);
        $trailers = $request->getTrailers();
        file_put_contents($key, "upload:$size:$digest:" . (($trailers['x-upload-end'][0] ?? '') === 'done' ? 'trailers-ok' : 'trailers-missing') . "\n", FILE_APPEND | LOCK_EX);
        $response = $request->respondStream(200, [
            'content-type' => 'application/octet-stream',
            'x-upload-sha256' => $digest,
        ]);
        $payload = str_repeat('r', 196_613);
        $offset = 0;
        $write = null;
        $write = static function () use (&$write, &$offset, $payload, $response): void {
            if ($offset === strlen($payload)) {
                $response->finish(['x-stream-end' => 'done']);
                return;
            }
            $accepted = $response->write(substr($payload, $offset));
            if ($accepted === 0) {
                $response->onWritable($write);
                return;
            }
            $offset += $accepted;
            $write();
        };
        $write();
    };
    // Hold receive credit briefly so the peer must wait for the consumer.
    Timer::delay(0.25, static function () use ($body, $start): void {
        $body->onReadable(static function () use ($start): void {
            $start();
        });
    });
};
$server->onServerStart = static function (): void {
    file_put_contents((string)getenv('LOCALZET_H3_STREAM_READY'), "ready\n");
};
Server::runAll();
