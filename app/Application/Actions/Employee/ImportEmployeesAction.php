<?php

namespace App\Application\Actions\Employee;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class ImportEmployeesAction
{
    public function __construct(private readonly CreateEmployeeAction $createEmployee) {}

    public function execute(Company $company, UploadedFile $file, User $actor): array
    {
        $rows = $this->readRows($file);
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['الملف لا يحتوي على سجلات موظفين.']]);
        }

        $headers = $this->normalizeHeaders(array_shift($rows));
        $required = ['employee_number', 'first_name', 'last_name', 'job'];
        $missingHeaders = array_values(array_diff($required, $headers));
        if ($missingHeaders !== []) {
            throw ValidationException::withMessages([
                'file' => ['أعمدة إلزامية مفقودة: '.implode(', ', $missingHeaders)],
            ]);
        }

        return DB::transaction(function () use ($company, $actor, $headers, $rows): array {
            $created = 0;
            $errors = [];

            foreach ($rows as $index => $values) {
                $rowNumber = $index + 2;
                $row = [];
                foreach ($headers as $columnIndex => $header) {
                    $row[$header] = trim((string) ($values[$columnIndex] ?? ''));
                }
                if (implode('', array_values($row)) === '') {
                    continue;
                }

                try {
                    $data = $this->mapRow($company, $row);
                    $this->createEmployee->execute(
                        $company,
                        $data,
                        $actor,
                        app(\App\Application\Services\Reporting\ReportAccess::class),
                    );
                    $created++;
                } catch (\Throwable $error) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'message' => $error instanceof ValidationException
                            ? collect($error->errors())->flatten()->implode(' ')
                            : $error->getMessage(),
                    ];
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages([
                    'file' => array_map(
                        fn (array $error): string => "الصف {$error['row']}: {$error['message']}",
                        $errors,
                    ),
                ]);
            }

            return ['imported' => $created, 'failed' => 0];
        });
    }

    private function mapRow(Company $company, array $row): array
    {
        $employeeNumber = $row['employee_number'] ?? '';
        $firstName = $row['first_name'] ?? '';
        $lastName = $row['last_name'] ?? '';
        if ($employeeNumber === '' || $firstName === '' || $lastName === '') {
            throw ValidationException::withMessages(['file' => ['الرقم الوظيفي والاسم الأول واسم العائلة إلزامية.']]);
        }
        if (Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('employee_number', $employeeNumber)->exists()) {
            throw ValidationException::withMessages(['employee_number' => ['الرقم الوظيفي مستخدم مسبقاً.']]);
        }
        if (($row['job'] ?? '') === '') {
            throw ValidationException::withMessages(['job' => ['المسمى الوظيفي إلزامي في صف الاستيراد.']]);
        }

        $data = [
            'employee_number' => $employeeNumber,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'status' => in_array(strtolower($row['status'] ?? 'active'), ['inactive', 'غير نشط'], true) ? 'inactive' : 'active',
            'employee_category' => $this->normalizeEmployeeCategory($row['employee_category'] ?? ''),
            'job_id' => $this->findOrganizationId(Job::class, $company, $row['job'] ?? '', 'title', 'code'),
        ];

        foreach ([
            'identity_number' => 'identity_number',
            'father_name' => 'father_name',
            'mother_name' => 'mother_name',
            'phone_number' => 'phone',
            'hire_date' => 'hire_date',
            'work_start_date' => 'work_start_date',
            'current_salary' => 'salary',
            'salary_currency' => 'currency',
            'probation_start_date' => 'probation_start_date',
            'probation_end_date' => 'probation_end_date',
            'contract_end_date' => 'contract_end_date',
        ] as $key => $column) {
            if (($row[$column] ?? '') !== '') {
                $data[$key] = in_array($key, [
                    'hire_date',
                    'work_start_date',
                    'probation_start_date',
                    'probation_end_date',
                    'contract_end_date',
                ], true)
                    ? $this->normalizeImportedDate($row[$column])
                    : $row[$column];
            }
        }
        if (isset($data['current_salary']) && (! is_numeric($data['current_salary']) || (float) $data['current_salary'] < 0)) {
            throw ValidationException::withMessages(['salary' => ['قيمة الراتب يجب أن تكون رقماً موجباً أو صفراً.']]);
        }
        if (isset($data['salary_currency']) && strlen($data['salary_currency']) !== 3) {
            throw ValidationException::withMessages(['currency' => ['عملة الراتب يجب أن تكون رمزاً من ثلاثة أحرف.']]);
        }

        $data['branch_id'] = $this->findOrganizationId(Branch::class, $company, $row['branch'] ?? '', 'name', 'code');
        $data['department_id'] = $this->findOrganizationId(Department::class, $company, $row['department'] ?? '', 'name', 'code');
        $data['section_id'] = $this->findOrganizationId(Section::class, $company, $row['section'] ?? '', 'name', 'code');
        $data['unit_id'] = $this->findOrganizationId(Unit::class, $company, $row['unit'] ?? '', 'name', 'code');

        if (($row['manager_number'] ?? '') !== '') {
            $manager = Employee::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('employee_number', $row['manager_number'])
                ->first();
            if ($manager === null) {
                throw ValidationException::withMessages(['manager_number' => ['رقم المدير غير موجود في الشركة.']]);
            }
            $data['manager_id'] = $manager->id;
        }

        foreach (['branch_id', 'department_id', 'section_id', 'unit_id'] as $optionalId) {
            if ($data[$optionalId] === null) unset($data[$optionalId]);
        }

        return $data;
    }

    private function normalizeEmployeeCategory(string $value): ?string
    {
        $value = mb_strtolower(trim($value));
        $map = [
            'دوام دائم' => 'permanent',
            'permanent' => 'permanent',
            'عقد مؤقت' => 'temporary',
            'temporary' => 'temporary',
            'تعاقد' => 'contract',
            'contract' => 'contract',
            'تحت التجربة' => 'probation',
            'probation' => 'probation',
            'دوام جزئي' => 'part_time',
            'part_time' => 'part_time',
        ];
        return $map[$value] ?? null;
    }

    private function normalizeImportedDate(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $value;
        if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $value, $matches)) {
            return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }
        if (is_numeric($value)) {
            $timestamp = ((float) $value - 25569) * 86400;
            return gmdate('Y-m-d', (int) round($timestamp));
        }
        return $value;
    }

    private function findOrganizationId(string $modelClass, Company $company, string $value, string $nameColumn, string $codeColumn): ?int
    {
        if ($value === '') return null;
        $record = $modelClass::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where(fn ($query) => $query
                ->where($nameColumn, $value)
                ->orWhere($codeColumn, $value))
            ->where('status', 'active')
            ->first();
        if ($record === null) {
            throw ValidationException::withMessages(['file' => ["القيمة التنظيمية غير موجودة أو غير نشطة: {$value}"]]);
        }
        return (int) $record->id;
    }

    private function normalizeHeaders(array $headers): array
    {
        $aliases = [
            'رقم الموظف' => 'employee_number', 'الرقم الوظيفي' => 'employee_number', 'employee_number' => 'employee_number',
            'الاسم الاول' => 'first_name', 'الاسم الأول' => 'first_name', 'first_name' => 'first_name',
            'اسم العائلة' => 'last_name', 'last_name' => 'last_name',
            'المسمى الوظيفي' => 'job', 'job' => 'job', 'job_title' => 'job',
            'الحالة' => 'status', 'status' => 'status',
            'فئة الموظف' => 'employee_category', 'employee_category' => 'employee_category',
            'الفرع' => 'branch', 'branch' => 'branch',
            'القسم' => 'department', 'department' => 'department',
            'الشعبة' => 'section', 'section' => 'section',
            'الوحدة' => 'unit', 'unit' => 'unit',
            'رقم الهوية' => 'identity_number', 'identity_number' => 'identity_number',
            'اسم الاب' => 'father_name', 'اسم الأب' => 'father_name', 'father_name' => 'father_name',
            'اسم الام' => 'mother_name', 'اسم الأم' => 'mother_name', 'mother_name' => 'mother_name',
            'رقم الهاتف' => 'phone', 'phone' => 'phone',
            'رقم المدير' => 'manager_number', 'manager_number' => 'manager_number',
            'تاريخ التعيين' => 'hire_date', 'hire_date' => 'hire_date',
            'تاريخ بدء العمل' => 'work_start_date', 'work_start_date' => 'work_start_date',
            'الراتب' => 'salary', 'salary' => 'salary',
            'العملة' => 'currency', 'currency' => 'currency',
            'بداية التجربة' => 'probation_start_date', 'probation_start_date' => 'probation_start_date',
            'نهاية التجربة' => 'probation_end_date', 'probation_end_date' => 'probation_end_date',
            'تاريخ انتهاء العقد' => 'contract_end_date', 'contract_end_date' => 'contract_end_date',
        ];
        return array_map(function ($header) use ($aliases): string {
            $normalized = trim((string) $header);
            $key = mb_strtolower(str_replace([' ', '_'], [' ', '_'], $normalized));
            return $aliases[$normalized] ?? $aliases[$key] ?? mb_strtolower(str_replace(' ', '_', $key));
        }, $headers);
    }

    private function readRows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension === 'xlsx') return $this->readXlsx($file->getRealPath());

        $content = file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content ?: '');
        $firstLine = strtok(str_replace(["\r\n", "\r"], "\n", $content), "\n");
        $delimiter = str_contains($firstLine ?: '', "\t") ? "\t" : (str_contains($firstLine ?: '', ';') ? ';' : ',');
        $lines = str_getcsv($content, "\n");
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') continue;
            $rows[] = str_getcsv($line, $delimiter);
        }
        return $rows;
    }

    private function readXlsx(string $path): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => ['دعم ملفات Excel غير متاح في بيئة الخادم الحالية.']]);
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => ['تعذر قراءة ملف Excel.']]);
        }
        $sharedStrings = [];
        if (($sharedXml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $xml = simplexml_load_string($sharedXml);
            if ($xml) {
                foreach ($xml->si as $item) {
                    $text = '';
                    foreach ($item->xpath('.//t') ?: [] as $textNode) {
                        $text .= (string) $textNode;
                    }
                    $sharedStrings[] = $text;
                }
            }
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            throw ValidationException::withMessages(['file' => ['تعذر العثور على ورقة البيانات في ملف Excel.']]);
        }
        $sheet = simplexml_load_string($sheetXml);
        if (!$sheet) return [];

        $rows = [];
        foreach ($sheet->sheetData->row as $rowXml) {
            $row = [];
            foreach ($rowXml->c as $cell) {
                preg_match('/([A-Z]+)/', (string) $cell['r'], $match);
                $columnIndex = $this->excelColumnIndex($match[1] ?? 'A');
                $value = (string) $cell->v;
                if ((string) $cell['t'] === 's') {
                    $value = $sharedStrings[(int) $value] ?? '';
                } elseif ((string) $cell['t'] === 'inlineStr') {
                    $value = (string) $cell->is->t;
                }
                $row[$columnIndex] = trim($value);
            }
            if ($row !== []) {
                ksort($row);
                $rows[] = array_values($row);
            }
        }
        return $rows;
    }

    private function excelColumnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = $index * 26 + (ord($letter) - ord('A') + 1);
        }
        return $index - 1;
    }
}
