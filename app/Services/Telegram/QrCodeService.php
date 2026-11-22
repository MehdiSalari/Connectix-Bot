<?php

declare(strict_types=1);

namespace App\Services\Telegram;

/**
 * Local QR code generator (no external service, no third-party library).
 * ============================================================================
 * Byte mode, error correction level L, versions 1..10 (up to 271 bytes).
 * Output: a PNG file written with zlib only (no GD needed).
 *
 * Used to send the subscription QR to the user without giving the
 * subscription link to a third-party image service.
 * ============================================================================
 */
class QrCodeService
{
    /** Error-correction L: [version => [total data codewords, ecc per block, group1 blocks, group1 data cw, group2 blocks, group2 data cw]] */
    private const EC_L = [
        1 => [19,  7, 1, 19, 0, 0],
        2 => [34, 10, 1, 34, 0, 0],
        3 => [55, 15, 1, 55, 0, 0],
        4 => [80, 20, 1, 80, 0, 0],
        5 => [108, 26, 1, 108, 0, 0],
        6 => [136, 18, 2, 68, 0, 0],
        7 => [156, 20, 2, 78, 0, 0],
        8 => [194, 24, 2, 97, 0, 0],
        9 => [232, 30, 2, 116, 0, 0],
        10 => [274, 18, 2, 68, 2, 69],
    ];

    private const ALIGN = [
        2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    private const ECL_L_BITS = 1;      // format bits for level L

    private const QUIET = 4;           // quiet zone in modules

    private const SCALE = 8;           // pixels per module

    private static ?array $exp = null;

    private static ?array $log = null;

    /** Maximum payload (bytes) this encoder accepts. */
    public static function maxBytes(): int
    {
        return 271;
    }

    /** Writes a PNG QR code for $text to $path. Returns true on success. Throws on invalid input. */
    public static function toPngFile(string $text, string $path): bool
    {
        $png = self::toPng($text);

        return file_put_contents($path, $png) !== false;
    }

    public static function toPng(string $text): string
    {
        $modules = self::encode($text);

        return self::png($modules);
    }

    /** Returns the module matrix (1 = dark) for $text. */
    public static function encode(string $text): array
    {
        $len = strlen($text);
        if ($len === 0) {
            throw new \InvalidArgumentException('empty text');
        }
        $version = null;
        for ($v = 1; $v <= 10; $v++) {
            $cap = self::dataCapacityBytes($v, $len);
            if ($cap !== null) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new \RuntimeException('text too long for QR version 10');
        }

        $data = self::buildDataCodewords($text, $version);
        $codewords = self::interleave($data, $version);

        $size = 17 + 4 * $version;
        [$mods, $func] = self::baseMatrix($version, $size);
        self::placeData($mods, $func, $codewords, $size);

        // choose the best mask (lowest penalty)
        $best = null;
        $bestPenalty = PHP_INT_MAX;
        $bestMask = 0;
        for ($mask = 0; $mask < 8; $mask++) {
            $cand = $mods;
            self::applyMask($cand, $func, $mask, $size);
            self::drawFormat($cand, $size, $mask);
            $p = self::penalty($cand, $size);
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $best = $cand;
                $bestMask = $mask;
            }
        }

        return $best;
    }

    /* ----------------------------------------------------- capacity & data */

    private static function countBits(int $version): int
    {
        return $version <= 9 ? 8 : 16;
    }

    /** Payload bytes that fit in $version, or null when $len does not fit. */
    private static function dataCapacityBytes(int $version, int $len): ?int
    {
        [$dataCw] = self::EC_L[$version];
        $bits = $dataCw * 8;
        $overhead = 4 + self::countBits($version);
        $cap = intdiv($bits - $overhead, 8);

        return $len <= $cap ? $cap : null;
    }

    private static function buildDataCodewords(string $text, int $version): array
    {
        [$dataCw] = self::EC_L[$version];
        $bits = [];
        $put = function (int $value, int $n) use (&$bits) {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $put(0b0100, 4);                                  // byte mode
        $put(strlen($text), self::countBits($version));
        foreach (str_split($text) as $ch) {
            $put(ord($ch), 8);
        }
        $capBits = $dataCw * 8;
        for ($i = 0; $i < 4 && count($bits) < $capBits; $i++) {
            $bits[] = 0;
        }   // terminator
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }                           // byte align
        $bytes = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $b = 0;
            for ($j = 0; $j < 8; $j++) {
                $b = ($b << 1) | $bits[$i + $j];
            }
            $bytes[] = $b;
        }
        $pad = [0xEC, 0x11];
        for ($i = 0; count($bytes) < $dataCw; $i++) {
            $bytes[] = $pad[$i % 2];
        }

        return $bytes;
    }

    /** Splits into blocks, adds Reed-Solomon ECC, interleaves. */
    private static function interleave(array $data, int $version): array
    {
        [, $eccLen, $g1n, $g1len, $g2n, $g2len] = self::EC_L[$version];
        $blocks = [];
        $pos = 0;
        for ($i = 0; $i < $g1n; $i++) {
            $blocks[] = array_slice($data, $pos, $g1len);
            $pos += $g1len;
        }
        for ($i = 0; $i < $g2n; $i++) {
            $blocks[] = array_slice($data, $pos, $g2len);
            $pos += $g2len;
        }
        $ecc = array_map(fn ($b) => self::rsEncode($b, $eccLen), $blocks);

        $out = [];
        $maxData = max(array_map('count', $blocks));
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($blocks as $b) {
                if ($i < count($b)) {
                    $out[] = $b[$i];
                }
            }
        }
        for ($i = 0; $i < $eccLen; $i++) {
            foreach ($ecc as $e) {
                $out[] = $e[$i];
            }
        }

        return $out;
    }

    /* ------------------------------------------------------ Reed-Solomon */

    private static function initGf(): void
    {
        if (self::$exp !== null) {
            return;
        }
        self::$exp = array_fill(0, 512, 0);
        self::$log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            self::$exp[$i] = self::$exp[$i - 255];
        }
    }

    private static function gfMul(int $a, int $b): int
    {
        self::initGf();
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return self::$exp[self::$log[$a] + self::$log[$b]];
    }

    private static function rsEncode(array $data, int $eccLen): array
    {
        self::initGf();
        $gen = [1];
        for ($i = 0; $i < $eccLen; $i++) {
            $gen = self::polyMul($gen, [1, self::$exp[$i]]);
        }
        $msg = array_merge($data, array_fill(0, $eccLen, 0));
        for ($i = 0; $i < count($data); $i++) {
            $coef = $msg[$i];
            if ($coef !== 0) {
                for ($j = 1; $j < count($gen); $j++) {
                    $msg[$i + $j] ^= self::gfMul($gen[$j], $coef);
                }
            }
        }

        return array_slice($msg, count($data));
    }

    private static function polyMul(array $a, array $b): array
    {
        $r = array_fill(0, count($a) + count($b) - 1, 0);
        foreach ($a as $i => $x) {
            foreach ($b as $j => $y) {
                $r[$i + $j] ^= self::gfMul($x, $y);
            }
        }

        return $r;
    }

    /* ------------------------------------------------------------ matrix */

    /** Finder, timing, alignment, format/version placeholders. Returns [modules, isFunction]. */
    private static function baseMatrix(int $version, int $size): array
    {
        $mods = array_fill(0, $size, array_fill(0, $size, 0));
        $func = array_fill(0, $size, array_fill(0, $size, false));
        $set = function (int $x, int $y, bool|int $v) use (&$mods, &$func, $size) {
            if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) {
                return;
            }
            $mods[$y][$x] = $v ? 1 : 0;
            $func[$y][$x] = true;
        };

        // finder patterns + separators
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$ox, $oy]) {
            for ($r = -1; $r <= 7; $r++) {
                for ($c = -1; $c <= 7; $c++) {
                    $dark = ($r >= 0 && $r <= 6 && ($c === 0 || $c === 6))
                         || ($c >= 0 && $c <= 6 && ($r === 0 || $r === 6))
                         || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4);
                    $set($ox + $c, $oy + $r, $dark);
                }
            }
        }
        // timing
        for ($i = 8; $i < $size - 8; $i++) {
            $set($i, 6, $i % 2 === 0);
            $set(6, $i, $i % 2 === 0);
        }
        // alignment
        $pos = self::ALIGN[$version] ?? [];
        $last = end($pos);
        foreach ($pos as $ay) {
            foreach ($pos as $ax) {
                if (($ax === 6 && $ay === 6) || ($ax === 6 && $ay === $last) || ($ax === $last && $ay === 6)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // reserve format areas (values written later)
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $func[8][$i] = true;
                $func[$i][8] = true;
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $func[8][$size - 1 - $i] = true;
            $func[$size - 1 - $i][8] = true;
        }
        $mods[$size - 8][8] = 1;          // dark module
        $func[$size - 8][8] = true;

        // version information (version >= 7)
        if ($version >= 7) {
            $vbits = self::versionBits($version);
            for ($i = 0; $i < 18; $i++) {
                $bit = ($vbits >> $i) & 1;
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $set($a, $b, $bit);
                $set($b, $a, $bit);
            }
        }

        return [$mods, $func];
    }

    private static function formatBits(int $ecl, int $mask): int
    {
        $data = ($ecl << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }

        return (($data << 10) | $rem) ^ 0x5412;
    }

    private static function versionBits(int $version): int
    {
        $rem = $version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }

        return ($version << 12) | $rem;
    }

    /** Writes the 15 format bits (two copies). Module (x,y): x = column, y = row. */
    private static function drawFormat(array &$m, int $size, int $mask): void
    {
        $bits = self::formatBits(self::ECL_L_BITS, $mask);
        $bit = fn (int $i): int => ($bits >> $i) & 1;
        for ($i = 0; $i <= 5; $i++) {
            $m[$i][8] = $bit($i);
        }
        $m[7][8] = $bit(6);
        $m[8][8] = $bit(7);
        $m[8][7] = $bit(8);
        for ($i = 9; $i <= 14; $i++) {
            $m[8][14 - $i] = $bit($i);
        }
        for ($i = 0; $i <= 7; $i++) {
            $m[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i <= 14; $i++) {
            $m[$size - 15 + $i][8] = $bit($i);
        }
        $m[$size - 8][8] = 1;
    }

    /** Zig-zag placement of the codeword bits into non-function modules. */
    private static function placeData(array &$m, array $func, array $codewords, int $size): void
    {
        $bits = [];
        foreach ($codewords as $cw) {
            for ($i = 7; $i >= 0; $i--) {
                $bits[] = ($cw >> $i) & 1;
            }
        }
        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (! $func[$y][$x] && $i < count($bits)) {
                        $m[$y][$x] = $bits[$i++];
                    }
                }
            }
        }
    }

    private static function maskBit(int $mask, int $x, int $y): bool
    {
        switch ($mask) {
            case 0: return ($x + $y) % 2 === 0;
            case 1: return $y % 2 === 0;
            case 2: return $x % 3 === 0;
            case 3: return ($x + $y) % 3 === 0;
            case 4: return (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0;
            case 5: return ($x * $y) % 2 + ($x * $y) % 3 === 0;
            case 6: return (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0;
            default: return (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0;
        }
    }

    private static function applyMask(array &$m, array $func, int $mask, int $size): void
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if (! $func[$y][$x] && self::maskBit($mask, $x, $y)) {
                    $m[$y][$x] ^= 1;
                }
            }
        }
    }

    /** ISO 18004 penalty score (lower is better). */
    private static function penalty(array $m, int $size): int
    {
        $score = 0;
        // rule 1: runs of 5+ same colour, rows and columns
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $size; $a++) {
                $run = 1;
                $prev = null;
                for ($b = 0; $b < $size; $b++) {
                    $v = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                    if ($v === $prev) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $score += 3 + ($run - 5);
                        }
                        $run = 1;
                        $prev = $v;
                    }
                }
                if ($run >= 5) {
                    $score += 3 + ($run - 5);
                }
            }
        }
        // rule 2: 2x2 blocks of one colour
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $v = $m[$y][$x];
                if ($v === $m[$y][$x + 1] && $v === $m[$y + 1][$x] && $v === $m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        // rule 3: finder-like patterns 1011101 with 4 light modules on one side
        $p1 = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
        $p2 = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];
        for ($a = 0; $a < $size; $a++) {
            for ($b = 0; $b <= $size - 11; $b++) {
                $row = [];
                $col = [];
                for ($k = 0; $k < 11; $k++) {
                    $row[] = $m[$a][$b + $k];
                    $col[] = $m[$b + $k][$a];
                }
                if ($row === $p1 || $row === $p2) {
                    $score += 40;
                }
                if ($col === $p1 || $col === $p2) {
                    $score += 40;
                }
            }
        }
        // rule 4: dark proportion
        $dark = 0;
        foreach ($m as $row) {
            foreach ($row as $v) {
                $dark += $v;
            }
        }
        $total = $size * $size;
        $k = (int) floor(abs($dark * 100 / $total - 50) / 5);
        $score += $k * 10;

        return $score;
    }

    /* --------------------------------------------------------------- PNG */

    private static function png(array $m): string
    {
        $size = count($m);
        $dim = ($size + 2 * self::QUIET) * self::SCALE;
        $rowBytes = intdiv($dim + 7, 8);
        $raw = '';
        for ($py = 0; $py < $dim; $py++) {
            $my = intdiv($py, self::SCALE) - self::QUIET;
            $line = str_repeat("\x00", $rowBytes);   // filter type 0 per scanline
            $bits = array_fill(0, $dim, 1);            // 1 = white
            if ($my >= 0 && $my < $size) {
                for ($px = 0; $px < $dim; $px++) {
                    $mx = intdiv($px, self::SCALE) - self::QUIET;
                    if ($mx >= 0 && $mx < $size && $m[$my][$mx] === 1) {
                        $bits[$px] = 0;
                    }
                }
            }
            $packed = '';
            for ($i = 0; $i < $dim; $i += 8) {
                $byte = 0;
                for ($k = 0; $k < 8; $k++) {
                    $byte = ($byte << 1) | ($bits[$i + $k] ?? 1);
                }
                $packed .= chr($byte);
            }
            $raw .= "\x00".$packed;
        }
        $ihdr = pack('NNCCCCC', $dim, $dim, 1, 0, 0, 0, 0);   // 1-bit grayscale

        return "\x89PNG\r\n\x1a\n"
            .self::chunk('IHDR', $ihdr)
            .self::chunk('IDAT', gzcompress($raw, 9))
            .self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data) & 0xFFFFFFFF);
    }
}
