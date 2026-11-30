<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Connectors\Zkteco;

use App\Domain\Attendance\Exceptions\DeviceTransportException;

interface ZkStreamConnector
{
    /** @throws DeviceTransportException */
    public function connect(string $host, int $port, float $connectTimeout, float $readTimeout): ZkStream;
}
