<?php

namespace App\Services;

/**
 * A filtered report in the shape the kit's export gives a table, so it streams the same way. The kit
 * service only exports whole tables, and its file is not changed.
 */
class ReportExportService extends DataExportService
{
    /** @return array{table: string, record_count: int, headers: list<string>, data: list<list<mixed>>, filename: string} */
    public function exportReport(array $report): array
    {
        $name = str_replace('-', '_', $report['report']);

        return [
            'table' => $name,
            'record_count' => count($report['rows']),
            'headers' => $report['columns'],
            'data' => array_map(fn (array $row) => array_map(
                fn (string $column) => $this->safe($row[$column]),
                $report['columns'],
            ), $report['rows']),
            'filename' => "{$name}_report_".date('Y-m-d_H-i-s').'.csv',
        ];
    }

    /** Text somebody typed must not run as a formula when the file is opened in a spreadsheet. */
    private function safe(mixed $value): mixed
    {
        return is_string($value) && ! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }
}
