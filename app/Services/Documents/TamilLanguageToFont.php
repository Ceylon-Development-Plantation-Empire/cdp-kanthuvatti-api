<?php

namespace App\Services\Documents;

use Mpdf\Language\LanguageToFont;

class TamilLanguageToFont extends LanguageToFont
{
    public function getLanguageOptions($llcc, $adobeCJK): array
    {
        $lang = strtolower(explode('-', str_replace('_', '-', (string) $llcc))[0]);

        if ($lang === 'ta') {
            return [false, config('documents.font_tamil')];
        }

        return parent::getLanguageOptions($llcc, $adobeCJK);
    }
}
