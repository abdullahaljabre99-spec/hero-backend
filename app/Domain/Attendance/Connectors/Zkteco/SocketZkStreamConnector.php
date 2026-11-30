<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Connectors\Zkteco;

use App\Domain\Attendance\Exceptions\DeviceTransportException;

/** Plain TCP connector (the ZKTeco binary protocol has no transport security). */
final class SocketZkStreamConnector implements ZkStreamConnector
{
    public function connect(string $host, int $port, float $connectTimeout, float $readTimeout): ZkStream
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $connectTimeout);

        if ($socket === false) {
            // Error number only: never echo the address or any device-provided text.
            throw new DeviceTransportException("ZKTeco device unreachable (socket error {$errno}).");
        }

        $seconds = (int) floor($readTimeout);
        stream_set_timeout($socket, $seconds, (int) (($readTimeout - $seconds) * 1_000_000));

        return new SocketZkStream($socket);
    }
}
