<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class MpdfRenderer
{
    /** @param  array{size:string, orientation:string, margins:array<string, int|float>}  $page */
    public function render(string $html, string $documentNo, string $printedAt, array $page, string $title, bool $placed = false): PdfResult
    {
        $tamil = config('documents.font_tamil');
        $latin = config('documents.font_latin');
        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);
        $margins = $page['margins'];

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            // The paper's size comes from the setting, so a size a company adds prints as well.
            'format' => Catalog::pageSizes()[$page['size']] ?? Catalog::pageSizes()['A4'],
            'orientation' => $page['orientation'],
            'margin_top' => $margins['top'],
            'margin_bottom' => $margins['bottom'],
            'margin_left' => $margins['left'],
            'margin_right' => $margins['right'],
            'margin_header' => 4,
            'margin_footer' => 4,
            'tempDir' => $tempDir,
            'fontDir' => array_merge((new ConfigVariables)->getDefaults()['fontDir'], [resource_path('fonts')]),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                $tamil => ['R' => 'NotoSansTamil-Regular.ttf', 'B' => 'NotoSansTamil-Bold.ttf', 'useOTL' => 0xFF],
                $latin => ['R' => 'NotoSans-Regular.ttf', 'B' => 'NotoSans-Bold.ttf'],
            ],
            'default_font' => $latin,
            // Tamil runs are switched to the Tamil font; anything either font lacks comes from the other.
            'useSubstitutions' => true,
            'backupSubsFont' => [$tamil, $latin],
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'languageToFont' => new TamilLanguageToFont,
        ]);

        // A table is never shrunk to fit its text: it keeps the size it was given and long text wraps.
        $mpdf->shrink_tables_to_fit = 0;

        $mpdf->SetTitle($title);
        // Only a preview carries a mark; a printed form carries nothing the designer did not place.
        if ($documentNo === 'PREVIEW') {
            $mpdf->SetWatermarkText('PREVIEW', 0.07);
            $mpdf->showWatermarkText = true;
        }
        // A placed layout draws everything itself, the number and the code included (they are elements).
        if (! $placed) {
            // The number and its code let a scanned form be matched to the record it came from.
            $mpdf->SetHTMLHeader(
                '<table width="100%" style="font-size: 7pt; border-collapse: collapse;"><tr><td style="vertical-align: middle;">'.e($documentNo).'</td>'
                .'<td align="right"><barcode code="'.e($page['scan_code'] ?? $documentNo).'" type="QR" size="0.5" error="M" /></td></tr></table>'
            );
            $mpdf->SetHTMLFooter(
                '<table width="100%" style="font-size: 7pt; border-collapse: collapse;"><tr><td>'.e($documentNo).' · '.e($printedAt).'</td>'
                .'<td align="right">'.__('application.page', ['page' => '{PAGENO}', 'total' => '{nbpg}']).'</td></tr></table>'
            );
        }
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->OutputBinaryData();

        return new PdfResult($bytes, $mpdf->page, hash('sha256', $bytes));
    }
}
