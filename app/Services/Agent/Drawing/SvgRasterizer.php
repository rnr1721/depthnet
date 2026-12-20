<?php

namespace App\Services\Agent\Drawing;

use App\Contracts\Agent\Drawing\SvgRasterizerInterface;
use App\Exceptions\Drawing\SvgRenderException;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use Psr\Log\LoggerInterface;

/**
 * SVG → PNG.
 *
 * Sanitizes first (SvgSanitizer), then renders with:
 *
 *   1. rsvg-convert (librsvg, the "librsvg2-bin" package) — accurate, does
 *      not run scripts, run as a separate process with a time limit;
 *   2. Imagick, when its build has an SVG coder — fallback.
 *
 * The output always fits in the requested box with its aspect kept.
 */
class SvgRasterizer implements SvgRasterizerInterface
{
    private const TIMEOUT_SECONDS = 15;

    private ?string $rsvg = null;
    private bool $rsvgChecked = false;

    public function __construct(
        protected SvgSanitizer $sanitizer,
        protected LoggerInterface $logger,
        protected ?string $rsvgBinary = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->rsvgPath() !== null || $this->imagickCanSvg();
    }

    public function rasterize(string $svg, int $maxWidth = 1024, int $maxHeight = 1024, ?string $background = 'white'): ImageData
    {
        $clean = $this->sanitizer->sanitize($svg);

        $w = max(16, min(4096, $maxWidth));
        $h = max(16, min(4096, $maxHeight));
        $bg = $background !== null && preg_match('/^(#[0-9a-f]{3,8}|[a-z]{3,20}|rgba?\([\d\s,.%]+\))$/i', $background)
            ? $background : null;

        if ($this->rsvgPath() !== null) {
            $png = $this->renderRsvg($clean, $w, $h, $bg);
        } elseif ($this->imagickCanSvg()) {
            $png = $this->renderImagick($clean, $w, $h, $bg);
        } else {
            throw new SvgRenderException('no SVG renderer is installed on the server (librsvg2-bin)');
        }

        if ($png === '' || !str_starts_with($png, "\x89PNG")) {
            throw new SvgRenderException('the SVG rendered to nothing');
        }

        return ImageData::fromBinary($png, 'image/png', 'svg');
    }

    private function renderRsvg(string $svg, int $w, int $h, ?string $bg): string
    {
        $cmd = [$this->rsvgPath(), '--format=png', "--width={$w}", "--height={$h}", '--keep-aspect-ratio'];
        if ($bg !== null) {
            $cmd[] = "--background-color={$bg}";
        }

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir());
        if (!is_resource($proc)) {
            throw new SvgRenderException('the SVG renderer could not be started');
        }

        fwrite($pipes[0], $svg);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw new SvgRenderException('rendering took too long (over ' . self::TIMEOUT_SECONDS . 's) — simplify the SVG (fewer filters/blur)');
            }
            usleep(20000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $code = isset($status['exitcode']) && $status['exitcode'] !== -1 ? $status['exitcode'] : $code;

        if ($code !== 0 || $out === '') {
            $msg = trim(preg_replace('/\s+/', ' ', $err) ?? '');
            throw new SvgRenderException('the SVG could not be rendered' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : ''));
        }

        return $out;
    }

    private function renderImagick(string $svg, int $w, int $h, ?string $bg): string
    {
        try {
            $im = new \Imagick();
            $im->setBackgroundColor(new \ImagickPixel($bg ?? 'transparent'));
            $im->readImageBlob($svg);
            $im->setImageFormat('png');
            $im->thumbnailImage($w, $h, true);
            if ($bg !== null) {
                $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            }
            $png = $im->getImageBlob();
            $im->clear();

            return $png;
        } catch (\Throwable $e) {
            throw new SvgRenderException('the SVG could not be rendered: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    private function rsvgPath(): ?string
    {
        if (!$this->rsvgChecked) {
            $this->rsvgChecked = true;
            foreach (array_filter([$this->rsvgBinary, '/usr/bin/rsvg-convert', '/usr/local/bin/rsvg-convert']) as $p) {
                if (is_file($p) && is_executable($p)) {
                    $this->rsvg = $p;
                    break;
                }
            }
        }

        return $this->rsvg;
    }

    private function imagickCanSvg(): bool
    {
        return class_exists(\Imagick::class) && !empty(\Imagick::queryFormats('SVG'));
    }
}
