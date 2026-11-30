<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Connectors\Zkteco;

use App\Domain\Attendance\Exceptions\DeviceTransportException;

final class SocketZkStream implements ZkStream
{
    /** @param resource $socket */
    public function __construct(private $socket) {}

    public function write(string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;

        while ($written < $length) {
            $n = @fwrite($this->socket, substr($bytes, $written));
            if ($n === false || $n === 0) {
                throw new DeviceTransportException('ZKTeco device connection was interrupted while sending.');
            }
            $written += $n;
        }
    }

    public function read(int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = @fread($this->socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $meta = is_resource($this->socket) ? stream_get_meta_data($this->socket) : [];
                throw new DeviceTransportException(
                    ! empty($meta['timed_out'])
                        ? 'ZKTeco device did not answer in time.'
                        : 'ZKTeco device closed the connection unexpectedly.'
                );
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
    }
}
