<?php

namespace App\Application\Actions\Attendance;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Events\AttendanceRawMovementRecorded;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The single write path into attendance_raw_movements. Idempotent by
 * design (docs/ARCHITECTURE.md §19/§49, docs/CLAUDE.md §49): when
 * device_id + external_event_id are both present and already recorded,
 * this returns the existing row instead of creating a duplicate —
 * "never destroy an existing raw movement just because a duplicate was
 * received," and equally, never create a second row for the same event.
 *
 * The check-then-insert is also race-safe: two concurrent deliveries of the same event are
 * serialised by the unique index (company_id, device_id, external_event_id); the loser
 * resolves to the winner's row instead of failing. AttendanceRawMovementRecorded is raised only
 * for the delivery that actually created the row.
 */
class RecordRawMovementAction
{
    public function execute(Company $company, array $data): AttendanceRawMovement
    {
        return $this->record($company, $data)['movement'];
    }

    /**
     * @return array{movement: AttendanceRawMovement, created: bool}
     */
    public function record(Company $company, array $data): array
    {
        $hasExternalId = ! empty($data['external_event_id']);

        if ($hasExternalId && ($existing = $this->findExisting($company, $data)) !== null) {
            return ['movement' => $existing, 'created' => false];
        }

        try {
            $movement = AttendanceRawMovement::create(array_merge($data, [
                'company_id' => $company->id,
                'imported_at' => now(),
                'status' => $data['status'] ?? 'received',
            ]));
        } catch (UniqueConstraintViolationException $e) {
            if ($hasExternalId && ($existing = $this->findExisting($company, $data)) !== null) {
                return ['movement' => $existing, 'created' => false];
            }

            throw $e;
        }

        event(new AttendanceRawMovementRecorded($movement->id, $company->id, (string) $movement->source));

        return ['movement' => $movement, 'created' => true];
    }

    private function findExisting(Company $company, array $data): ?AttendanceRawMovement
    {
        $query = AttendanceRawMovement::query()
            ->where('company_id', $company->id)
            ->where('external_event_id', $data['external_event_id']);

        if (! empty($data['device_id'])) {
            $query->where('device_id', $data['device_id']);
        } else {
            $query->whereNull('device_id');
        }

        return $query->first();
    }
}
