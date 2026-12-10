<?php

namespace App\Services\Documents;

final readonly class PdfResult
{
    public function __construct(
        public string $bytes,
        public int $pages,
        public string $sha256,
    ) {}
}
