<?php

namespace App\Application\Actions\Attendance;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Attendance\Models\AttendanceDevice;
use Illuminate\Support\Str;

/**
 * Issues (or rotates) the push credential of a device. The plain token is returned once and never
 * stored; only its SHA-256 hash is. Rotating invalidates the previous token immediately.
 */
class IssueDeviceIngestTokenAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(AttendanceDevice $device): string
    {
        $token = 'hdev_'.Str::random(48);

        $rotated = $device->ingest_token_hash !== null;

        $device->forceFill([
            'ingest_token_hash' => hash('sha256', $token),
            'ingest_token_issued_at' => now(),
        ])->save();

        $this->audit->record(
            $rotated ? 'attendance.device.ingest_token_rotated' : 'attendance.device.ingest_token_issued',
            'attendance_device',
            $device->id,
            $device->company_id,
        );

        return $token;
    }
}
