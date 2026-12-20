<?php

namespace App\Services\Agent\Drawing;

use App\Exceptions\Drawing\SvgRenderException;

/**
 * Makes untrusted SVG safe to render.
 *
 * Allowlist, not blocklist: only drawing elements and presentation
 * attributes survive. What a renderer could otherwise be tricked into:
 *
 *   - reading files or reaching the network: href/xlink:href, url(…) in
 *     attributes and CSS, @import, <image>, <feImage>, <use> pointing outside
 *     the document — only "#local" references stay; <image> keeps raster
 *     data: URIs (png/jpeg/gif/webp), never data:image/svg+xml;
 *   - XML entities and DTDs (XXE, "billion laughs") — refused outright;
 *   - scripts, event handlers, <foreignObject> (HTML inside SVG) — removed;
 *   - endless work — capped source size and element count.
 */
class SvgSanitizer
{
    public const SVG_NS   = 'http://www.w3.org/2000/svg';
    public const XLINK_NS = 'http://www.w3.org/1999/xlink';

    private const MAX_ELEMENTS = 20000;

    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata', 'style', 'switch',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath',
        'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask', 'marker',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
        'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood',
        'fefunca', 'fefuncb', 'fefuncg', 'fefuncr', 'fegaussianblur', 'femerge', 'femergenode',
        'femorphology', 'feoffset', 'fepointlight', 'fespecularlighting', 'fespotlight', 'fetile',
        'feturbulence', 'image',
    ];

    /** Raster data: URIs an <image> may carry. */
    private const DATA_IMAGE = '#^data:image/(png|jpeg|jpg|gif|webp);base64,[a-z0-9+/=\s]+$#i';

    public function sanitize(string $svg): string
    {
        if (strlen($svg) > \App\Contracts\Agent\Drawing\SvgRasterizerInterface::MAX_SOURCE_BYTES) {
            throw new SvgRenderException('the SVG is too large (max '
                . (int) (\App\Contracts\Agent\Drawing\SvgRasterizerInterface::MAX_SOURCE_BYTES / 1024) . ' KB)');
        }

        $svg = trim($svg);
        // Agents often wrap code in a markdown fence.
        $svg = (string) preg_replace('/^```(?:svg|xml)?\s*|\s*```$/i', '', $svg);

        if (!str_contains($svg, '<svg')) {
            throw new SvgRenderException('this is not SVG — it must contain an <svg> element');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg)) {
            throw new SvgRenderException('DOCTYPE and entities are not allowed in SVG here');
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT / LIBXML_DTDLOAD: entities are never expanded, nothing is fetched.
            $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
            $errors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (!$ok || !$doc->documentElement) {
            $first = isset($errors[0]) ? trim($errors[0]->message) . ' (line ' . $errors[0]->line . ')' : 'not well-formed XML';
            throw new SvgRenderException('the SVG could not be parsed: ' . $first);
        }

        $root = $doc->documentElement;
        if (strtolower($root->localName) !== 'svg') {
            throw new SvgRenderException('the root element must be <svg>');
        }

        $count = 0;
        $this->clean($root, $count);

        if (!$root->hasAttribute('xmlns')) {
            $root->setAttribute('xmlns', self::SVG_NS);
        }

        return (string) $doc->saveXML($root);
    }

    private function clean(\DOMElement $el, int &$count): void
    {
        if (++$count > self::MAX_ELEMENTS) {
            throw new SvgRenderException('the SVG has too many elements (max ' . self::MAX_ELEMENTS . ')');
        }

        // Attributes
        foreach (iterator_to_array($el->attributes ?? []) as $attr) {
            /** @var \DOMAttr $attr */
            $name  = strtolower($attr->localName ?? $attr->name);
            $full  = strtolower($attr->nodeName);
            $value = (string) $attr->value;

            $drop = str_starts_with($name, 'on')                         // event handlers
                || $full === 'xml:base'
                || ($name === 'href' && !$this->allowedHref($el, $value))
                || ($name === 'style' && ($value = $this->cleanCss($value)) === null)
                || (!in_array($name, ['href', 'style'], true) && $this->hasExternalUrl($value));

            if ($drop) {
                $el->removeAttributeNode($attr);
            } elseif ($name === 'style') {
                $attr->value = $value;
            }
        }

        // Children
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                $local = strtolower($child->localName);
                $ns = $child->namespaceURI;
                if (($ns !== null && $ns !== self::SVG_NS) || !in_array($local, self::ELEMENTS, true)) {
                    $el->removeChild($child);           // script, foreignObject, HTML, unknown
                    continue;
                }
                if ($local === 'style') {
                    $css = $this->cleanCss($child->textContent);
                    if ($css === null) {
                        $el->removeChild($child);
                        continue;
                    }
                    while ($child->firstChild) {
                        $child->removeChild($child->firstChild);
                    }
                    $child->appendChild($child->ownerDocument->createTextNode($css));
                    continue;
                }
                $this->clean($child, $count);
            } elseif ($child instanceof \DOMProcessingInstruction || $child instanceof \DOMComment) {
                $el->removeChild($child);
            }
        }
    }

    /**
     * Only references inside the document — and raster data: URIs on <image>.
     */
    private function allowedHref(\DOMElement $el, string $value): bool
    {
        $v = trim($value);
        if (preg_match('/^#[\w.:-]+$/u', $v)) {
            return true;
        }

        return strtolower($el->localName) === 'image' && preg_match(self::DATA_IMAGE, $v) === 1;
    }

    /** url(…) that isn't url(#local). */
    private function hasExternalUrl(string $value): bool
    {
        if (!preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is', $value, $m)) {
            return false;
        }
        foreach ($m[2] as $target) {
            if (!preg_match('/^#[\w.:-]+$/u', trim($target))) {
                return true;
            }
        }

        return false;
    }

    /**
     * CSS without @import and without external url(…). Null when nothing
     * safe remains.
     */
    private function cleanCss(string $css): ?string
    {
        $css = (string) preg_replace('/@import[^;]*;?/i', '', $css);
        $css = (string) preg_replace('/expression\s*\(|javascript:|behavior\s*:/i', '', $css);
        $css = (string) preg_replace_callback(
            '/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is',
            fn ($m) => preg_match('/^#[\w.:-]+$/u', trim($m[2])) ? $m[0] : 'none',
            $css
        );

        return trim($css) === '' ? null : $css;
    }
}
