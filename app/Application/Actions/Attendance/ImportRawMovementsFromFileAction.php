<?php

namespace App\Application\Actions\Attendance;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Branch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Throwable;

class ImportRawMovementsFromFileAction
{
    public function __construct(private readonly RecordRawMovementAction $record) {}

    /** @return array{created:int,duplicates:int,unresolved:int,invalid:int,total:int} */
    public function execute(Company $company, UploadedFile $file, ?AttendanceDevice $device = null): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $rows = $extension === 'json'
            ? $this->parseJson($file)
            : ($extension === 'dat' ? $this->parseDat($file) : $this->parseCsv($file));

        $summary = ['created' => 0, 'duplicates' => 0, 'unresolved' => 0, 'invalid' => 0, 'total' => count($rows)];

        foreach ($rows as $index => $row) {
            $employeeNumber = $this->value($row, [
                'employee_number', 'employeeNo', 'employee_number', 'الرقم الوظيفي', 'رقم الموظف',
            ]);
            $occurredAtValue = $this->value($row, [
                'occurred_at', 'occurredAt', 'التاريخ والوقت', 'timestamp', 'date_time',
            ]);
            $dateValue = $this->value($row, ['date', 'movement_date', 'تاريخ', 'تاريخ الحركة']);
            $timeValue = $this->value($row, ['time', 'movement_time', 'وقت', 'وقت الحركة']);
            $movementType = mb_strtolower($this->value($row, ['movement_type', 'movementType', 'نوع الحركة', 'direction']));
            $movementType = match ($movementType) {
                'دخول', 'check_in', 'check-in', '1', '8' => 'in',
                'خروج', 'check_out', 'check-out', '0', '9' => 'out',
                default => $movementType,
            };

            if ($employeeNumber === '' || (! $occurredAtValue && (! $dateValue || ! $timeValue)) || ! in_array($movementType, ['in', 'out'], true)) {
                $summary['invalid']++;

                continue;
            }

            $occurredAt = $occurredAtValue ?: trim($dateValue.' '.$timeValue);
            try {
                $occurredAt = Carbon::parse($occurredAt)->toDateTimeString();
            } catch (Throwable) {
                $summary['invalid']++;

                continue;
            }

            $employee = Employee::query()
                ->where('company_id', $company->id)
                ->where('employee_number', $employeeNumber)
                ->first();

            $externalId = $this->value($row, [
                'external_event_id', 'externalEventId', 'معرّف الحدث', 'event_id', 'eventId',
            ]);
            if ($externalId === '') {
                $externalId = 'file-import:'.sha1($company->id.'|'.($device?->id ?? 'none').'|'.$employeeNumber.'|'.$occurredAt.'|'.$movementType);
            }

            $verificationMethod = mb_strtolower($this->value($row, [
                'verification_method', 'verificationMethod', 'وسيلة التحقق', 'method',
            ]));
            $source = $this->value($row, ['source', 'المصدر', 'ingestion_source']);
            $source = $source !== '' ? $source : 'file_import';
            $status = mb_strtolower($this->value($row, ['status', 'حالة الحركة', 'حالة السجل']));
            $status = in_array($status, ['received', 'processed', 'ignored'], true) ? $status : 'received';

            $branchId = $device?->branch_id;
            $rowBranchId = $this->value($row, ['branch_id', 'branchId', 'فرع', 'نوع الفرع']);
            if ($rowBranchId !== '' && ctype_digit($rowBranchId)) {
                $requestedBranchId = (int) $rowBranchId;
                $branchId = Branch::query()
                    ->where('company_id', $company->id)
                    ->whereKey($requestedBranchId)
                    ->value('id') ?? $branchId;
            }
            if ($employee !== null) {
                $branchId ??= $employee->branch_id;
            }

            $outcome = $this->record->record($company, [
                'employee_id' => $employee?->id,
                'employee_number' => $employeeNumber,
                'device_id' => $device?->id,
                'branch_id' => $branchId,
                'occurred_at' => $occurredAt,
                'movement_type' => $movementType,
                'source' => $source,
                'external_event_id' => $externalId,
                'raw_payload' => [
                    'employee_number' => $employeeNumber,
                    'movement_type' => $movementType,
                    'external_event_id' => $externalId,
                    'verification_method' => $verificationMethod !== '' ? $verificationMethod : 'file_import',
                    'import_index' => $index,
                ],
                'status' => $status,
            ]);

            if ($outcome['created']) {
                $summary['created']++;
            } else {
                $summary['duplicates']++;
            }

            if ($employee === null) {
                $summary['unresolved']++;
            }
        }

        if ($device !== null) {
            $device->forceFill(['last_ingest_at' => now()])->saveQuietly();
        }

        return $summary;
    }

    /** @return array<int,array<string,mixed>> */
    private function parseCsv(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) {
            return [];
        }

        $first = fgetcsv($handle);
        if ($first === false) {
            fclose($handle);

            return [];
        }

        $headers = array_map(static function ($header, $index) {
            $header = trim((string) $header);
            if ($index === 0) {
                $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
            }

            return $header;
        }, $first, array_keys($first));
        $rows = [];

        while (($values = fgetcsv($handle)) !== false) {
            if (count(array_filter($values, static fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($headers, array_pad($values, count($headers), '')) ?: [];
        }

        fclose($handle);

        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function parseDat(UploadedFile $file): array
    {
        $lines = preg_split('/\R/u', (string) file_get_contents($file->getRealPath())) ?: [];
        $rows = [];

        foreach ($lines as $line) {
            $line = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^(\S+)\s+(\d{4}-\d{1,2}-\d{1,2})[ T]+(\d{1,2}:\d{2}(?::\d{2})?)\s+(\S+)/u', $line, $matches)) {
                $rows[] = [
                    'employee_number' => $matches[1],
                    'occurred_at' => $matches[2].' '.$matches[3],
                    'movement_type' => match ($matches[4]) {
                        '0', '2', '4', 'in', 'دخول' => 'in',
                        '1', '3', '5', 'out', 'خروج' => 'out',
                        default => '',
                    },
                    'source' => 'dat_import',
                ];
                continue;
            }

            $values = preg_split('/[\t,]+/', $line);
            if ($values === false || count($values) < 2) {
                $values = preg_split('/\s+/', $line);
            }
            if ($values === false || count($values) < 2) {
                if (preg_match('/^(\S+)\s+(\d{4}-\d{1,2}-\d{1,2}[ T]\d{1,2}:\d{2}(?::\d{2})?)\s+(\S+)/u', $line, $matches)) {
                    $values = [$matches[1], $matches[2], $matches[3]];
                } else {
                    continue;
                }
            }

            $employeeNumber = trim((string) array_shift($values));
            $occurredAt = trim((string) array_shift($values));
            $directionCode = trim((string) ($values[0] ?? ''));
            $movementType = match ($directionCode) {
                '0', '2', '4', 'in', 'دخول' => 'in',
                '1', '3', '5', 'out', 'خروج' => 'out',
                default => '',
            };

            $rows[] = [
                'employee_number' => $employeeNumber,
                'occurred_at' => $occurredAt,
                'movement_type' => $movementType,
                'source' => 'dat_import',
            ];
        }

        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function parseJson(UploadedFile $file): array
    {
        $data = json_decode((string) file_get_contents($file->getRealPath()), true);
        if (is_array($data) && isset($data['movements']) && is_array($data['movements'])) {
            return $data['movements'];
        }

        return is_array($data) ? array_values($data) : [];
    }

    /** @param array<string,mixed> $row @param array<int,string> $keys */
    private function value(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                return trim((string) $row[$key]);
            }
        }

        return '';
    }
}
