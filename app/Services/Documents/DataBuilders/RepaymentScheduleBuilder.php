<?php

namespace App\Services\Documents\DataBuilders;

final class RepaymentScheduleBuilder
{
    private const ROWS_PER_COLUMN = 20;

    private const COLUMNS_PER_PAGE = 2;

    /**
     * Chunk schedule rows into pages of 20 rows x 2 columns (40 rows per page).
     *
     * @param  list<array<string, mixed>>  $installments
     * @return list<array{left: list<array<string, mixed>>, right: list<array<string, mixed>>}>
     */
    public static function chunkPages(array $installments): array
    {
        $perPage = self::ROWS_PER_COLUMN * self::COLUMNS_PER_PAGE;
        $pages = [];

        foreach (array_chunk($installments, $perPage) as $pageRows) {
            $pages[] = [
                'left' => array_slice($pageRows, 0, self::ROWS_PER_COLUMN),
                'right' => array_slice($pageRows, self::ROWS_PER_COLUMN, self::ROWS_PER_COLUMN),
            ];
        }

        return $pages;
    }
}
