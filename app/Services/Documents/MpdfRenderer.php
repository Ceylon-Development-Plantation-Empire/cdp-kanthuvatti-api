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
        array $options = [],
    ): PdfResult {
        $mpdf = $this->make($paper, $orientation, $options['margins'] ?? []);

        $safeDocNo = e($documentNo);
        $safePrintedAt = e($printedAt);
        $title = isset($options['title']) && $options['title'] !== '' ? ' · '.e($options['title']) : '';
        // A black square near two corners, inside the margins, so a scan can be straightened and matched.
        // A glyph, not a filled cell: a cell would stretch to the height of its row.
        $marker = '<td style="width: 6mm; vertical-align: top; font-family: dejavusans; font-size: 16pt; line-height: 1;">&#9632;</td>';

        $mpdf->SetHTMLHeader(
            '<table width="100%" style="font-size: 8pt; border-collapse: collapse;"><tr>'
            .$marker
            .'<td style="vertical-align: middle; padding-left: 2mm;">'.$safeDocNo.$title.'</td>'
            .'<td align="right" style="vertical-align: middle;"><barcode code="'.$safeDocNo.'" type="QR" size="0.6" error="M" /></td>'
            .'</tr></table>'
        );

        $mpdf->SetHTMLFooter(
            '<table width="100%" style="font-size: 8pt; border-collapse: collapse;"><tr>'
            .'<td>'.$safeDocNo.' · '.$safePrintedAt.'</td>'
            .'<td align="right" style="padding-right: 2mm;">'.__('application.page', ['page' => '{PAGENO}', 'total' => '{nbpg}']).'</td>'
            .$marker
            .'</tr></table>'
        );

        $mpdf->WriteHTML($html);

        return $this->result($mpdf);
    }

    /** @param  array{size?:string, orientation?:string, margins?:array<string, float>}  $page */
    public function alignmentPage(array $page): PdfResult
    {
        $margins = ($page['margins'] ?? []) + ['top' => 24, 'right' => 12, 'bottom' => 16, 'left' => 12];
        $mpdf = $this->make($page['size'] ?? 'A4', $page['orientation'] ?? 'P', $margins);
        $mpdf->AddPage();
        $mpdf->SetFont('notosans', '', 8);
        $mpdf->SetLineWidth(0.2);
        // The margin box, then a ruler from the top left corner of the paper.
        $mpdf->Rect($margins['left'], $margins['top'], $mpdf->w - $margins['left'] - $margins['right'], $mpdf->h - $margins['top'] - $margins['bottom']);
        for ($mm = 0; $mm <= 150; $mm += 10) {
            $mpdf->Line($margins['left'] + $mm, $margins['top'], $margins['left'] + $mm, $margins['top'] + 4);
            $mpdf->Text($margins['left'] + $mm - 1, $margins['top'] + 8, (string) $mm);
        }
        $mpdf->Text($margins['left'] + 2, $margins['top'] + 16, 'Print at 100% (no scaling). The ruler is in millimetres.');
        foreach ([[5, 5], [$mpdf->w - 9, 5], [5, $mpdf->h - 9], [$mpdf->w - 9, $mpdf->h - 9]] as [$x, $y]) {
            $mpdf->Rect($x, $y, 4, 4, 'F');
        }

        return $this->result($mpdf);
    }

    private function make(string $paper, string $orientation, array $margins): Mpdf
    {
        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $defaultConfig = (new ConfigVariables)->getDefaults();
        $defaultFontConfig = (new FontVariables)->getDefaults();

        $format = strtoupper($orientation) === 'L' ? "{$paper}-L" : $paper;

        return new Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'margin_top' => $margins['top'] ?? 24,
            'margin_bottom' => $margins['bottom'] ?? 16,
            'margin_left' => $margins['left'] ?? 12,
            'margin_right' => $margins['right'] ?? 12,
            'margin_header' => 5,
            'margin_footer' => 5,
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
    }

    private function result(Mpdf $mpdf): PdfResult
    {
        $bytes = $mpdf->OutputBinaryData();

        return new PdfResult(
            bytes: $bytes,
            pages: $mpdf->page,
            sha256: hash('sha256', $bytes),
        );
    }
}
