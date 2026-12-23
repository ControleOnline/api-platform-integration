<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Renders the pages of a label PDF to GD images with Ghostscript (api-platform-integration#476): the native
 * app cannot run pdf.js, so the thermal printing is rasterized on the server.
 */
class LabelPdfRasterizer
{
    /** Rendered above the 203 dpi of the printer so the trimmed content still has detail when scaled down. */
    private const RENDER_DPI = 300;
    private const TIMEOUT_SECONDS = 60;

    public function __construct(private readonly string $ghostscript = 'gs') {}

    /**
     * @param int|null $pages only the first N pages (a label followed by its simplified DANFE keeps page 1)
     * @return list<\GdImage>
     */
    public function render(string $pdf, ?int $pages = null): array
    {
        $dir = sys_get_temp_dir() . '/ml-label-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the label work directory.');
        }

        try {
            $input = $dir . '/in.pdf';
            file_put_contents($input, $pdf);

            $command = [
                $this->ghostscript, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER',
                '-sDEVICE=pnggray', '-r' . self::RENDER_DPI,
                '-dTextAlphaBits=4', '-dGraphicsAlphaBits=4',
            ];
            if ($pages !== null && $pages > 0) {
                $command[] = '-dFirstPage=1';
                $command[] = '-dLastPage=' . $pages;
            }
            $command[] = '-sOutputFile=' . $dir . '/page-%03d.png';
            $command[] = $input;

            $this->run($command);

            $files = glob($dir . '/page-*.png') ?: [];
            sort($files, SORT_STRING);
            $images = [];
            foreach ($files as $file) {
                $image = imagecreatefrompng($file);
                if ($image instanceof \GdImage) {
                    $images[] = $image;
                }
            }
            if ($images === []) {
                throw new \RuntimeException('Ghostscript produced no label page.');
            }

            return $images;
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /** @param list<string> $command */
    private function run(array $command): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Ghostscript is not available.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = time() + self::TIMEOUT_SECONDS;
        $error = '';
        while (true) {
            $status = proc_get_status($process);
            $error .= (string) stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            if (!$status['running']) {
                break;
            }
            if (time() > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new \RuntimeException('Ghostscript timed out rendering the label.');
            }
            usleep(50000);
        }
        $error .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : proc_close($process);
        if ($status['exitcode'] >= 0) {
            proc_close($process);
        }
        if ($exit !== 0) {
            throw new \RuntimeException('Ghostscript failed rendering the label: ' . trim(substr($error, 0, 200)));
        }
    }
}
