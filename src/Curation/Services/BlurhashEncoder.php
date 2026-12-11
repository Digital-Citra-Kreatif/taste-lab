<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use GdImage;

/**
 * Pure-PHP GD BlurHash encoder (4x3 DCT components) for capture placeholders (SPEC §6.4).
 */
final class BlurhashEncoder
{
    private const string ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~';

    public static function encode(GdImage $source, int $componentsX = 4, int $componentsY = 3): string
    {
        $componentsX = max(1, min(9, $componentsX));
        $componentsY = max(1, min(9, $componentsY));

        $sampleW = 32;
        $sampleH = 20;
        $srcW = max(1, imagesx($source));
        $srcH = max(1, imagesy($source));

        $thumb = imagecreatetruecolor($sampleW, $sampleH);
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $sampleW, $sampleH, $srcW, $srcH);

        $pixels = [];
        for ($y = 0; $y < $sampleH; $y++) {
            for ($x = 0; $x < $sampleW; $x++) {
                $rgb = imagecolorat($thumb, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $pixels[$y][$x] = [
                    self::srgbToLinear($r),
                    self::srgbToLinear($g),
                    self::srgbToLinear($b),
                ];
            }
        }
        imagedestroy($thumb);

        $factors = [];
        for ($j = 0; $j < $componentsY; $j++) {
            for ($i = 0; $i < $componentsX; $i++) {
                $norm = ($i === 0 && $j === 0) ? 1.0 : 2.0;
                $rSum = 0.0;
                $gSum = 0.0;
                $bSum = 0.0;

                for ($y = 0; $y < $sampleH; $y++) {
                    $cosY = cos(M_PI * $j * $y / $sampleH);
                    for ($x = 0; $x < $sampleW; $x++) {
                        $basis = $norm * cos(M_PI * $i * $x / $sampleW) * $cosY;
                        $rSum += $basis * $pixels[$y][$x][0];
                        $gSum += $basis * $pixels[$y][$x][1];
                        $bSum += $basis * $pixels[$y][$x][2];
                    }
                }

                $scale = 1.0 / ($sampleW * $sampleH);
                $factors[] = [$rSum * $scale, $gSum * $scale, $bSum * $scale];
            }
        }

        $dc = $factors[0];
        $ac = array_slice($factors, 1);

        $hash = self::encode83(($componentsX - 1) + ($componentsY - 1) * 9, 1);

        $maxAc = 0.0;
        foreach ($ac as $factor) {
            $maxAc = max($maxAc, abs($factor[0]), abs($factor[1]), abs($factor[2]));
        }

        if ($ac === []) {
            $quantMaxAc = 0;
            $realMaxAc = 1.0;
        } else {
            $quantMaxAc = max(0, min(82, (int) floor($maxAc * 166.0 - 0.5)));
            $realMaxAc = ($quantMaxAc + 1) / 166.0;
        }

        $hash .= self::encode83($quantMaxAc, 1);
        $hash .= self::encode83(self::encodeDc($dc), 4);

        foreach ($ac as $factor) {
            $hash .= self::encode83(self::encodeAc($factor, $realMaxAc), 2);
        }

        return $hash;
    }

    /**
     * @param  array{float, float, float}  $dc
     */
    private static function encodeDc(array $dc): int
    {
        $r = self::linearToSrgb($dc[0]);
        $g = self::linearToSrgb($dc[1]);
        $b = self::linearToSrgb($dc[2]);

        return ($r << 16) + ($g << 8) + $b;
    }

    /**
     * @param  array{float, float, float}  $ac
     */
    private static function encodeAc(array $ac, float $maxVal): int
    {
        $quant = static fn (float $v): int => max(
            0,
            min(18, (int) floor(self::signPow($v / $maxVal, 0.5) * 9.0 + 9.5)),
        );

        return $quant($ac[0]) * 19 * 19 + $quant($ac[1]) * 19 + $quant($ac[2]);
    }

    private static function srgbToLinear(int $value): float
    {
        $v = $value / 255.0;

        return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }

    private static function linearToSrgb(float $value): int
    {
        $v = max(0.0, min(1.0, $value));

        $srgb = $v <= 0.0031308
            ? $v * 12.92
            : 1.055 * ($v ** (1.0 / 2.4)) - 0.055;

        return max(0, min(255, (int) round($srgb * 255.0)));
    }

    private static function signPow(float $val, float $exp): float
    {
        return ($val < 0 ? -1.0 : 1.0) * (abs($val) ** $exp);
    }

    private static function encode83(int $value, int $length): string
    {
        $result = '';
        $value = max(0, $value);

        for ($i = 1; $i <= $length; $i++) {
            $digit = (int) floor($value / (83 ** ($length - $i))) % 83;
            $result .= self::ALPHABET[$digit];
        }

        return $result;
    }
}
