<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\LabelPdfRasterizer;
use ControleOnline\Service\MercadoLivre\ThermalLabelEscPos;
use PHPUnit\Framework\TestCase;

/** ESC/POS raster + cut per label for thermal printers, api-platform-integration#476. */
class ThermalLabelEscPosTest extends TestCase
{
    /** A 10x15 style page: white with a black block inside a wide margin. */
    private function page(int $width = 800, int $height = 1200, int $blockLeft = 100): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, $blockLeft, 200, $width - 101, $height - 201, imagecolorallocate($image, 0, 0, 0));

        return $image;
    }

    /**
     * Walks a job like the printer would: init, GS v 0 bands (length from the header), feed, cut.
     *
     * @return array{bands: int, rows: int, widthBytes: int, cuts: int, tail: string}
     */
    private function parse(string $job): array
    {
        self::assertSame("\x1B\x40", substr($job, 0, 2), 'job starts with ESC @');
        $offset = 2;
        $bands = 0;
        $rows = 0;
        $widthBytes = 0;
        while (substr($job, $offset, 4) === "\x1D\x76\x30\x00") {
            $widthBytes = unpack('v', substr($job, $offset + 4, 2))[1];
            $bandRows = unpack('v', substr($job, $offset + 6, 2))[1];
            $offset += 8 + $widthBytes * $bandRows;
            $bands++;
            $rows += $bandRows;
        }
        $tail = substr($job, $offset);

        return ['bands' => $bands, 'rows' => $rows, 'widthBytes' => $widthBytes, 'cuts' => substr_count($tail, ThermalLabelEscPos::CUT), 'tail' => $tail];
    }

    public function testEveryPageBecomesItsOwnJobWithOneCutAtTheEnd(): void
    {
        $jobs = ThermalLabelEscPos::pageJobs([$this->page(), $this->page(800, 900), $this->page(700, 1200)]);

        self::assertCount(3, $jobs, 'N pages -> N jobs');
        foreach ($jobs as $job) {
            $parsed = $this->parse($job);
            self::assertSame(1, $parsed['cuts'], 'one cut per label');
            self::assertSame("\n\n\n" . ThermalLabelEscPos::CUT, $parsed['tail'], 'feed then the cut, nothing after it');
            self::assertSame(72, $parsed['widthBytes'], '576 dots = 72 bytes per row');
            self::assertGreaterThan(1, $parsed['bands'], 'tall labels are split in bands');
        }
        self::assertSame(3, array_sum(array_map(fn (string $job): int => $this->parse($job)['cuts'], $jobs)));
    }

    public function testNoPagesMeansNoJobs(): void
    {
        self::assertSame([], ThermalLabelEscPos::pageJobs([]));
    }

    public function testMarginIsTrimmedAndContentFillsThePaperWidth(): void
    {
        $page = $this->page(800, 1200, 100); // content 600x800 inside 100 px of margin
        $parsed = $this->parse(ThermalLabelEscPos::pageJob($page));
        // trimmed content (600+16 wide, 800+16 high) scaled to 576 wide -> about 763 rows
        self::assertEqualsWithDelta(763, $parsed['rows'], 3);

        $raster = ThermalLabelEscPos::raster($page);
        // row 30 of the first band: the dots are black (bit 1) inside, the margin at the left edge stays white
        $row = substr($raster, 8 + 30 * 72, 72);
        self::assertSame(0, ord($row[0]) & 0xFC, 'white margin at the left edge');
        self::assertSame("\xFF", $row[36], 'black content in the middle');
    }

    public function testBlankPageStillPrintsAndCuts(): void
    {
        $blank = imagecreatetruecolor(400, 600);
        imagefill($blank, 0, 0, imagecolorallocate($blank, 255, 255, 255));

        $parsed = $this->parse(ThermalLabelEscPos::pageJob($blank));
        self::assertSame(1, $parsed['cuts']);
        self::assertSame(864, $parsed['rows'], '400x600 scaled to 576 wide');
    }

    public function testRasterizerRendersEveryPdfPageWhenGhostscriptIsInstalled(): void
    {
        if (trim((string) shell_exec('command -v gs')) === '') {
            self::markTestSkipped('Ghostscript is not installed here.');
        }
        $stream = '0 0 0 rg 100 100 200 300 re f';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 283 425] /Contents 4 0 R >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 283 425] /Contents 4 0 R >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

        $rasterizer = new LabelPdfRasterizer();
        self::assertCount(2, $rasterizer->render($pdf));
        self::assertCount(1, $rasterizer->render($pdf, 1), 'label_pages keeps only the first page');
    }
}
