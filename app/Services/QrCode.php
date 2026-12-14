<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/**
 * Self-contained QR Code encoder (ISO/IEC 18004), no dependencies.
 *
 * Byte mode, error-correction level M, versions 1-10 auto-selected
 * (smallest version that fits). Maximum payload is 213 bytes at
 * version 10-M; e.g. a table URL such as
 * "http://localhost/order-karo/t/A3" fits comfortably.
 *
 * The input string is encoded as its raw bytes (UTF-8 text is therefore
 * encoded as UTF-8 bytes, which is what phone scanners assume; no ECI
 * segment is emitted). Reed-Solomon error correction is computed over
 * GF(256) with primitive polynomial x^8+x^4+x^3+x^2+1 (0x11D), blocks are
 * interleaved per spec, and the mask is chosen by the four standard
 * penalty rules. Format information (and version information for
 * versions >= 7) is written for the chosen mask.
 */
final class QrCode
{
    /** Error-correction codewords per block, level M, indexed by version (1-10). */
    private const ECC_PER_BLOCK_M = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];

    /** Number of error-correction blocks, level M, indexed by version (1-10). */
    private const NUM_BLOCKS_M = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];

    /** Alignment pattern centre coordinates, indexed by version (1-10). */
    private const ALIGNMENT_CENTRES = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
    ];

    /** Byte-mode capacity at version 10, level M. */
    private const MAX_BYTES = 213;

    /**
     * Encode $text and return the module matrix WITHOUT a quiet zone:
     * an array of rows (top to bottom), each row an array of bool
     * (left to right), true = dark module. The side length is
     * 17 + 4 * version for the auto-selected version (1-10).
     *
     * @return array<int, array<int, bool>>
     * @throws InvalidArgumentException if $text is longer than 213 bytes.
     */
    public static function matrix(string $text): array
    {
        $length = strlen($text);
        $version = self::selectVersion($length);

        $dataCodewords = self::buildDataCodewords($text, $version);
        $finalCodewords = self::addErrorCorrectionAndInterleave($dataCodewords, $version);

        // Final bit stream: interleaved codewords, MSB first. Any leftover
        // modules after placement are the remainder bits, which are 0.
        $bits = [];
        foreach ($finalCodewords as $codeword) {
            self::appendBits($bits, $codeword, 8);
        }

        $size = 17 + 4 * $version;
        [$modules, $isFunction] = self::blankMatrix($size);
        self::drawFunctionPatterns($modules, $isFunction, $version);
        self::placeDataBits($modules, $isFunction, $bits);

        // Try every mask, keep the one with the lowest penalty score
        // (ties go to the lowest mask number).
        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $modules;
            self::applyMask($candidate, $isFunction, $mask);
            self::drawFormatBits($candidate, $isFunction, $mask);
            $penalty = self::penaltyScore($candidate);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Encode $text as an inline SVG string: black modules on white,
     * including the standard 4-module quiet zone on every side,
     * width/height set to $size pixels.
     *
     * @throws InvalidArgumentException if $size < 1 or $text is too long.
     */
    public static function svg(string $text, int $size = 220): string
    {
        if ($size < 1) {
            throw new InvalidArgumentException('QR code size must be at least 1 pixel.');
        }
        $matrix = self::matrix($text);
        $count = count($matrix);
        $dimension = $count + 8; // 4-module quiet zone on each side.

        $path = '';
        for ($y = 0; $y < $count; $y++) {
            for ($x = 0; $x < $count; $x++) {
                if ($matrix[$y][$x]) {
                    $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }

        $label = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d"'
            . ' role="img" aria-label="%s" shape-rendering="crispEdges">'
            . '<rect width="%d" height="%d" fill="#ffffff"/>'
            . '<path d="%s" fill="#000000"/></svg>',
            $size,
            $size,
            $dimension,
            $dimension,
            $label,
            $dimension,
            $dimension,
            $path
        );
    }

    // ------------------------------------------------------------------
    // Version / capacity
    // ------------------------------------------------------------------

    private static function selectVersion(int $byteLength): int
    {
        for ($version = 1; $version <= 10; $version++) {
            // Byte-mode character-count field: 8 bits for versions 1-9,
            // 16 bits for version 10.
            $countBits = $version < 10 ? 8 : 16;
            $neededBits = 4 + $countBits + $byteLength * 8;
            if ($neededBits <= self::dataCodewordCount($version) * 8) {
                return $version;
            }
        }
        throw new InvalidArgumentException(sprintf(
            'Text is too long for a QR code (level M, versions 1-10): %d bytes given, maximum is %d bytes.',
            $byteLength,
            self::MAX_BYTES
        ));
    }

    /** Total codewords (data + ECC) that fit in the symbol. */
    private static function totalCodewords(int $version): int
    {
        return intdiv(self::rawDataModules($version), 8);
    }

    private static function dataCodewordCount(int $version): int
    {
        return self::totalCodewords($version)
            - self::ECC_PER_BLOCK_M[$version] * self::NUM_BLOCKS_M[$version];
    }

    /** Number of modules available for data bits (including remainder bits). */
    private static function rawDataModules(int $version): int
    {
        $result = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $numAlign = intdiv($version, 7) + 2;
            $result -= (25 * $numAlign - 10) * $numAlign - 55;
            if ($version >= 7) {
                $result -= 36; // Version information areas.
            }
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Data bit stream and error correction
    // ------------------------------------------------------------------

    /**
     * Build the padded data codewords (before ECC / interleaving).
     *
     * @return array<int, int> byte values 0-255
     */
    private static function buildDataCodewords(string $text, int $version): array
    {
        $capacityBits = self::dataCodewordCount($version) * 8;
        $bits = [];
        self::appendBits($bits, 0b0100, 4); // Byte mode indicator.
        self::appendBits($bits, strlen($text), $version < 10 ? 8 : 16);
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            self::appendBits($bits, ord($text[$i]), 8);
        }

        // Terminator and padding to a codeword boundary.
        $terminator = min(4, $capacityBits - count($bits));
        self::appendBits($bits, 0, $terminator);
        self::appendBits($bits, 0, (8 - count($bits) % 8) % 8);

        // Pad bytes 0xEC, 0x11 alternating until capacity is reached.
        for ($pad = 0xEC; count($bits) < $capacityBits; $pad ^= 0xEC ^ 0x11) {
            self::appendBits($bits, $pad, 8);
        }

        $codewords = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) {
                $byte = ($byte << 1) | $bits[$i + $j];
            }
            $codewords[] = $byte;
        }
        return $codewords;
    }

    /** @param array<int, int> $bits */
    private static function appendBits(array &$bits, int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    /**
     * Split data into blocks, compute each block's Reed-Solomon ECC, and
     * interleave data codewords then ECC codewords column-wise.
     *
     * @param array<int, int> $data
     * @return array<int, int>
     */
    private static function addErrorCorrectionAndInterleave(array $data, int $version): array
    {
        $numBlocks = self::NUM_BLOCKS_M[$version];
        $eccPerBlock = self::ECC_PER_BLOCK_M[$version];
        $total = self::totalCodewords($version);
        $numShortBlocks = $numBlocks - $total % $numBlocks;
        $shortBlockLength = intdiv($total, $numBlocks); // Data + ECC, short block.

        $divisor = self::reedSolomonDivisor($eccPerBlock);
        $blocks = [];
        $offset = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $dataLength = $shortBlockLength - $eccPerBlock + ($i < $numShortBlocks ? 0 : 1);
            $blockData = array_slice($data, $offset, $dataLength);
            $offset += $dataLength;
            $ecc = self::reedSolomonRemainder($blockData, $divisor);
            // Short blocks get a placeholder so interleaving skips them in
            // the last data column.
            if ($i < $numShortBlocks) {
                $blockData[] = null;
            }
            $blocks[] = array_merge($blockData, $ecc);
        }

        $result = [];
        $maxLength = max(array_map('count', $blocks));
        for ($i = 0; $i < $maxLength; $i++) {
            foreach ($blocks as $block) {
                if ($i < count($block) && $block[$i] !== null) {
                    $result[] = $block[$i];
                }
            }
        }
        return $result;
    }

    /**
     * Generator polynomial coefficients for the given ECC degree,
     * highest degree first, leading coefficient omitted.
     *
     * @return array<int, int>
     */
    private static function reedSolomonDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::galoisMultiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::galoisMultiply($root, 0x02);
        }
        return $result;
    }

    /**
     * @param array<int, int> $data
     * @param array<int, int> $divisor
     * @return array<int, int> ECC codewords, same length as $divisor.
     */
    private static function reedSolomonRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $j => $coefficient) {
                $result[$j] ^= self::galoisMultiply($coefficient, $factor);
            }
        }
        return $result;
    }

    /** Multiply two GF(256) elements modulo 0x11D. */
    private static function galoisMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ ((($z >> 7) & 1) * 0x11D);
            if ((($y >> $i) & 1) !== 0) {
                $z ^= $x;
            }
        }
        return $z;
    }

    // ------------------------------------------------------------------
    // Matrix construction
    // ------------------------------------------------------------------

    /**
     * @return array{0: array<int, array<int, bool>>, 1: array<int, array<int, bool>>}
     *         [modules, isFunction], all light / non-function.
     */
    private static function blankMatrix(int $size): array
    {
        $modules = [];
        $isFunction = [];
        for ($y = 0; $y < $size; $y++) {
            $modules[] = array_fill(0, $size, false);
            $isFunction[] = array_fill(0, $size, false);
        }
        return [$modules, $isFunction];
    }

    /**
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function setFunctionModule(array &$modules, array &$isFunction, int $x, int $y, bool $dark): void
    {
        $size = count($modules);
        if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
            $modules[$y][$x] = $dark;
            $isFunction[$y][$x] = true;
        }
    }

    /**
     * Timing, finder, alignment, format (placeholder) and version patterns.
     *
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function drawFunctionPatterns(array &$modules, array &$isFunction, int $version): void
    {
        $size = count($modules);

        // Timing patterns.
        for ($i = 0; $i < $size; $i++) {
            self::setFunctionModule($modules, $isFunction, 6, $i, $i % 2 === 0);
            self::setFunctionModule($modules, $isFunction, $i, 6, $i % 2 === 0);
        }

        // Finder patterns with separators.
        self::drawFinderPattern($modules, $isFunction, 3, 3);
        self::drawFinderPattern($modules, $isFunction, $size - 4, 3);
        self::drawFinderPattern($modules, $isFunction, 3, $size - 4);

        // Alignment patterns (skipping the three finder corners).
        $centres = self::ALIGNMENT_CENTRES[$version];
        $last = count($centres) - 1;
        foreach ($centres as $i => $cy) {
            foreach ($centres as $j => $cx) {
                if (!(($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0))) {
                    self::drawAlignmentPattern($modules, $isFunction, $cx, $cy);
                }
            }
        }

        // Reserve format information areas (real bits drawn per mask),
        // and draw version information for versions >= 7.
        self::drawFormatBits($modules, $isFunction, 0);
        self::drawVersionBits($modules, $isFunction, $version);
    }

    /**
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function drawFinderPattern(array &$modules, array &$isFunction, int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $distance = max(abs($dx), abs($dy));
                // Dark: centre 3x3 and outer ring; light: inner ring and separator.
                self::setFunctionModule($modules, $isFunction, $cx + $dx, $cy + $dy, $distance !== 2 && $distance !== 4);
            }
        }
    }

    /**
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function drawAlignmentPattern(array &$modules, array &$isFunction, int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                self::setFunctionModule(
                    $modules,
                    $isFunction,
                    $cx + $dx,
                    $cy + $dy,
                    max(abs($dx), abs($dy)) !== 1
                );
            }
        }
    }

    /**
     * Write the 15 format bits for level M (format indicator 00) and the
     * given mask, in both copies, plus the always-dark module.
     *
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function drawFormatBits(array &$modules, array &$isFunction, int $mask): void
    {
        $size = count($modules);
        $data = (0b00 << 3) | $mask; // Level M indicator is 00.
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ ((($remainder >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $remainder) ^ 0x5412;
        $bit = static fn (int $i): bool => ((($bits >> $i) & 1) !== 0);

        // First copy, around the top-left finder.
        for ($i = 0; $i <= 5; $i++) {
            self::setFunctionModule($modules, $isFunction, 8, $i, $bit($i));
        }
        self::setFunctionModule($modules, $isFunction, 8, 7, $bit(6));
        self::setFunctionModule($modules, $isFunction, 8, 8, $bit(7));
        self::setFunctionModule($modules, $isFunction, 7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            self::setFunctionModule($modules, $isFunction, 14 - $i, 8, $bit($i));
        }

        // Second copy, split along the top-right and bottom-left finders.
        for ($i = 0; $i < 8; $i++) {
            self::setFunctionModule($modules, $isFunction, $size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            self::setFunctionModule($modules, $isFunction, 8, $size - 15 + $i, $bit($i));
        }
        self::setFunctionModule($modules, $isFunction, 8, $size - 8, true); // Dark module.
    }

    /**
     * Write the 18 version-information bits (versions >= 7 only).
     *
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function drawVersionBits(array &$modules, array &$isFunction, int $version): void
    {
        if ($version < 7) {
            return;
        }
        $size = count($modules);
        $remainder = $version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ ((($remainder >> 11) & 1) * 0x1F25);
        }
        $bits = ($version << 12) | $remainder;
        for ($i = 0; $i < 18; $i++) {
            $dark = ((($bits >> $i) & 1) !== 0);
            self::setFunctionModule($modules, $isFunction, $size - 11 + $i % 3, intdiv($i, 3), $dark);
            self::setFunctionModule($modules, $isFunction, intdiv($i, 3), $size - 11 + $i % 3, $dark);
        }
    }

    /**
     * Place data bits in the standard two-column zigzag, starting at the
     * bottom-right, skipping column 6 and all function modules. Modules
     * left over after the bit stream are remainder bits and stay light.
     *
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     * @param array<int, int> $bits
     */
    private static function placeDataBits(array &$modules, array $isFunction, array $bits): void
    {
        $size = count($modules);
        $index = 0;
        $total = count($bits);
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // Skip the vertical timing column.
            }
            $upward = (($right + 1) & 2) === 0;
            for ($vertical = 0; $vertical < $size; $vertical++) {
                $y = $upward ? $size - 1 - $vertical : $vertical;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (!$isFunction[$y][$x] && $index < $total) {
                        $modules[$y][$x] = $bits[$index] === 1;
                        $index++;
                    }
                }
            }
        }
    }

    /**
     * @param array<int, array<int, bool>> $modules
     * @param array<int, array<int, bool>> $isFunction
     */
    private static function applyMask(array &$modules, array $isFunction, int $mask): void
    {
        $size = count($modules);
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($isFunction[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => false,
                };
                if ($invert) {
                    $modules[$y][$x] = !$modules[$y][$x];
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Mask penalty scoring (ISO/IEC 18004 rules 1-4)
    // ------------------------------------------------------------------

    /** @param array<int, array<int, bool>> $modules */
    private static function penaltyScore(array $modules): int
    {
        $size = count($modules);
        $result = 0;
        $runHistory = array_fill(0, 7, 0);

        // Rule 1 (runs of >= 5 same-colour modules) and rule 3
        // (finder-like patterns), evaluated per row then per column.
        for ($y = 0; $y < $size; $y++) {
            $runColor = false;
            $runLength = 0;
            $runHistory = array_fill(0, 7, 0);
            for ($x = 0; $x < $size; $x++) {
                if ($modules[$y][$x] === $runColor) {
                    $runLength++;
                    if ($runLength === 5) {
                        $result += 3;
                    } elseif ($runLength > 5) {
                        $result++;
                    }
                } else {
                    self::finderPenaltyAddHistory($runLength, $runHistory, $size);
                    if (!$runColor) {
                        $result += self::finderPenaltyCountPatterns($runHistory) * 40;
                    }
                    $runColor = $modules[$y][$x];
                    $runLength = 1;
                }
            }
            $result += self::finderPenaltyTerminateAndCount($runColor, $runLength, $runHistory, $size) * 40;
        }
        for ($x = 0; $x < $size; $x++) {
            $runColor = false;
            $runLength = 0;
            $runHistory = array_fill(0, 7, 0);
            for ($y = 0; $y < $size; $y++) {
                if ($modules[$y][$x] === $runColor) {
                    $runLength++;
                    if ($runLength === 5) {
                        $result += 3;
                    } elseif ($runLength > 5) {
                        $result++;
                    }
                } else {
                    self::finderPenaltyAddHistory($runLength, $runHistory, $size);
                    if (!$runColor) {
                        $result += self::finderPenaltyCountPatterns($runHistory) * 40;
                    }
                    $runColor = $modules[$y][$x];
                    $runLength = 1;
                }
            }
            $result += self::finderPenaltyTerminateAndCount($runColor, $runLength, $runHistory, $size) * 40;
        }

        // Rule 2: 2x2 blocks of the same colour.
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $color = $modules[$y][$x];
                if ($color === $modules[$y][$x + 1]
                    && $color === $modules[$y + 1][$x]
                    && $color === $modules[$y + 1][$x + 1]) {
                    $result += 3;
                }
            }
        }

        // Rule 4: deviation of the dark-module ratio from 50%.
        $dark = 0;
        foreach ($modules as $row) {
            foreach ($row as $module) {
                if ($module) {
                    $dark++;
                }
            }
        }
        $total = $size * $size;
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
        $result += $k * 10;

        return $result;
    }

    /** @param array<int, int> $runHistory */
    private static function finderPenaltyCountPatterns(array $runHistory): int
    {
        $n = $runHistory[1];
        $core = $n > 0
            && $runHistory[2] === $n
            && $runHistory[3] === $n * 3
            && $runHistory[4] === $n
            && $runHistory[5] === $n;
        return ($core && $runHistory[0] >= $n * 4 && $runHistory[6] >= $n ? 1 : 0)
            + ($core && $runHistory[6] >= $n * 4 && $runHistory[0] >= $n ? 1 : 0);
    }

    /** @param array<int, int> $runHistory */
    private static function finderPenaltyTerminateAndCount(bool $runColor, int $runLength, array &$runHistory, int $size): int
    {
        if ($runColor) {
            self::finderPenaltyAddHistory($runLength, $runHistory, $size);
            $runLength = 0;
        }
        $runLength += $size; // White border after the final run.
        self::finderPenaltyAddHistory($runLength, $runHistory, $size);
        return self::finderPenaltyCountPatterns($runHistory);
    }

    /** @param array<int, int> $runHistory */
    private static function finderPenaltyAddHistory(int $runLength, array &$runHistory, int $size): void
    {
        if ($runHistory[0] === 0) {
            $runLength += $size; // White border before the first run.
        }
        array_pop($runHistory);
        array_unshift($runHistory, $runLength);
    }
}
