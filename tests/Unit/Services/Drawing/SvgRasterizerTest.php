<?php

namespace Tests\Unit\Services\Drawing;

use App\Exceptions\Drawing\SvgRenderException;
use App\Services\Agent\Drawing\SvgRasterizer;
use App\Services\Agent\Drawing\SvgSanitizer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * SVG written by an agent is untrusted: the sanitizer must strip everything
 * that could make a renderer read files, reach the network or run code,
 * and keep everything needed to draw.
 */
class SvgRasterizerTest extends TestCase
{
    private SvgSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new SvgSanitizer();
    }

    public function test_keeps_drawing_elements_and_local_references(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">'
            . '<defs><linearGradient id="g"><stop offset="0" stop-color="red"/></linearGradient></defs>'
            . '<circle cx="50" cy="50" r="40" fill="url(#g)" style="stroke: url(#g); stroke-width: 2"/>'
            . '<use href="#g"/><text x="10" y="90">Ada</text></svg>';

        $out = $this->sanitizer->sanitize($svg);

        $this->assertStringContainsString('<circle', $out);
        $this->assertStringContainsString('fill="url(#g)"', $out);
        $this->assertStringContainsString('stroke: url(#g)', $out);
        $this->assertStringContainsString('href="#g"', $out);
        $this->assertStringContainsString('>Ada</text>', $out);
    }

    public function test_refuses_entities_and_doctype(): void
    {
        $this->expectException(SvgRenderException::class);
        $this->sanitizer->sanitize('<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
            . '<svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>');
    }

    public function test_strips_scripts_handlers_and_foreign_content(): void
    {
        $out = $this->sanitizer->sanitize('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)">'
            . '<script>alert(1)</script>'
            . '<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">hi</div></foreignObject>'
            . '<rect width="10" height="10" onclick="x()"/></svg>');

        $this->assertStringNotContainsString('script', $out);
        $this->assertStringNotContainsString('onload', $out);
        $this->assertStringNotContainsString('onclick', $out);
        $this->assertStringNotContainsString('foreignObject', $out);
        $this->assertStringContainsString('<rect', $out);
    }

    public function test_strips_external_references_everywhere(): void
    {
        $out = $this->sanitizer->sanitize('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<style>@import url(http://evil/x.css); rect { fill: url(file:///etc/passwd); }</style>'
            . '<image href="file:///etc/passwd" width="10" height="10"/>'
            . '<image xlink:href="http://169.254.169.254/latest" width="10" height="10"/>'
            . '<image href="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=" width="10" height="10"/>'
            . '<use href="other.svg#x"/>'
            . '<rect fill="url(http://evil/p)" width="5" height="5"/>'
            . '<filter id="f"><feImage href="http://evil/i.png"/></filter></svg>');

        $this->assertStringNotContainsString('evil', $out);
        $this->assertStringNotContainsString('file://', $out);
        $this->assertStringNotContainsString('169.254', $out);
        $this->assertStringNotContainsString('svg+xml', $out);
        $this->assertStringNotContainsString('other.svg', $out);
        $this->assertStringNotContainsString('@import', $out);
    }

    public function test_keeps_raster_data_uri_images(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $out = $this->sanitizer->sanitize('<svg xmlns="http://www.w3.org/2000/svg"><image href="' . $png . '" width="1" height="1"/></svg>');

        $this->assertStringContainsString('data:image/png;base64', $out);
    }

    public function test_unwraps_markdown_fences_and_refuses_non_svg(): void
    {
        $out = $this->sanitizer->sanitize("```svg\n<svg xmlns=\"http://www.w3.org/2000/svg\"><rect width=\"1\" height=\"1\"/></svg>\n```");
        $this->assertStringContainsString('<rect', $out);

        $this->expectException(SvgRenderException::class);
        $this->sanitizer->sanitize('<html><body>not svg</body></html>');
    }

    public function test_renders_png_that_fits_the_box(): void
    {
        $r = new SvgRasterizer($this->sanitizer, new NullLogger());
        if (!$r->isAvailable()) {
            $this->markTestSkipped('No SVG renderer (rsvg-convert / Imagick SVG) installed.');
        }

        $image = $r->rasterize('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100">'
            . '<rect width="200" height="100" fill="#e8178a"/></svg>', 512, 512);

        $this->assertSame('image/png', $image->getMimeType());
        $size = getimagesizefromstring(base64_decode($image->getBase64()));
        $this->assertSame([512, 256], [$size[0], $size[1]]);
    }

    public function test_reports_broken_svg_readably(): void
    {
        $this->expectException(SvgRenderException::class);
        $this->expectExceptionMessageMatches('/could not be parsed/');
        $this->sanitizer->sanitize('<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>');
    }
}
