<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Connectors\Zkteco;

/**
 * Byte stream to one ZKTeco device. Exists so the protocol client can be exercised without a network.
 * Implementations MUST throw DeviceTransportException on timeout, EOF or I/O failure.
 */
interface ZkStream
{
    public function write(string $bytes): void;

    /** Read exactly $length bytes (blocking up to the configured read timeout). */
    public function read(int $length): string;

    public function close(): void;
}
