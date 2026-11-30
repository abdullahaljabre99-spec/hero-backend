<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Connectors\Zkteco;

use App\Domain\Attendance\Exceptions\DeviceTransportException;

/**
 * Read-only session client for the ZKTeco binary protocol. It only ever connects, authenticates (when the
 * device demands a Comm Key), reads the attendance log and disconnects. It never clears the device log,
 * never writes users or settings, and never disables or restarts the device.
 *
 * See ZkProtocol for the evidence status of the wire format (reference-implementation based, not yet
 * verified on K14 / K40 / K999 Pro hardware).
 */
final class ZkBinaryClient
{
    /** Largest slice requested per buffer read (same ceiling as the reference client over TCP). */
    private const MAX_CHUNK = 0xFFC0;

    /** Sanity ceiling: devices in scope store at most 200,000 records. */
    private const MAX_RECORDS = 1_000_000;

    private int $sessionId = 0;

    private int $replyId = ZkProtocol::USHRT_MAX - 1;

    private bool $connected = false;

    public function __construct(private readonly ZkStream $stream) {}

    /**
     * Connects, reads every stored attendance record and disconnects.
     *
     * @return list<array{user_id: string, time: ?string, status: int, punch: int}>
     *
     * @throws DeviceTransportException
     */
    public function readAttendance(?int $commKey): array
    {
        try {
            $this->connect($commKey);
            $records = $this->fetchAttendance();
            $this->disconnect();

            return $records;
        } finally {
            $this->stream->close();
        }
    }

    private function connect(?int $commKey): void
    {
        $this->sessionId = 0;
        $reply = $this->exchange(ZkProtocol::CMD_CONNECT);
        $this->sessionId = $reply['session'];

        if ($reply['command'] === ZkProtocol::CMD_ACK_UNAUTH) {
            if ($commKey === null) {
                throw new DeviceTransportException('ZKTeco device requires a Comm Key but none is configured.');
            }
            $reply = $this->exchange(ZkProtocol::CMD_AUTH, ZkProtocol::commKey($commKey, $this->sessionId));
            if ($reply['command'] !== ZkProtocol::CMD_ACK_OK) {
                throw new DeviceTransportException('ZKTeco device rejected the configured Comm Key.');
            }
        } elseif ($reply['command'] !== ZkProtocol::CMD_ACK_OK) {
            throw new DeviceTransportException('ZKTeco device refused the connection (code '.$reply['command'].').');
        }

        $this->connected = true;
    }

    private function disconnect(): void
    {
        if ($this->connected) {
            $this->connected = false;
            try {
                $this->exchange(ZkProtocol::CMD_EXIT);
            } catch (DeviceTransportException) {
                // Records were already read completely; a failed goodbye does not invalidate them.
            }
        }
    }

    /** @return list<array{user_id: string, time: ?string, status: int, punch: int}> */
    private function fetchAttendance(): array
    {
        $sizes = $this->exchange(ZkProtocol::CMD_GET_FREE_SIZES);
        if (! in_array($sizes['command'], [ZkProtocol::CMD_ACK_OK, ZkProtocol::CMD_DATA], true) || strlen($sizes['data']) < 80) {
            throw new DeviceTransportException('ZKTeco device did not report its storage counters.');
        }

        // 20 little-endian int32 counters; index 8 is the number of stored attendance records.
        $recordCount = unpack('V', substr($sizes['data'], 32, 4))[1];
        if ($recordCount === 0) {
            return [];
        }
        if ($recordCount > self::MAX_RECORDS) {
            throw new DeviceTransportException('ZKTeco device reported an implausible record count.');
        }

        $blob = $this->readBuffered(ZkProtocol::CMD_ATTLOG_RRQ);
        if (strlen($blob) < 4) {
            throw new DeviceTransportException('ZKTeco device returned an empty attendance buffer.');
        }

        $declared = unpack('V', substr($blob, 0, 4))[1];
        $payload = substr($blob, 4);
        if (strlen($payload) !== $declared) {
            // A truncated transfer must never be partially ingested.
            throw new DeviceTransportException('ZKTeco attendance transfer was incomplete.');
        }

        return ZkProtocol::parseAttendance($payload, $recordCount);
    }

    private function readBuffered(int $dataCommand): string
    {
        $reply = $this->exchange(ZkProtocol::CMD_PREPARE_BUFFER, pack('cvVV', 1, $dataCommand, 0, 0));

        if ($reply['command'] === ZkProtocol::CMD_DATA) {
            return $reply['data'];
        }
        if ($reply['command'] !== ZkProtocol::CMD_ACK_OK || strlen($reply['data']) < 5) {
            throw new DeviceTransportException('ZKTeco device does not support buffered attendance reads.');
        }

        $total = unpack('V', substr($reply['data'], 1, 4))[1];
        $buffer = '';

        for ($start = 0; $start < $total; $start += self::MAX_CHUNK) {
            $size = min(self::MAX_CHUNK, $total - $start);
            $buffer .= $this->readChunk($start, $size);
        }

        try {
            $this->exchange(ZkProtocol::CMD_FREE_DATA);
        } catch (DeviceTransportException) {
            // Releasing the device buffer is housekeeping; the data is already complete.
        }

        return $buffer;
    }

    private function readChunk(int $start, int $size): string
    {
        $first = $this->exchange(ZkProtocol::CMD_READ_BUFFER, pack('VV', $start, $size));

        if ($first['command'] === ZkProtocol::CMD_DATA) {
            $data = $first['data'];
        } elseif ($first['command'] === ZkProtocol::CMD_PREPARE_DATA && strlen($first['data']) >= 4) {
            $expected = unpack('V', substr($first['data'], 0, 4))[1];
            $data = '';
            while (strlen($data) < $expected) {
                $frame = $this->readFrame();
                if ($frame['command'] !== ZkProtocol::CMD_DATA) {
                    throw new DeviceTransportException('ZKTeco device sent an unexpected frame during a data transfer.');
                }
                $data .= $frame['data'];
            }
            $ack = $this->readFrame();
            if ($ack['command'] !== ZkProtocol::CMD_ACK_OK) {
                throw new DeviceTransportException('ZKTeco data transfer was not acknowledged by the device.');
            }
        } else {
            throw new DeviceTransportException('ZKTeco device refused a data read (code '.$first['command'].').');
        }

        if (strlen($data) !== $size) {
            throw new DeviceTransportException('ZKTeco device returned a data slice of unexpected length.');
        }

        return $data;
    }

    /** @return array{command: int, session: int, reply: int, data: string} */
    private function exchange(int $command, string $data = ''): array
    {
        $built = ZkProtocol::buildFrame($command, $data, $this->sessionId, $this->replyId);
        $this->stream->write($built['frame']);

        $frame = $this->readFrame();
        $this->replyId = $frame['reply'];

        return $frame;
    }

    /** @return array{command: int, session: int, reply: int, data: string} */
    private function readFrame(): array
    {
        $top = unpack('vm1/vm2/Vlen', $this->stream->read(8));
        if ($top['m1'] !== ZkProtocol::MAGIC_1 || $top['m2'] !== ZkProtocol::MAGIC_2) {
            throw new DeviceTransportException('ZKTeco device answered with an unrecognised frame.');
        }
        if ($top['len'] < 8 || $top['len'] > ZkProtocol::MAX_FRAME_BYTES) {
            throw new DeviceTransportException('ZKTeco device sent a frame with an invalid length.');
        }

        $body = $this->stream->read($top['len']);
        $header = unpack('vcommand/vchecksum/vsession/vreply', substr($body, 0, 8));

        return [
            'command' => $header['command'],
            'session' => $header['session'],
            'reply' => $header['reply'],
            'data' => substr($body, 8),
        ];
    }
}
