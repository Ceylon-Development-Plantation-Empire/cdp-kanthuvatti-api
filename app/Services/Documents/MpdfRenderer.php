<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class MpdfRenderer implements PdfRenderer
{
    public function render(
        string $html,
        string $documentNo,
        string $printedAt,
        string $paper = 'A4',
        string $orientation = 'P',
    ): PdfResult {
        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $defaultConfig = (new ConfigVariables)->getDefaults();
        $defaultFontConfig = (new FontVariables)->getDefaults();

        $format = strtoupper($orientation) === 'L' ? "{$paper}-L" : $paper;

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'margin_top' => 28,
            'margin_bottom' => 16,
            'margin_left' => 12,
            'margin_right' => 12,
            'tempDir' => $tempDir,
            'fontDir' => array_merge($defaultConfig['fontDir'], [resource_path('fonts')]),
            'fontdata' => $defaultFontConfig['fontdata'] + [
                'notosanstamil' => [
                    'R' => 'NotoSansTamil-Regular.ttf',
                    'B' => 'NotoSansTamil-Bold.ttf',
                    'useOTL' => 0xFF,
                ],
                'notosans' => [
                    'R' => 'NotoSans-Regular.ttf',
                    'B' => 'NotoSans-Bold.ttf',
                ],
            ],
            'default_font' => 'notosanstamil',
            // The Tamil font has no Latin letters or digits in some weights; take missing glyphs from Noto Sans.
            'useSubstitutions' => true,
            'backupSubsFont' => ['notosans'],
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'languageToFont' => new TamilLanguageToFont,
        ]);

        $safeDocNo = e($documentNo);
        $safePrintedAt = e($printedAt);

        $mpdf->SetHTMLHeader(
            '<table width="100%" style="font-size: 8pt; border-collapse: collapse;"><tr>'
            .'<td style="vertical-align: middle;">'.$safeDocNo.'</td>'
            .'<td align="right" style="vertical-align: middle;"><barcode code="'.$safeDocNo.'" type="QR" size="0.7" error="M" /></td>'
            .'</tr></table>'
        );

        $mpdf->SetHTMLFooter(
            '<table width="100%" style="font-size: 8pt; border-collapse: collapse;"><tr>'
            .'<td>'.$safeDocNo.' · '.$safePrintedAt.'</td>'
            .'<td align="right">'.__('application.page', ['page' => '{PAGENO}', 'total' => '{nbpg}']).'</td>'
            .'</tr></table>'
        );

        $mpdf->WriteHTML($html);

        $bytes = $mpdf->OutputBinaryData();

        return new PdfResult(
            bytes: $bytes,
            pages: $mpdf->page,
            sha256: hash('sha256', $bytes),
        );
    }
}
