<?php

namespace App\Services\Documents;

use App\Models\GeneratedDocument;
use App\Models\Setting;
use GdImage;
use Zxing\QrReader;

/** The QR code on a printed form: what goes into it, and which form a scanned file belongs to. */
class ScanCode
{
    public function __construct(private readonly PdfImages $pdfImages) {}

    /** What a newly printed form's QR says: an address that opens the record, after signing in. */
    public static function url(string $token): string
    {
        return rtrim(Setting::get('documents.scan_base_url'), '/').'/d/'.$token;
    }

    /**
     * The form a file is a copy of. The reason says why none was found.
     *
     * @return array{document: ?GeneratedDocument, reason: ?string}
     */
    public function identify(string $path): array
    {
        // The very file that was printed, never scanned: it has no picture to read, but it is byte for byte ours.
        if ($document = GeneratedDocument::where('sha256', hash_file('sha256', $path))->first()) {
            return ['document' => $document, 'reason' => null];
        }

        $head = (string) file_get_contents($path, false, null, 0, 5);
        if (str_starts_with($head, '%PDF')) {
            $images = $this->pdfImages->firstPage((string) file_get_contents($path));
        } else {
            $image = $this->open($path);
            $images = $image ? [$image] : [];
        }
        if (! $images) {
            return ['document' => null, 'reason' => 'unreadable'];
        }

        $reason = 'no_qr';
        foreach ($images as $image) {
            $text = $this->read($image);
            if ($text === null) {
                continue;
            }
            if ($document = $this->documentFor($text)) {
                return ['document' => $document, 'reason' => null];
            }
            $reason = 'unknown_code';
        }

        return ['document' => null, 'reason' => $reason];
    }

    /** Newer forms carry an address ending in their token; older ones only the document number. */
    public function documentFor(string $text): ?GeneratedDocument
    {
        $text = trim($text);
        if (preg_match('~/d/([A-Za-z0-9_-]{22,})/?$~', $text, $m)) {
            return GeneratedDocument::where('scan_token', $m[1])->whereNull('scan_revoked_at')->first();
        }

        return $text === '' ? null : GeneratedDocument::where('document_no', $text)->first();
    }

    private function open(string $path): ?GdImage
    {
        $size = @getimagesize($path);
        if (! $size || $size[0] * $size[1] > 40_000_000) {
            return null;
        }

        return @imagecreatefromstring((string) file_get_contents($path)) ?: null;
    }

    /** The whole picture first, then its parts: on a photographed page the code is small. */
    private function read(GdImage $image): ?string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $parts = [[0.0, 0.0, 1.0]];
        // Each part's size, and where the parts of that size start: they overlap, so a code is never cut in two.
        foreach ([[0.55, [0.0, 0.45]], [0.4, [0.0, 0.3, 0.6]]] as [$size, $starts]) {
            foreach ($starts as $y) {
                foreach ($starts as $x) {
                    $parts[] = [$x, $y, $size];
                }
            }
        }

        foreach ([1200, 1800] as $target) {
            foreach ($parts as [$x, $y, $size]) {
                $w = (int) ($width * $size);
                $h = (int) ($height * $size);
                if ($w < 30 || $h < 30) {
                    continue;
                }
                $scale = min(1, $target / max($w, $h));
                $part = imagecreatetruecolor((int) ($w * $scale), (int) ($h * $scale));
                imagefill($part, 0, 0, 0xFFFFFF);
                imagecopyresampled($part, $image, 0, 0, (int) ($width * $x), (int) ($height * $y), imagesx($part), imagesy($part), $w, $h);
                try {
                    $text = (new QrReader($part, QrReader::SOURCE_TYPE_RESOURCE, false))->text(['TRY_HARDER' => true]);
                } catch (\Throwable) {
                    // The library throws on some pictures without a code; the next part is tried.
                    $text = false;
                }
                if (is_string($text) && $text !== '') {
                    return $text;
                }
            }
        }

        return null;
    }
}
