<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicSupervisorSlots;
use Localzet\Server\Native\QuicEndpoint;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function brokerUdpErrors(string $host, bool $required): void
{
    $udp = @stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($udp)) {
        if ($required) {
            throw new RuntimeException($error);
        }
        echo "QUIC_BROKER_UDP_ERRORS_IPV6=skipped\n";
        return;
    }
    $sink = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    $dead = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($sink) || !is_resource($dead)) {
        throw new RuntimeException($error);
    }
    $sinkAddress = stream_socket_get_name($sink, false);
    $deadAddress = stream_socket_get_name($dead, false);
    $source = stream_socket_get_name($udp, false);
    fclose($dead);
    stream_set_blocking($sink, false);
    $master = getmypid();
    $records = [];
    $slots = new QuicSupervisorSlots($udp, new Select(), 2, static function (Throwable $error): void {
        throw $error;
    }, true, static function (array $record) use (&$records, $master): void {
        if (getmypid() !== $master) {
            throw new RuntimeException('UDP diagnostic escaped master.');
        }
        $records[] = $record;
    });
    try {
        $broker = $slots->broker();
        // Закрытие inherited broker в child не отключает общие socket options.
        foreach ([[$deadAddress, 'unreachable'], [$sinkAddress, "live\0payload"]] as $index => [$address, $payload]) {
            $slots->prepare(0);
            $pid = pcntl_fork();
            if ($pid < 0) {
                $slots->cancel();
                throw new RuntimeException('Fork failed.');
            }
            if ($pid === 0) {
                try {
                    $child = $slots->takeChild();
                    fclose($udp);
                    fclose($sink);
                    $channel = $child['channel'];
                    if (!$channel->send($address, $payload)) {
                        throw new RuntimeException('IPC output failed.');
                    }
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
                throw new RuntimeException('Child failed.');
            }
            $read = $broker->readableSockets();
            $write = $except = [];
            if (stream_select($read, $write, $except, 1) !== 1) {
                throw new RuntimeException('Missing broker IPC output.');
            }
            $broker->dispatchReadable(reset($read));
            $slots->retire(0);
            if ($index === 0) {
                $deadline = hrtime(true) + 2_000_000_000;
                while ($records === [] && hrtime(true) < $deadline) {
                    $broker->pollUdpErrors();
                    usleep(1000);
                }
                $event = $records[0] ?? null;
                if ($event === null || $event['address'] !== $deadAddress
                    || $event['packet_too_big'] || $event['mtu'] !== null
                    || $event['origin'] !== ($required ? 2 : 3)
                    || $event['type'] !== ($required ? 3 : 1)
                    || $event['code'] !== ($required ? 3 : 4)) {
                    throw new RuntimeException('Expected real ICMP Port Unreachable: ' . json_encode($records));
                }
            } else {
                $read = [$sink];
                $write = $except = [];
                if (stream_select($read, $write, $except, 1) !== 1
                    || QuicEndpoint::receiveUdpPacket($sink) !== ['address' => $source, 'datagram' => $payload]) {
                    throw new RuntimeException('Normal UDP output failed after ICMP.');
                }
            }
        }
        $stats = $broker->statistics();
        if ($stats['sent'] !== 2 || $stats['udp_errors'] !== 1 || $stats['packet_too_big'] !== 0
            || $stats['dropped'] !== 0 || $stats['malformed'] !== 0) {
            throw new RuntimeException('Unexpected broker counters: ' . json_encode($stats));
        }
        echo ($required ? 'QUIC_BROKER_UDP_ERRORS_IPV4' : 'QUIC_BROKER_UDP_ERRORS_IPV6') . "=ok\n";
    } finally {
        $slots->close();
        fclose($udp);
        fclose($sink);
    }
}

brokerUdpErrors('127.0.0.1', true);
brokerUdpErrors('[::1]', false);
