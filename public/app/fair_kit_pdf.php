<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/*
 * A small PDF writer for the fair kit (issue #759). Labels must print at true
 * size, so the file is built here in points (72 to the inch) rather than left to
 * a browser's print scaling. It knows only what the kit needs: pages, text in
 * Helvetica, filled squares, thin lines and JPEG pictures.
 *
 * Text uses the PDF's built-in Helvetica with Windows-1252 letters, which covers
 * English, Spanish, French and the other Western European languages. A letter
 * outside that set prints as "?".
 */
final class FairKitPdf
{
    /** Helvetica widths in thousandths of the font size, characters 32 to 255 (Windows-1252). */
    private const WIDTHS = [
        'Helvetica' => [
            278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
            1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
            333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,350,
            556,350,222,556,333,1000,556,556,333,1000,667,333,1000,350,611,350,350,222,222,333,333,350,556,1000,333,1000,500,333,944,350,500,667,
            278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,
            667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,
            556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500,
        ],
        'Helvetica-Bold' => [
            278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,
            975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,
            333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,350,
            556,350,278,556,500,1000,556,556,333,1000,667,333,1000,350,611,350,350,278,278,500,500,350,556,1000,333,1000,556,333,944,350,500,667,
            278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,
            722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,
            556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556,
        ],
    ];

    /** @var list<array{w: float, h: float, content: string, images: list<string>}> */
    private array $pages = [];
    /** @var array<string, array{data: string, w: int, h: int}> */
    private array $images = [];
    private int $page = -1;

    public function __construct(private readonly string $title = '') {}

    public function addPage(float $width, float $height): void
    {
        $this->pages[] = ['w' => $width, 'h' => $height, 'content' => '', 'images' => []];
        $this->page = count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** UTF-8 to the bytes Helvetica prints. */
    public static function encode(string $text): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        if ($converted === false) {
            $converted = '';
            foreach (mb_str_split($text) as $letter) {
                $one = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $letter);
                $converted .= $one === false || $one === '' ? '?' : $one;
            }
        }
        return $converted;
    }

    /** Width in points of already-encoded text. */
    public static function width(string $encoded, bool $bold, float $size): float
    {
        $widths = self::WIDTHS[$bold ? 'Helvetica-Bold' : 'Helvetica'];
        $total = 0;
        foreach (str_split($encoded) as $byte) {
            $code = ord($byte);
            $total += $code >= 32 ? $widths[$code - 32] : 0;
        }
        return $total * $size / 1000;
    }

    /**
     * Break text into lines no wider than $width. When it needs more than
     * $maxLines, the last line ends with an ellipsis.
     *
     * @return list<string> encoded lines
     */
    public static function wrap(string $text, bool $bold, float $size, float $width, int $maxLines): array
    {
        $encoded = trim(self::encode($text));
        if ($encoded === '' || $maxLines < 1) return [];
        $lines = [];
        $current = '';
        foreach (explode(' ', $encoded) as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if (self::width($candidate, $bold, $size) <= $width) { $current = $candidate; continue; }
            if ($current !== '') { $lines[] = $current; $current = ''; }
            while (self::width($word, $bold, $size) > $width && strlen($word) > 1) {
                $cut = strlen($word) - 1;
                while ($cut > 1 && self::width(substr($word, 0, $cut), $bold, $size) > $width) $cut--;
                $lines[] = substr($word, 0, $cut);
                $word = substr($word, $cut);
            }
            $current = $word;
        }
        if ($current !== '') $lines[] = $current;
        if (count($lines) <= $maxLines) return $lines;
        $lines = array_slice($lines, 0, $maxLines);
        $ellipsis = "\x85";
        $last = $lines[$maxLines - 1];
        while ($last !== '' && self::width(rtrim($last) . $ellipsis, $bold, $size) > $width) $last = substr($last, 0, -1);
        $lines[$maxLines - 1] = rtrim($last) . $ellipsis;
        return $lines;
    }

    /** One line of encoded text. $top is the distance from the top of the page to the text's baseline. */
    public function text(float $x, float $top, string $encoded, bool $bold, float $size, float $gray = 0.0): void
    {
        if ($encoded === '') return;
        $escaped = strtr($encoded, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ']);
        $this->out(sprintf('BT %s g /%s %s Tf %s %s Td (%s) Tj ET', self::n($gray), $bold ? 'F2' : 'F1', self::n($size), self::n($x), self::n($this->y($top)), $escaped));
    }

    /** The same, ending at $right. */
    public function textRight(float $right, float $top, string $encoded, bool $bold, float $size, float $gray = 0.0): void
    {
        $this->text($right - self::width($encoded, $bold, $size), $top, $encoded, $bold, $size, $gray);
    }

    /** A thin line, for cut guides and the rules of the price list. */
    public function line(float $x1, float $top1, float $x2, float $top2, float $gray, float $weight = 0.5): void
    {
        $this->out(sprintf('%s G %s w %s %s m %s %s l S', self::n($gray), self::n($weight), self::n($x1), self::n($this->y($top1)), self::n($x2), self::n($this->y($top2))));
    }

    /** A rectangle outline. */
    public function box(float $x, float $top, float $width, float $height, float $gray, float $weight = 0.5): void
    {
        $this->out(sprintf('%s G %s w %s %s %s %s re S', self::n($gray), self::n($weight), self::n($x), self::n($this->y($top + $height)), self::n($width), self::n($height)));
    }

    /**
     * A QR code: its dark modules as filled squares, inside a light quiet zone
     * four modules wide. $size is the whole square, quiet zone included.
     *
     * @param list<list<bool>> $matrix
     */
    public function qr(float $x, float $top, float $size, array $matrix): void
    {
        $count = count($matrix);
        if ($count === 0) return;
        $module = $size / ($count + 8);
        $paths = [];
        foreach ($matrix as $row => $cells) {
            $start = null;
            foreach ([...$cells, false] as $column => $dark) {
                if ($dark && $start === null) $start = $column;
                if (!$dark && $start !== null) {
                    $paths[] = sprintf('%s %s %s %s re', self::n($x + (4 + $start) * $module), self::n($this->y($top + (4 + $row + 1) * $module)), self::n(($column - $start) * $module), self::n($module));
                    $start = null;
                }
            }
        }
        $this->out('0 g ' . implode(' ', $paths) . ' f');
    }

    /** A JPEG picture fitted inside the box, keeping its shape. */
    public function jpeg(string $name, string $data, int $pixelWidth, int $pixelHeight, float $x, float $top, float $boxWidth, float $boxHeight): void
    {
        if ($pixelWidth < 1 || $pixelHeight < 1) return;
        $this->images[$name] ??= ['data' => $data, 'w' => $pixelWidth, 'h' => $pixelHeight];
        $scale = min($boxWidth / $pixelWidth, $boxHeight / $pixelHeight);
        $width = $pixelWidth * $scale;
        $height = $pixelHeight * $scale;
        $left = $x + ($boxWidth - $width) / 2;
        $upper = $top + ($boxHeight - $height) / 2;
        if (!in_array($name, $this->pages[$this->page]['images'], true)) $this->pages[$this->page]['images'][] = $name;
        $this->out(sprintf('q %s 0 0 %s %s %s cm /%s Do Q', self::n($width), self::n($height), self::n($left), self::n($this->y($upper + $height)), $name));
    }

    public function output(): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R /ViewerPreferences << /PrintScaling /None >> >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Title ' . self::literal(self::encode($this->title)) . ' /Creator (Museum.Studio) /Producer (Museum.Studio) >>';
        $next = 6;
        $imageIds = [];
        foreach ($this->images as $name => $image) {
            $imageIds[$name] = $next;
            $objects[$next++] = ['<< /Type /XObject /Subtype /Image /Width ' . $image['w'] . ' /Height ' . $image['h'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($image['data']) . ' >>', $image['data']];
        }
        $kids = [];
        foreach ($this->pages as $page) {
            $content = (string) gzcompress($page['content']);
            $contentId = $next++;
            $objects[$contentId] = ['<< /Length ' . strlen($content) . ' /Filter /FlateDecode >>', $content];
            $xobjects = '';
            foreach ($page['images'] as $name) $xobjects .= '/' . $name . ' ' . $imageIds[$name] . ' 0 R ';
            $pageId = $next++;
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::n($page['w']) . ' ' . self::n($page['h']) . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>' . ($xobjects !== '' ? ' /XObject << ' . $xobjects . '>>' : '') . ' >> /Contents ' . $contentId . ' 0 R >>';
            $kids[] = $pageId . ' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . (is_array($object) ? $object[0] . "\nstream\n" . $object[1] . "\nendstream" : $object) . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($next) . "\n0000000000 65535 f \n";
        for ($id = 1; $id < $next; $id++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        return $pdf . "trailer\n<< /Size " . $next . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    private function out(string $operator): void
    {
        if ($this->page < 0) throw new LogicException('Add a page before drawing on it.');
        $this->pages[$this->page]['content'] .= $operator . "\n";
    }

    private function y(float $top): float
    {
        return $this->pages[$this->page]['h'] - $top;
    }

    private static function n(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        return $text === '-0' || $text === '' ? '0' : $text;
    }

    private static function literal(string $encoded): string
    {
        return '(' . strtr($encoded, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
    }
}
