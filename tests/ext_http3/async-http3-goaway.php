<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate] = $argv;
$loop = new Select();
$client = new Http3Client($remote, 'localhost', ['ca_file' => $certificate], $loop);
$boundaries = [];
$accepted = 0;
$rejected = 0;
$closed = 0;
$finish = static function () use ($client, &$accepted, &$rejected): void {
    if ($accepted === 1 && $rejected === 1) {
        $client->close();
    }
};
$client->onError = static function (Throwable $error): void {
    throw $error;
};
$client->onConnect = static function (Http3Client $client) use ($finish, &$accepted, &$rejected, &$boundaries): void {
    if (!$client->isAcceptingRequests() || $client->getGoawayBoundary() !== null) {
        throw new RuntimeException('Client did not accept requests after handshake.');
    }
    $first = $client->request(
        'GET',
        'localhost',
        '/goaway',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $finish, &$accepted, &$boundaries): void {
            if ($error !== null || $response === null || $response->body !== 'ok'
                || !$client->isConnected() || $client->isAcceptingRequests()
                || count($boundaries) !== 2 || ++$accepted !== 1) {
                throw new RuntimeException('Accepted request was interrupted by GOAWAY.');
            }
            $finish();
        },
        5.0
    );
    $second = $client->request(
        'GET',
        'localhost',
        '/stall',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $finish, &$rejected): void {
            if ($response !== null || $error === null || !str_contains($error->getMessage(), 'request_rejected_goaway')
                || !$client->isConnected() || ++$rejected !== 1) {
                throw new RuntimeException('Request above GOAWAY boundary was not rejected.');
            }
            $finish();
        },
        5.0
    );
    if ($first !== 0 || $second !== 4) {
        throw new RuntimeException('Unexpected stream IDs.');
    }
};
$client->onGoaway = static function (Http3Client $client, string $boundary) use (&$boundaries): void {
    if ($boundaries !== [] && $boundary === end($boundaries)) {
        throw new RuntimeException('Duplicate GOAWAY notification.');
    }
    $boundaries[] = $boundary;
    if (!$client->isConnected() || $client->isAcceptingRequests() || $client->getGoawayBoundary() !== $boundary) {
        throw new RuntimeException('GOAWAY state mismatch.');
    }
    try {
        $client->request('GET', 'localhost', '/get', [], '', static function (): void {
            throw new RuntimeException('Rejected submission invoked callback.');
        });
        throw new RuntimeException('New request accepted after GOAWAY.');
    } catch (LogicException) {
    }
};
$client->onClose = static function () use ($loop, &$closed): void {
    ++$closed;
    $loop->stop();
};
$guard = $loop->delay(8, static function (): void {
    throw new RuntimeException('GOAWAY integration deadline exceeded.');
});
try {
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $client->close();
}
if ($boundaries !== ['4611686018427387900', '4'] || $accepted !== 1 || $rejected !== 1
    || $closed !== 1 || $client->getPendingRequestCount() !== 0 || $loop->getTimerCount() !== 0) {
    throw new RuntimeException('GOAWAY lifecycle mismatch: ' . json_encode($boundaries));
}
echo "ASYNC_HTTP3_CLIENT_GOAWAY=ok\n";
