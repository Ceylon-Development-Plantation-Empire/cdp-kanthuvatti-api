<?php

namespace App\Services\Documents;

interface PdfRenderer
{
    public function render(
        string $html,
        string $documentNo,
        string $printedAt,
        string $paper = 'A4',
        string $orientation = 'P',
        array $options = [],
    ): PdfResult;
}
