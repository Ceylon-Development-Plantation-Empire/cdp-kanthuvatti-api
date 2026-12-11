<?php

namespace App\Support;

final class Csv
{
    /** A spreadsheet runs a cell that starts like a formula; a leading quote keeps it as text. */
    public static function safe(mixed $value): mixed
    {
        return is_string($value) && ! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }

    /** @return list<mixed> */
    public static function row(array $row): array
    {
        return array_map(self::safe(...), array_values($row));
    }
}
