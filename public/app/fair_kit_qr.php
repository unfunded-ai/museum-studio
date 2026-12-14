<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/*
 * QR codes for the fair kit labels (issue #759). A plain QR code (ISO/IEC 18004):
 * byte mode, error correction level M (about 15% of the code can be scuffed and it
 * still reads), the smallest version that holds the text, and the mask with the
 * lowest penalty. Studio has no QR library and nothing is fetched from elsewhere,
 * so the code is drawn here and printed as squares in the PDF.
 */
final class FairKitQr
{
    /** Error correction codewords per block, level M, versions 1 to 40. */
    private const ECC_PER_BLOCK = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
    /** Error correction blocks, level M, versions 1 to 40. */
    private const BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];

    private int $version;
    private int $size;
    /** @var list<list<bool>> */
    private array $modules = [];
    /** @var list<list<bool>> */
    private array $isFunction = [];

    /**
     * The code as rows of dark (true) and light (false) modules, without the quiet zone.
     *
     * @return list<list<bool>>
     */
    public static function matrix(string $text): array
    {
        return (new self($text))->modules;
    }

    private function __construct(string $text)
    {
        $data = $text === '' ? [] : array_values(unpack('C*', $text));
        for ($version = 1; ; $version++) {
            if ($version > 40) throw new InvalidArgumentException('The address is too long for a QR code.');
            $countBits = $version <= 9 ? 8 : 16;
            if (4 + $countBits + 8 * count($data) <= self::dataCodewords($version) * 8) break;
        }
        $this->version = $version;
        $this->size = $version * 4 + 17;

        $bits = [];
        $append = static function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) $bits[] = ($value >> $i) & 1;
        };
        $append(0x4, 4);
        $append(count($data), $countBits);
        foreach ($data as $byte) $append($byte, 8);
        $capacity = self::dataCodewords($version) * 8;
        $append(0, min(4, $capacity - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) $append($pad, 8);
        $bytes = [];
        foreach (array_chunk($bits, 8) as $chunk) $bytes[] = (int) bindec(implode('', $chunk));

        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
        $this->drawFunctionPatterns();
        $this->drawCodewords($this->addEccAndInterleave($bytes));

        $best = 0;
        $lowest = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($mask);
            $penalty = $this->penalty();
            if ($penalty < $lowest) { $best = $mask; $lowest = $penalty; }
            $this->applyMask($mask);
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);
    }

    private static function rawDataModules(int $version): int
    {
        $result = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $align = intdiv($version, 7) + 2;
            $result -= (25 * $align - 10) * $align - 55;
            if ($version >= 7) $result -= 36;
        }
        return $result;
    }

    private static function dataCodewords(int $version): int
    {
        return intdiv(self::rawDataModules($version), 8) - self::ECC_PER_BLOCK[$version] * self::BLOCKS[$version];
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x < 0 || $x >= $this->size || $y < 0 || $y >= $this->size) continue;
                    $distance = max(abs($dx), abs($dy));
                    $this->set($x, $y, $distance !== 2 && $distance !== 4);
                }
            }
        }
        $positions = $this->alignmentPositions();
        $count = count($positions);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) continue;
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) $this->set($positions[$i] + $dx, $positions[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
        $this->drawFormatBits(0);
        if ($this->version >= 7) {
            $remainder = $this->version;
            for ($i = 0; $i < 12; $i++) $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            $bits = $this->version << 12 | $remainder;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    /** @return list<int> */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) return [];
        $count = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 8 + $count * 3 + 5, $count * 4 - 4) * 2;
        $positions = [];
        for ($i = 0, $position = $this->size - 7; $i < $count - 1; $i++, $position -= $step) array_unshift($positions, $position);
        array_unshift($positions, 6);
        return $positions;
    }

    private function drawFormatBits(int $mask): void
    {
        // Level M is 00 in the format bits.
        $data = $mask;
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        $bits = ($data << 10 | $remainder) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $this->set(8, $i, $bit($i));
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) $this->set(14 - $i, 8, $bit($i));
        for ($i = 0; $i < 8; $i++) $this->set($this->size - 1 - $i, 8, $bit($i));
        for ($i = 8; $i < 15; $i++) $this->set(8, $this->size - 15 + $i, $bit($i));
        $this->set(8, $this->size - 8, true);
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private function addEccAndInterleave(array $data): array
    {
        $blocks = self::BLOCKS[$this->version];
        $eccLength = self::ECC_PER_BLOCK[$this->version];
        $raw = intdiv(self::rawDataModules($this->version), 8);
        $shortBlocks = $blocks - $raw % $blocks;
        $shortLength = intdiv($raw, $blocks);
        $divisor = self::divisor($eccLength);
        $all = [];
        for ($i = 0, $k = 0; $i < $blocks; $i++) {
            $length = $shortLength - $eccLength + ($i < $shortBlocks ? 0 : 1);
            $block = array_slice($data, $k, $length);
            $k += $length;
            $ecc = self::remainder($block, $divisor);
            if ($i < $shortBlocks) $block[] = 0;
            $all[] = array_merge($block, $ecc);
        }
        $result = [];
        $width = count($all[0]);
        for ($i = 0; $i < $width; $i++) {
            foreach ($all as $j => $block) {
                if ($i !== $shortLength - $eccLength || $j >= $shortBlocks) $result[] = $block[$i];
            }
        }
        return $result;
    }

    /** @return list<int> */
    private static function divisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::multiply($result[$j], $root);
                if ($j + 1 < $degree) $result[$j] ^= $result[$j + 1];
            }
            $root = self::multiply($root, 0x02);
        }
        return $result;
    }

    /**
     * @param list<int> $data
     * @param list<int> $divisor
     * @return list<int>
     */
    private static function remainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coefficient) $result[$i] ^= self::multiply($coefficient, $factor);
        }
        return $result;
    }

    private static function multiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    /** @param list<int> $data */
    private function drawCodewords(array $data): void
    {
        $total = count($data) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vertical : $vertical;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert && !$this->isFunction[$y][$x]) $this->modules[$y][$x] = !$this->modules[$y][$x];
            }
        }
    }

    private function penalty(): int
    {
        $result = 0;
        $size = $this->size;
        foreach ([false, true] as $columns) {
            for ($a = 0; $a < $size; $a++) {
                $runColor = false;
                $run = 0;
                $history = [0, 0, 0, 0, 0, 0, 0];
                for ($b = 0; $b < $size; $b++) {
                    $dark = $columns ? $this->modules[$b][$a] : $this->modules[$a][$b];
                    if ($dark === $runColor) {
                        $run++;
                        if ($run === 5) $result += 3;
                        elseif ($run > 5) $result++;
                    } else {
                        $this->addHistory($run, $history);
                        if (!$runColor) $result += $this->finderPatterns($history) * 40;
                        $runColor = $dark;
                        $run = 1;
                    }
                }
                if ($runColor) { $this->addHistory($run, $history); $run = 0; }
                $this->addHistory($run + $size, $history);
                $result += $this->finderPatterns($history) * 40;
            }
        }
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $color = $this->modules[$y][$x];
                if ($color) $dark++;
                if ($x < $size - 1 && $y < $size - 1 && $color === $this->modules[$y][$x + 1] && $color === $this->modules[$y + 1][$x] && $color === $this->modules[$y + 1][$x + 1]) $result += 3;
            }
        }
        $total = $size * $size;
        $result += ((int) ceil(abs($dark * 20 - $total * 10) / $total) - 1) * 10;
        return $result;
    }

    /** @param list<int> $history */
    private function addHistory(int $run, array &$history): void
    {
        if ($history[0] === 0) $run += $this->size;
        array_pop($history);
        array_unshift($history, $run);
    }

    /** @param list<int> $history */
    private function finderPatterns(array $history): int
    {
        $n = $history[1];
        $core = $n > 0 && $history[2] === $n && $history[3] === $n * 3 && $history[4] === $n && $history[5] === $n;
        return ($core && $history[0] >= $n * 4 && $history[6] >= $n ? 1 : 0) + ($core && $history[6] >= $n * 4 && $history[0] >= $n ? 1 : 0);
    }
}
