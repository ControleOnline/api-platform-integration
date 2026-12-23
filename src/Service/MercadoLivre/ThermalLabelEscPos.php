<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * ESC/POS raster jobs for 80 mm thermal printers (api-platform-integration#476).
 *
 * Mirrors ui-common `grayPagesToEscPos`: every label page is trimmed of its white margin, scaled to the
 * paper width (576 dots = 72 mm at 203 dpi), binarized and sent as GS v 0 bands, followed by a feed and a
 * full cut, so each label comes out separately. Pure functions on GD images (no Ghostscript here).
 */
final class ThermalLabelEscPos
{
    public const WIDTH_80MM = 576;
    public const CUT = "\x1D\x56\x00";
    private const INIT = "\x1B\x40";
    private const BAND_HEIGHT = 128;

    /** One complete job for a single label page: init, raster, feed, cut. */
    public static function pageJob(\GdImage $page, int $widthDots = self::WIDTH_80MM, int $threshold = 140, int $feed = 3): string
    {
        return self::INIT . self::raster($page, $widthDots, $threshold) . str_repeat("\n", max(0, $feed)) . self::CUT;
    }

    /**
     * One job per label page (a long batch never goes out as a single huge request); each one ends with its cut.
     *
     * @param iterable<\GdImage> $pages
     * @return list<string>
     */
    public static function pageJobs(iterable $pages, int $widthDots = self::WIDTH_80MM, int $threshold = 140, int $feed = 3): array
    {
        $jobs = [];
        foreach ($pages as $page) {
            $jobs[] = self::pageJob($page, $widthDots, $threshold, $feed);
        }

        return $jobs;
    }

    /** Raster bands (GS v 0) of the page, already trimmed and scaled to `$widthDots`. */
    public static function raster(\GdImage $page, int $widthDots = self::WIDTH_80MM, int $threshold = 140): string
    {
        $scaled = self::scaleToWidth(self::cropToContent($page), $widthDots);
        $width = imagesx($scaled);
        $height = imagesy($scaled);
        $widthBytes = intdiv($width + 7, 8);
        $output = '';

        for ($bandStart = 0; $bandStart < $height; $bandStart += self::BAND_HEIGHT) {
            $rows = min(self::BAND_HEIGHT, $height - $bandStart);
            $bits = '';
            for ($y = $bandStart; $y < $bandStart + $rows; $y++) {
                $line = array_fill(0, $widthBytes, 0);
                for ($x = 0; $x < $width; $x++) {
                    if (self::gray($scaled, $x, $y) < $threshold) {
                        $line[$x >> 3] |= 0x80 >> ($x & 7);
                    }
                }
                $bits .= pack('C*', ...$line);
            }
            $output .= "\x1D\x76\x30\x00" . pack('v', $widthBytes) . pack('v', $rows) . $bits;
        }

        return $output;
    }

    /** Trims the white margin around the content (a blank page is kept as it is); leaves a small margin. */
    public static function cropToContent(\GdImage $image, int $margin = 8, int $threshold = 200): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (self::gray($image, $x, $y) < $threshold) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }
        if ($maxX < 0) {
            return $image;
        }

        $x0 = max(0, $minX - $margin);
        $y0 = max(0, $minY - $margin);
        $x1 = min($width - 1, $maxX + $margin);
        $y1 = min($height - 1, $maxY + $margin);
        $cropped = imagecrop($image, ['x' => $x0, 'y' => $y0, 'width' => $x1 - $x0 + 1, 'height' => $y1 - $y0 + 1]);

        return $cropped instanceof \GdImage ? $cropped : $image;
    }

    /** Area-averaged resize to the paper width, keeping the aspect ratio. */
    public static function scaleToWidth(\GdImage $image, int $widthDots): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width === $widthDots) {
            return $image;
        }

        $targetHeight = max(1, (int) round($height * $widthDots / $width));
        $scaled = imagecreatetruecolor($widthDots, $targetHeight);
        imagefill($scaled, 0, 0, imagecolorallocate($scaled, 255, 255, 255));
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $widthDots, $targetHeight, $width, $height);

        return $scaled;
    }

    private static function gray(\GdImage $image, int $x, int $y): int
    {
        $rgb = imagecolorat($image, $x, $y);
        if (!imageistruecolor($image)) {
            $c = imagecolorsforindex($image, $rgb);

            return (int) round(0.299 * $c['red'] + 0.587 * $c['green'] + 0.114 * $c['blue']);
        }

        return (int) round(0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF));
    }
}
