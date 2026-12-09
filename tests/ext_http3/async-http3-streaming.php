<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate] = $argv;
$loop = new Select();
$client = new Http3Client($remote, 'localhost', [
    'ca_file' => $certificate,
    'max_body_bytes' => 16384,
    'max_streams' => 8,
], $loop, 5);
$payload = str_repeat("0123456789abcdef\x00", 4096);
$digest = hash('sha256', $payload);
$offset = 0;
$received = 0;
$chunks = 0;
$writable = 0;
$headersSeen = false;
$finished = false;
$completed = 0;
$closed = 0;
$hash = hash_init('sha256');
$complete = static function () use ($client, &$completed): void {
    if (++$completed === 2) {
        $client->close();
    }
};
$pump = static function (int $id) use ($client, $payload, &$offset, &$finished): void {
    if ($finished) {
        return;
    }
    $chunk = substr($payload, $offset, 4096);
    $accepted = $client->writeRequestBody($id, $chunk);
    if ($accepted < 0 || $accepted > strlen($chunk)) {
        throw new RuntimeException('Invalid upload acceptance.');
    }
    $offset += $accepted;
    if ($accepted > 0 && $offset < strlen($payload)
        && $client->writeRequestBody($id, substr($payload, $offset, 1)) !== 0) {
        throw new RuntimeException('Unacknowledged second upload block accepted.');
    }
    if ($offset === strlen($payload)) {
        $finished = true;
        $client->finishRequestBody($id);
    }
};
$client->onError = static function (Throwable $error): void {
    throw $error;
};
// Проверяем взаимоисключающие параметры до первого принятого запроса.
$client->onConnect = static function (Http3Client $client) use (
    $payload,
    $digest,
    $hash,
    $pump,
    $complete,
    &$received,
    &$chunks,
    &$writable,
    &$headersSeen
): void {
    foreach ([
        ['onHeaders' => static function (): void {
        }],
        ['onWritable' => static function (): void {
        }],
    ] as $invalid) {
        try {
            $client->request('GET', 'localhost', '/get', [], '', static function (): void {
                throw new RuntimeException('Invalid streaming request invoked callback.');
            }, ...$invalid);
            throw new RuntimeException('Invalid streaming options accepted.');
        } catch (InvalidArgumentException) {
        }
    }
    if ($client->getPendingRequestCount() !== 0) {
        throw new RuntimeException('Invalid streaming request leaked pending state.');
    }
    $upload = $client->request(
        'POST',
        'localhost',
        '/upload-digest',
        ['Content-Length' => (string)strlen($payload)],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($digest, $complete): void {
            if ($error !== null || $response === null || $response->status !== 200 || $response->body !== $digest) {
                throw new RuntimeException('Asynchronous upload digest mismatch.');
            }
            $complete();
        },
        5.0,
        streamUpload: true,
        onWritable: static function (int $id) use ($pump, &$writable): void {
            ++$writable;
            $pump($id);
        }
    );
    if ($upload === null) {
        throw new RuntimeException('Unable to open asynchronous upload.');
    }
    $pump($upload);
    $download = $client->request(
        'GET',
        'localhost',
        '/download',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use (
            $payload,
            $digest,
            $hash,
            $complete,
            &$received,
            &$chunks,
            &$headersSeen
        ): void {
            if ($error !== null || $response === null || $response->status !== 200
                || $response->body !== '' || $response->bodyBytes !== (string)strlen($payload)
                || !$headersSeen || $chunks < 2 || $received !== strlen($payload)
                || hash_final($hash) !== $digest || ($response->trailers['x-trailer'] ?? []) !== ['done']) {
                throw new RuntimeException('Asynchronous streaming response mismatch.');
            }
            $complete();
        },
        5.0,
        onHeaders: static function (int $id, int $status, array $headers) use (&$headersSeen): void {
            if ($headersSeen || $status !== 200 || ($headers['x-stream'] ?? []) !== ['yes']) {
                throw new RuntimeException('Unexpected streaming response headers.');
            }
            $headersSeen = true;
        },
        onData: static function (int $id, string $data, string $position) use ($hash, &$received, &$chunks, &$headersSeen): void {
            if (!$headersSeen || $position !== (string)$received || $data === '') {
                throw new RuntimeException('Streaming response chunk out of order.');
            }
            hash_update($hash, $data);
            $received += strlen($data);
            ++$chunks;
        }
    );
    if ($download === null || $download === $upload) {
        throw new RuntimeException('Unable to open concurrent asynchronous download.');
    }
};
$client->onClose = static function () use ($loop, &$closed): void {
    ++$closed;
    $loop->stop();
};
$guard = $loop->delay(8, static function (): void {
    throw new RuntimeException('Asynchronous streaming test stalled.');
});
try {
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $client->close();
}
if ($completed !== 2 || $closed !== 1 || !$finished || $offset !== strlen($payload)
    || $writable < 2 || $loop->getTimerCount() !== 0 || $client->getPendingRequestCount() !== 0) {
    throw new RuntimeException('Asynchronous streaming lifecycle mismatch.');
}
echo "ASYNC_HTTP3_CLIENT_STREAMING=ok\n";

// Отмена из DATA callback не должна повторно уведомлять приложение или терять
// receive credit уже извлечённых DATA. Другой запрос ждёт STOP_SENDING у peer.
$loop = new Select();
$client = new Http3Client($remote, 'localhost', ['ca_file' => $certificate, 'max_body_bytes' => 16384], $loop);
$cancelled = 0;
$survived = 0;
$chunks = 0;
$client->onError = static function (Throwable $error): void {
    throw $error;
};
$client->onConnect = static function (Http3Client $client) use (&$cancelled, &$survived, &$chunks): void {
    $id = $client->request(
        'GET',
        'localhost',
        '/download',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, &$cancelled): void {
            if ($response !== null || $error === null || !$client->isConnected() || ++$cancelled !== 1) {
                throw new RuntimeException('Streaming cancellation failed.');
            }
        },
        onData: static function (int $id, string $data, string $position) use ($client, &$chunks): void {
            if (++$chunks !== 1 || !$client->cancelRequest($id)) {
                throw new RuntimeException('Unable to cancel streaming response.');
            }
        }
    );
    $other = $client->request(
        'GET',
        'localhost',
        '/after-cancel',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, &$cancelled, &$survived): void {
            if ($error !== null || $response === null || $response->body !== 'ok' || $cancelled !== 1) {
                throw new RuntimeException('Concurrent response failed after streaming cancellation.');
            }
            ++$survived;
            $client->close();
        },
        5.0
    );
    if ($id === null || $other === null) {
        throw new RuntimeException('Unable to open streaming cancellation test requests.');
    }
};
$client->onClose = static function () use ($loop): void {
    $loop->stop();
};
$guard = $loop->delay(8, static function (): void {
    throw new RuntimeException('Streaming cancellation test stalled.');
});
try {
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $client->close();
}
if ($cancelled !== 1 || $survived !== 1 || $chunks !== 1 || $loop->getTimerCount() !== 0) {
    throw new RuntimeException('Streaming cancellation lifecycle mismatch.');
}
echo "ASYNC_HTTP3_CLIENT_STREAMING_CANCEL=ok\n";
