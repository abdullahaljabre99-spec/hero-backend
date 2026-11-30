<?php

namespace App\Domain\Attendance\Connectors;

use App\Application\Actions\Attendance\IngestDeviceMovementsAction;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Protocol-agnostic pull connector: fetches raw logs through a DeviceLogTransport and routes every
 * record through IngestDeviceMovementsAction -> RecordRawMovementAction, so attendance rules are never
 * duplicated and raw movements stay immutable and idempotent on (device_id, external_event_id).
 *
 * Times without an offset are interpreted in the device's configured timezone
 * (integration_config.timezone, default UTC) and normalised before ingestion.
 * Malformed records are skipped and counted; they never abort the batch.
 */
class PullAttendanceConnector implements AttendanceConnector
{
    /** Re-read this much before the newest stored movement; duplicates are discarded by idempotency. */
    private const OVERLAP_MINUTES = 60;

    public function __construct(
        private readonly DeviceLogTransport $transport,
        private readonly IngestDeviceMovementsAction $ingest,
    ) {}

    public function sync(AttendanceDevice $device): int
    {
        $config = (array) ($device->integration_config ?? []);
        $timezone = (string) ($config['timezone'] ?? 'UTC');

        $latest = AttendanceRawMovement::query()
            ->where('company_id', $device->company_id)
            ->where('device_id', $device->id)
            ->max('occurred_at');
        $since = $latest ? CarbonImmutable::parse($latest)->subMinutes(self::OVERLAP_MINUTES) : null;

        $items = [];
        foreach ($this->transport->fetch($device, $config, $since) as $record) {
            $normalised = $this->normalise($record, $timezone);
            if ($normalised !== null) {
                $items[] = $normalised;
            }
        }

        if ($items === []) {
            $device->forceFill(['last_ingest_at' => now()])->saveQuietly();

            return 0;
        }

        return $this->ingest->execute($device, $items)['created'];
    }

    /** @return array<string, mixed>|null */
    private function normalise(mixed $record, string $timezone): ?array
    {
        if (! is_array($record) || trim((string) ($record['employee_number'] ?? '')) === '' || empty($record['occurred_at'])) {
            return null;
        }

        try {
            $at = CarbonImmutable::parse((string) $record['occurred_at'], $timezone);
        } catch (Throwable) {
            return null;
        }

        $normalised = [
            'employee_number' => (string) $record['employee_number'],
            'occurred_at' => $at->toIso8601String(),
            'movement_type' => $record['movement_type'] ?? null,
            'external_event_id' => $record['external_event_id'] ?? null,
        ];

        if (in_array($record['verification_method'] ?? null, ['fingerprint', 'face_id', 'face', 'rfid_card', 'card', 'pin'], true)) {
            $normalised['verification_method'] = $record['verification_method'];
        }

        if (is_array($record['meta'] ?? null)) {
            $normalised['meta'] = $record['meta'];
        }

        return $normalised;
    }
}
