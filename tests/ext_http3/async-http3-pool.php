<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientPool;
use localzet\Server\Protocols\Http3ClientResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate] = $argv;
$loop = new Select();
$pool = new Http3ClientPool($remote, 'localhost', ['ca_file' => $certificate, 'max_streams' => 2], $loop, 1, 1);
$ready = 0;
$completed = 0;
$first = null;
$pool->onError = static function (Throwable $error): void {
    throw $error;
};
$submit = static function (Http3ClientPool $pool) use ($loop, &$submit, &$completed, &$first): void {
    $client = $pool->acquire();
    if ($client === null || $pool->getConnectionCount() !== 1) {
        throw new RuntimeException('Pool did not provide a ready connection.');
    }
    if ($completed === 0) {
        $first = $client;
    } elseif (($completed === 1 && $first !== $client) || ($completed === 2 && $first === $client)) {
        throw new RuntimeException('Pool reuse or lifetime rotation mismatch.');
    }
    $id = $client->request(
        'GET',
        'localhost',
        '/get',
        [],
        '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($pool, $client, $loop, &$submit, &$completed): void {
            if ($error !== null || $response === null || $response->body !== 'ok') {
                throw new RuntimeException('Pooled response mismatch.');
            }
            ++$completed;
            if ($completed === 1) {
                $submit($pool);
            } elseif ($completed === 2) {
                if ($client->isAcceptingRequests() || $client->getRemainingRequestBudget() !== 0
                    || $pool->acquire() !== null || $pool->getConnectionCount() !== 1) {
                    throw new RuntimeException('Pool did not rotate exhausted connection.');
                }
            } elseif ($completed === 3) {
                $pool->close();
                $loop->stop();
            } else {
                throw new RuntimeException('Unexpected duplicate pooled completion.');
            }
        },
        5.0
    );
    if ($id === null || $pool->acquire() !== null || $pool->getConnectionCount() !== 1) {
        throw new RuntimeException('Pool exceeded connection or pending admission limit.');
    }
};
$pool->onAvailable = static function (Http3ClientPool $pool) use ($submit, &$ready): void {
    ++$ready;
    $submit($pool);
};
$guard = $loop->delay(8, static function (): void {
    throw new RuntimeException('Pool rotation timed out.');
});
try {
    if ($pool->acquire() !== null || $pool->acquire() !== null || $pool->getConnectionCount() !== 1) {
        throw new RuntimeException('Pool duplicated pending handshake.');
    }
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $pool->close();
}
if ($ready !== 2 || $completed !== 3 || !$pool->isClosed() || $pool->getConnectionCount() !== 0
    || $loop->getTimerCount() !== 0) {
    throw new RuntimeException('Pool cleanup mismatch.');
}
try {
    $pool->acquire();
    throw new RuntimeException('Closed pool accepted acquisition.');
} catch (LogicException) {
}
$pool->close();
echo "ASYNC_HTTP3_POOL_REUSE_ROTATE=ok\n";

// При GOAWAY новый handshake не прерывает принятый старый запрос.
$loop = new Select();
$pool = new Http3ClientPool($remote, 'localhost', ['ca_file' => $certificate], $loop, 2, 1);
$old = null;
$ready = 0;
$completed = 0;
$closed = 0;
$finish = static function () use ($pool, $loop, &$completed): void {
    if (++$completed === 2) {
        $pool->close();
        $loop->stop();
    }
};
$pool->onError = static function (Throwable $error): void {
    throw $error;
};
$pool->onConnectionClosed = static function () use (&$closed): void {
    ++$closed;
};
$pool->onAvailable = static function (Http3ClientPool $pool) use ($finish, &$old, &$ready): void {
    $client = $pool->acquire();
    if ($client === null || ++$ready > 2) {
        throw new RuntimeException('Unexpected pooled handshake.');
    }
    if ($ready === 1) {
        $old = $client;
        // Пул владеет lifecycle callbacks. Повторный acquire во время
        // незавершённого запроса открывает второй физический клиент.
        $id = $client->request(
            'GET',
            'localhost',
            '/goaway',
            [],
            '',
            static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $finish): void {
                if ($error !== null || $response === null || $response->body !== 'ok'
                    || $client->isAcceptingRequests()) {
                    throw new RuntimeException('Accepted draining request interrupted.');
                }
                $finish();
            },
            5.0
        );
        if ($id === null || $pool->acquire() !== null || $pool->getConnectionCount() !== 2) {
            throw new RuntimeException('Pool failed to open replacement within limit.');
        }
    } else {
        if ($old === $client || $pool->getConnectionCount() > 2) {
            throw new RuntimeException('Pool selected busy/draining client.');
        }
        $id = $client->request(
            'GET',
            'localhost',
            '/get',
            [],
            '',
            static function (?Http3ClientResponse $response, ?Throwable $error) use ($finish): void {
                if ($error !== null || $response === null || $response->body !== 'ok') {
                    throw new RuntimeException('Replacement connection failed.');
                }
                $finish();
            },
            5.0
        );
        if ($id === null) {
            throw new RuntimeException('No credit on replacement connection.');
        }
    }
};
$guard = $loop->delay(8, static function (): void {
    throw new RuntimeException('Pool GOAWAY test timed out.');
});
try {
    $pool->acquire();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $pool->close();
}
if ($ready !== 2 || $completed !== 2 || $pool->getConnectionCount() !== 0 || $loop->getTimerCount() !== 0) {
    throw new RuntimeException('Pool GOAWAY lifecycle mismatch.');
}
echo "ASYNC_HTTP3_POOL_PARALLEL_DRAIN=ok\n";
