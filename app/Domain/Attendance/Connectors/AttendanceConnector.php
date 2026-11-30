<?php

namespace App\Domain\Attendance\Connectors;

use App\Domain\Attendance\Models\AttendanceDevice;

/**
 * The Integration Layer / Connector boundary required by docs/CLAUDE.md
 * §11 and docs/ARCHITECTURE.md §18: "Vendor integrations must sit behind
 * an integration boundary... Do not put vendor-specific code in the core
 * attendance domain."
 *
 * No ZKTeco/Suprema (or any other vendor) implementation is included in
 * this delivery. Writing one would require actual vendor SDK/protocol
 * details, credentials, and device-specific payload formats that are not
 * in the HERO source documents or supplied evidence — inventing a fake
 * connector that doesn't really talk to hardware would be exactly the
 * "fake functionality" docs/CLAUDE.md §56 prohibits. Only
 * ManualEntryConnector (the documented manual fallback — docs/CLAUDE.md
 * §11: "manual fallback") is implemented as a concrete, genuinely
 * working connector. A real vendor connector is a drop-in
 * implementation of this same interface, added when actual vendor
 * integration is undertaken.
 */
interface AttendanceConnector
{
    /**
     * Pull (or accept, for push-style sources) raw movement events for
     * the given device and persist them via
     * App\Application\Actions\Attendance\RecordRawMovementAction, which
     * is itself responsible for the duplicate-detection/idempotency
     * guarantee (docs/ARCHITECTURE.md §19/§49) — a connector must never
     * bypass that action to write attendance_raw_movements directly.
     *
     * @return int Number of new (non-duplicate) movements recorded.
     */
    public function sync(AttendanceDevice $device): int;
}
