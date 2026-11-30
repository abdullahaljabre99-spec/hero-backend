<?php

namespace App\Application\Actions\Attendance;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Concerns\CompanyScope;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Stores punches pushed by a device / middleware program. The company comes from the authenticated
 * DEVICE, never from the request. Every item goes through RecordRawMovementAction (idempotent,
 * immutable raw record). Only a whitelist of fields is kept in raw_payload: whatever else the
 * sender included (templates, images, vendor blobs) is discarded, never stored or logged.
 */
class IngestDeviceMovementsAction
{
    public const SOURCE = 'device_ingest';

    public function __construct(private readonly RecordRawMovementAction $record) {}

    /**
     * @param  list<array{employee_number: string, occurred_at: string, movement_type?: ?string, external_event_id?: ?string, meta?: array<string, mixed>}>  $items
     * @return array{created: int, duplicates: int, unresolved_employees: int, rejected: int, results: list<array<string, mixed>>}
     */
    public function execute(AttendanceDevice $device, array $items): array
    {
        $company = Company::query()->findOrFail($device->company_id);
        $summary = ['created' => 0, 'duplicates' => 0, 'unresolved_employees' => 0, 'rejected' => 0, 'results' => []];

        foreach ($items as $index => $item) {
            try {
                // Normalise to the application timezone: Eloquent stores the wall-clock of the Carbon instance,
                // so an offset-bearing timestamp must be converted first or it would be stored shifted.
                $occurredAt = CarbonImmutable::parse($item['occurred_at'])->setTimezone(config('app.timezone'));
            } catch (Throwable) {
                $summary['rejected']++;
                $summary['results'][] = ['index' => $index, 'status' => 'rejected', 'reason' => 'invalid_timestamp'];

                continue;
            }

            $number = trim((string) $item['employee_number']);
            $type = $item['movement_type'] ?? null;
            $externalId = ! empty($item['external_event_id'])
                ? (string) $item['external_event_id']
                : 'derived:'.sha1($device->id.'|'.$number.'|'.$occurredAt->utc()->format('Y-m-d H:i:s'));

            $employee = Employee::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $company->id)
                ->where('employee_number', $number)
                ->first();

            $verificationMethod = $item['verification_method'] ?? $device->verification_method;
            $verificationMethod = match ($verificationMethod) {
                'face' => 'face_id',
                'card' => 'rfid_card',
                default => $verificationMethod,
            };
            $rawPayload = array_filter([
                'employee_number' => $number,
                'movement_type' => $type,
                'external_event_id' => $item['external_event_id'] ?? null,
                'verification_method' => $verificationMethod,
            ], fn ($v) => $v !== null);
            $metadata = $this->allowedProtocolMetadata($item['meta'] ?? null);
            if ($metadata !== []) {
                $rawPayload['meta'] = $metadata;
            }

            $outcome = $this->record->record($company, [
                'employee_id' => $employee?->id,
                'employee_number' => $number,
                'device_id' => $device->id,
                'branch_id' => $device->branch_id,
                'occurred_at' => $occurredAt,
                'movement_type' => $type,
                'source' => self::SOURCE,
                'external_event_id' => $externalId,
                'raw_payload' => $rawPayload,
            ]);

            if ($outcome['created']) {
                $summary['created']++;
                if ($employee === null) {
                    $summary['unresolved_employees']++;
                }
            } else {
                $summary['duplicates']++;
            }

            $summary['results'][] = [
                'index' => $index,
                'status' => $outcome['created'] ? 'created' : 'duplicate',
                'movement_id' => $outcome['movement']->id,
                'employee_resolved' => $outcome['movement']->employee_id !== null,
            ];
        }

        $device->forceFill(['last_ingest_at' => now()])->saveQuietly();

        return $summary;
    }

    /** @return array{zk_status?: int, zk_punch?: int} */
    private function allowedProtocolMetadata(mixed $meta): array
    {
        if (! is_array($meta)) {
            return [];
        }

        $allowed = [];
        foreach (['zk_status', 'zk_punch'] as $key) {
            $value = $meta[$key] ?? null;
            if (is_int($value) && $value >= 0 && $value <= 255) {
                $allowed[$key] = $value;
            }
        }

        return $allowed;
    }
}
