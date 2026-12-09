<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate] = $argv;
$loop = new Select();
$disabled = new Http3Client($remote, 'localhost', ['ca_file' => $certificate], $loop);
try {
    $disabled->migrate('127.0.0.2');
    throw new RuntimeException('Disabled HTTP/3 migration accepted.');
} catch (LogicException) {
}
$disabled->close();
$client = new Http3Client($remote, 'localhost', ['ca_file' => $certificate, 'client_migration' => 1], $loop);
$stream = null;
$retry = null;
$probeTimer = null;
$original = null;
$migrated = false;
$closed = 0;
$completed = 0;
$client->onError = static function (Throwable $error): void {
    throw $error;
};
$client->onConnect = static function (Http3Client $client) use ($loop, &$stream, &$retry, &$probeTimer, &$original, &$migrated, &$completed): void {
    $original = $client->getLocalAddress();
    if ($original === null) {
        throw new RuntimeException('Missing local address.');
    }
    foreach (['0.0.0.0', '::1', 'invalid'] as $invalid) {
        try {
            $client->migrate($invalid);
            throw new RuntimeException('Invalid migration IP accepted.');
        } catch (InvalidArgumentException) {
        }
    }
    $stream = $client->request(
        'POST',
        'localhost',
        '/migration',
        ['Content-Length' => '11'],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $loop, &$probeTimer, &$migrated, &$completed): void {
            if ($error !== null || $response === null || $response->streamId !== 0
                || $response->body !== hash('sha256', 'beforeafter') || !$migrated) {
                throw new RuntimeException('Asynchronous HTTP/3 migration response mismatch: ' . json_encode([
                    'response' => $response, 'local' => $client->getLocalAddress(), 'error' => $error?->getMessage(),
                ]));
            }
            ++$completed;
            // Валидация локального пути и peer path независимы. Проверяем
            // адрес сервера отдельным запросом на том же соединении.
            $probe = null;
            $probe = static function () use ($client, $loop, &$probeTimer, &$probe, &$completed): void {
                $probeTimer = null;
                $id = $client->request(
                    'GET',
                    'localhost',
                    '/migration',
                    [],
                    '',
                    static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $loop, &$probeTimer, &$probe, &$completed): void {
                        if ($error !== null || $response === null || $response->status !== 200
                            || $response->body !== hash('sha256', '')) {
                            throw new RuntimeException('Migration address probe failed.');
                        }
                        if (($response->headers['x-peer-address'] ?? []) !== [$client->getLocalAddress()]
                            || ($response->headers['x-validated-address'] ?? []) !== [$client->getLocalAddress()]) {
                            $probeTimer = $loop->delay(0.1, $probe);
                            return;
                        }
                        ++$completed;
                        $probe = null;
                        $client->close();
                    },
                    5.0
                );
                if ($id === null) {
                    throw new RuntimeException('No credit for migration address probe.');
                }
            };
            $probe();
        },
        8.0,
        streamUpload: true,
        onWritable: static function (int $id) use ($client, $loop, &$retry, &$migrated): void {
            if ($migrated || $retry !== null) {
                return;
            }
            $retry = $loop->repeat(0.02, static function () use ($client, $loop, &$retry): void {
                if ($client->migrate('127.0.0.2')) {
                    $loop->offRepeat($retry);
                    $retry = null;
                    if ($client->migrate('127.0.0.3')) {
                        throw new RuntimeException('Concurrent HTTP/3 migration accepted.');
                    }
                }
            });
        }
    );
    if ($stream !== 0 || $client->writeRequestBody($stream, 'before') !== 6) {
        throw new RuntimeException('Initial streaming request failed.');
    }
};
$client->onMigration = static function (Http3Client $client, string $address, bool $success) use (&$stream, &$original, &$migrated): void {
    if (!$success || $migrated || $address === $original || $client->getLocalAddress() !== $address
        || !str_starts_with($address, '127.0.0.2:') || $stream !== 0
        || $client->getPendingRequestCount() !== 1) {
        throw new RuntimeException('Unexpected async HTTP/3 migration state.');
    }
    $migrated = true;
    if ($client->writeRequestBody($stream, 'after') !== 5) {
        throw new RuntimeException('Post-migration upload failed.');
    }
    $client->finishRequestBody($stream);
};
$client->onClose = static function (Http3Client $client, string $reason) use ($loop, &$closed): void {
    if ($reason !== 'local_close' || ++$closed !== 1 || $client->getLocalAddress() !== null) {
        throw new RuntimeException('Async migration close mismatch.');
    }
    $loop->stop();
};
$guard = $loop->delay(10, static function (): void {
    throw new RuntimeException('Async HTTP/3 migration stalled.');
});
try {
    if ($client->migrate('127.0.0.2')) {
        throw new RuntimeException('Migration before connection accepted.');
    }
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    if ($retry !== null) {
        $loop->offRepeat($retry);
    }
    if ($probeTimer !== null) {
        $loop->offDelay($probeTimer);
    }
    $client->close();
}
if ($closed !== 1 || !$migrated || $completed !== 2 || !$client->isClosed()
    || $client->getPendingRequestCount() !== 0 || $loop->getTimerCount() !== 0) {
    throw new RuntimeException('Async HTTP/3 migration leaked resources.');
}
echo "ASYNC_HTTP3_CLIENT_MIGRATION=ok\n";
