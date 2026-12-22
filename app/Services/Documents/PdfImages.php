<?php

namespace App\Services\Documents;

use GdImage;

/**
 * The pictures inside a PDF, which is what a scanner writes: one picture of each page. No page is drawn here
 * (that needs Ghostscript), so a PDF made of text and lines only gives no pictures.
 */
class PdfImages
{
    private const MAX_IMAGES = 6;

    private const MAX_PIXELS = 40_000_000;

    private string $pdf = '';

    /** @var array<int, array{dict: string, stream: ?string}> */
    private array $objects = [];

    /**
     * The pictures of the first page; of the file, in its order, when the pages cannot be followed.
     *
     * @return list<GdImage>
     */
    public function firstPage(string $pdf): array
    {
        $this->pdf = $pdf;
        $this->index();
        $page = $this->findFirstPage();
        $ids = $page !== null ? $this->imagesOf($page) : [];
        if (! $ids) {
            $ids = $page !== null ? [] : array_keys(array_filter($this->objects, fn ($o) => $this->isImage($o['dict'])));
        }

        $images = [];
        foreach (array_slice($ids, 0, self::MAX_IMAGES) as $id) {
            if ($image = $this->decode($this->objects[$id])) {
                $images[] = $image;
            }
        }

        return $images;
    }

    private function index(): void
    {
        $this->objects = [];
        preg_match_all('/(?<!\d)(\d+)\s+\d+\s+obj\b/', $this->pdf, $found, PREG_OFFSET_CAPTURE);
        $end = 0;
        foreach ($found[0] as $i => [$head, $at]) {
            // A match inside the bytes of the object before it is not an object.
            if ($at < $end) {
                continue;
            }
            $start = $at + strlen($head);
            $close = strpos($this->pdf, 'endobj', $start);
            $mark = strpos($this->pdf, 'stream', $start);
            $stream = null;
            if ($mark !== false && ($close === false || $mark < $close)) {
                $dict = substr($this->pdf, $start, $mark - $start);
                $from = $mark + 6;
                $from += substr($this->pdf, $from, 2) === "\r\n" ? 2 : 1;
                $to = strpos($this->pdf, 'endstream', $from);
                if ($to === false) {
                    continue;
                }
                $length = preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $m) ? (int) $m[1] : null;
                $stream = $length !== null && $length <= $to - $from
                    ? substr($this->pdf, $from, $length)
                    : rtrim(substr($this->pdf, $from, $to - $from), "\r\n");
                $end = $to;
            } else {
                $dict = substr($this->pdf, $start, ($close === false ? strlen($this->pdf) : $close) - $start);
                $end = $close === false ? $start : $close;
            }
            $this->objects[(int) $found[1][$i][0]] = ['dict' => $dict, 'stream' => $stream];
        }

        // Newer PDFs pack the small objects, the pages among them, into object streams.
        foreach ($this->objects as $object) {
            if ($object['stream'] === null || ! preg_match('/\/Type\s*\/ObjStm\b/', $object['dict'])) {
                continue;
            }
            $data = $this->inflate($object['stream']);
            if ($data === null || ! preg_match('/\/First\s+(\d+)/', $object['dict'], $first)) {
                continue;
            }
            preg_match_all('/(\d+)\s+(\d+)/', substr($data, 0, (int) $first[1]), $pairs, PREG_SET_ORDER);
            foreach ($pairs as $i => [, $id, $offset]) {
                $from = (int) $first[1] + (int) $offset;
                $to = isset($pairs[$i + 1]) ? (int) $first[1] + (int) $pairs[$i + 1][2] : strlen($data);
                $this->objects[(int) $id] = ['dict' => substr($data, $from, $to - $from), 'stream' => null];
            }
        }
    }

    private function findFirstPage(): ?int
    {
        $root = null;
        if (preg_match_all('/\/Root\s+(\d+)\s+\d+\s+R/', $this->pdf, $m)) {
            $root = (int) end($m[1]);
        }
        $node = $this->reference($this->objects[$root]['dict'] ?? '', 'Pages');
        for ($depth = 0; $node !== null && $depth < 32; $depth++) {
            $dict = $this->objects[$node]['dict'] ?? '';
            if (preg_match('/\/Type\s*\/Page\b/', $dict)) {
                return $node;
            }
            $node = preg_match('/\/Kids\s*\[\s*(\d+)\s+\d+\s+R/', $dict, $kid) ? (int) $kid[1] : null;
        }

        return null;
    }

    /** @return list<int> the image objects a page or a form drawn on it uses */
    private function imagesOf(int $id, int $depth = 0): array
    {
        // Resources may sit on the page or be inherited from the nodes above it.
        $resources = null;
        for ($node = $id, $i = 0; $node !== null && $i < 32; $i++) {
            $dict = $this->objects[$node]['dict'] ?? '';
            if (str_contains($dict, '/Resources')) {
                $ref = $this->reference($dict, 'Resources');
                $resources = $ref !== null ? ($this->objects[$ref]['dict'] ?? '') : $dict;
                break;
            }
            $node = $this->reference($dict, 'Parent');
        }
        if ($resources === null) {
            return [];
        }
        $ref = $this->reference($resources, 'XObject');
        $list = $ref !== null ? ($this->objects[$ref]['dict'] ?? '')
            : (preg_match('/\/XObject\s*<<(.*?)>>/s', $resources, $m) ? $m[1] : '');
        preg_match_all('/\/[^\s\/<>\[\]()]+\s+(\d+)\s+\d+\s+R/', $list, $found);

        $images = [];
        foreach ($found[1] as $child) {
            $dict = $this->objects[(int) $child]['dict'] ?? '';
            if ($this->isImage($dict)) {
                $images[] = (int) $child;
            } elseif ($depth < 3 && preg_match('/\/Subtype\s*\/Form\b/', $dict)) {
                $images = [...$images, ...$this->imagesOf((int) $child, $depth + 1)];
            }
        }

        return $images;
    }

    private function reference(string $dict, string $key): ?int
    {
        return preg_match('/\/'.$key.'\s+(\d+)\s+\d+\s+R/', $dict, $m) ? (int) $m[1] : null;
    }

    private function isImage(string $dict): bool
    {
        return (bool) preg_match('/\/Subtype\s*\/Image\b/', $dict);
    }

    private function inflate(string $data): ?string
    {
        $out = @gzuncompress($data, 64 * 1024 * 1024);

        return $out === false ? null : $out;
    }

    /** JPEG and plainly compressed pictures. Fax, JBIG2 and JPEG 2000 pictures are left for a person. */
    private function decode(array $object): ?GdImage
    {
        ['dict' => $dict, 'stream' => $data] = $object;
        if ($data === null) {
            return null;
        }
        $width = preg_match('/\/Width\s+(\d+)/', $dict, $m) ? (int) $m[1] : 0;
        $height = preg_match('/\/Height\s+(\d+)/', $dict, $m) ? (int) $m[1] : 0;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            return null;
        }
        preg_match('/\/Filter\s*(\[[^\]]*\]|\/\w+)/', $dict, $m);
        preg_match_all('/\/(\w+)/', $m[1] ?? '', $names);
        foreach ($names[1] as $filter) {
            if ($filter === 'DCTDecode') {
                return @imagecreatefromstring($data) ?: null;
            }
            if ($filter !== 'FlateDecode' || ($data = $this->inflate($data)) === null) {
                return null;
            }
        }

        return $this->raw($dict, $data, $width, $height);
    }

    private function raw(string $dict, string $data, int $width, int $height): ?GdImage
    {
        $bits = preg_match('/\/BitsPerComponent\s+(\d+)/', $dict, $m) ? (int) $m[1] : 8;
        $colors = str_contains($dict, '/DeviceRGB') ? 3 : (str_contains($dict, '/DeviceGray') ? 1 : 0);
        if (! $colors || ($bits !== 8 && ! ($bits === 1 && $colors === 1))) {
            return null;
        }
        $row = intdiv($width * $colors * $bits + 7, 8);
        if (preg_match('/\/Predictor\s+(\d+)/', $dict, $m) && (int) $m[1] >= 10) {
            $data = $this->unfilter($data, $row, $height, $bits === 8 ? $colors : 1);
        }
        if (strlen($data) < $row * $height) {
            return null;
        }

        // Shrunk while reading: a code is still readable and a large scan does not take minutes.
        $step = max(1, (int) ceil(max($width, $height) / 2400));
        $image = imagecreatetruecolor(intdiv($width, $step), intdiv($height, $step));
        for ($y = 0; $y < intdiv($height, $step); $y++) {
            $line = $y * $step * $row;
            for ($x = 0; $x < intdiv($width, $step); $x++) {
                $at = $x * $step;
                if ($bits === 1) {
                    $on = (ord($data[$line + ($at >> 3)]) >> (7 - ($at & 7))) & 1;
                    $color = $on ? 0xFFFFFF : 0;
                } elseif ($colors === 1) {
                    $color = ord($data[$line + $at]) * 0x010101;
                } else {
                    $p = $line + $at * 3;
                    $color = (ord($data[$p]) << 16) | (ord($data[$p + 1]) << 8) | ord($data[$p + 2]);
                }
                imagesetpixel($image, $x, $y, $color);
            }
        }

        return $image;
    }

    /** Undoes the PNG row filters some writers apply before compressing. */
    private function unfilter(string $data, int $row, int $height, int $step): string
    {
        $out = '';
        $previous = array_fill(0, $row, 0);
        for ($y = 0; $y < $height; $y++) {
            $line = substr($data, $y * ($row + 1), $row + 1);
            if (strlen($line) < $row + 1) {
                break;
            }
            $type = ord($line[0]);
            $current = array_values(unpack('C*', substr($line, 1)));
            for ($i = 0; $i < $row; $i++) {
                $left = $i >= $step ? $current[$i - $step] : 0;
                $up = $previous[$i];
                $corner = $i >= $step ? $previous[$i - $step] : 0;
                $add = match ($type) {
                    1 => $left,
                    2 => $up,
                    3 => ($left + $up) >> 1,
                    4 => $this->paeth($left, $up, $corner),
                    default => 0,
                };
                $current[$i] = ($current[$i] + $add) & 255;
            }
            $out .= pack('C*', ...$current);
            $previous = $current;
        }

        return $out;
    }

    private function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        [$pa, $pb, $pc] = [abs($p - $a), abs($p - $b), abs($p - $c)];

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }
}
