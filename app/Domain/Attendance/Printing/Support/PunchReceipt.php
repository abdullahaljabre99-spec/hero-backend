<?php

namespace App\Domain\Attendance\Printing\Support;

use Carbon\CarbonInterface;

/**
 * What is printed for a punch: a proof-of-registration receipt (who, when, which device). It is NOT
 * a fingerprint image and carries no biometric data of any kind — a time-and-attendance record
 * cannot reproduce a fingerprint image, and a biometric template is not a printable image.
 */
final class PunchReceipt
{
    public function __construct(
        public readonly string $companyName,
        public readonly ?string $employeeNumber,
        public readonly ?string $employeeName,
        public readonly CarbonInterface $occurredAt,
        public readonly ?string $movementType,
        public readonly ?string $deviceName,
        public readonly int $referenceId,
    ) {}

    public function render(int $width = 42): string
    {
        $width = max(24, $width);
        $rule = str_repeat('-', $width);

        $type = match ($this->movementType) {
            'in' => 'IN',
            'out' => 'OUT',
            default => '-',
        };

        $lines = [
            $this->center($this->companyName, $width),
            $this->center('ATTENDANCE RECEIPT', $width),
            $rule,
            'Employee No : '.($this->employeeNumber ?? '-'),
            'Name        : '.($this->employeeName ?? 'UNRESOLVED (not matched to an employee)'),
            'Date        : '.$this->occurredAt->format('Y-m-d'),
            'Time        : '.$this->occurredAt->format('H:i:s'),
            'Type        : '.$type,
            'Device      : '.($this->deviceName ?? '-'),
            'Reference   : #'.$this->referenceId,
            $rule,
        ];

        return implode("\n", $lines)."\n";
    }

    private function center(string $text, int $width): string
    {
        $text = mb_strimwidth($text, 0, $width, '');
        $pad = max(0, intdiv($width - mb_strlen($text), 2));

        return str_repeat(' ', $pad).$text;
    }
}
