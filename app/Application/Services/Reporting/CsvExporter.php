<?php

namespace App\Application\Services\Reporting;

use App\Application\DTOs\Reporting\ReportResult;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV is the only export format: the specifications require permission-
 * controlled export but name no format, no export implementation exists in the
 * project, and CSV needs no new dependency. Cells that a spreadsheet could
 * interpret as a formula are neutralised.
 */
class CsvExporter
{
    public function download(ReportResult $result, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $result->columns, ',', '"', '\\');

            foreach ($result->rows as $row) {
                fputcsv($out, array_map(fn ($c) => $this->cell($row[$c] ?? null), $result->columns), ',', '"', '\\');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function cell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }
}
