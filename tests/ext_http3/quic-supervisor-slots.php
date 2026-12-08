<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicSupervisorSlots;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
$slots = new QuicSupervisorSlots($socket, new Select(), 2, static function (Throwable $error): void {
    throw $error;
});
$broker = $slots->broker();
try {
    $slots->prepare(0);
    $slots->cancel();
    if ($broker->readableSockets() !== [$socket]) {
        throw new RuntimeException('Cancelled slot leaked a descriptor.');
    }
    for ($generation = 0; $generation < 2; ++$generation) {
        $slots->prepare(0);
        $pid = pcntl_fork();
        if ($pid < 0) {
            $slots->cancel();
            throw new RuntimeException('Fork failed.');
        }
        if ($pid === 0) {
            try {
                $child = $slots->takeChild();
                $channel = $child['channel'];
                if ($child['options']['worker_id'] !== 0 || strlen($child['options']['worker_route_key']) !== 32
                    || $channel->receive() !== null) {
                    throw new RuntimeException('Replacement inherited stale queue.');
                }
                $channel->send('127.0.0.1:1234', "generation-$generation");
                fclose($channel->socket());
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, (string)$error . "\n");
                exit(1);
            }
        }
        $slots->commitParent();
        pcntl_waitpid($pid, $status);
        if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Child slot failed.');
        }
        $resources = $broker->readableSockets();
        if (count($resources) !== 2) {
            throw new RuntimeException('Committed slot missing.');
        }
        $retired = $resources[1];
        // Не читаем queued frame старого процесса: retire уничтожает очередь.
        $slots->retire(0);
        if (is_resource($retired) || $broker->readableSockets() !== [$socket]) {
            throw new RuntimeException('Retired slot descriptor survived.');
        }
    }
    echo "QUIC_SUPERVISOR_SLOT_REPLACEMENT=ok\n";
} finally {
    $slots->close();
    fclose($socket);
}
