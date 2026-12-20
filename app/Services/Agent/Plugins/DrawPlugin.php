<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\Capabilities\DrawServiceInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Contracts\Agent\CommandPluginInterface;
use App\Contracts\Agent\Drawing\DrawingStoreInterface;
use App\Contracts\Agent\Drawing\SvgRasterizerInterface;
use App\Exceptions\Drawing\SvgRenderException;
use App\Models\AgentDrawing;
use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;
use Psr\Log\LoggerInterface;

/**
 * DrawPlugin — the agent makes pictures and sees what came out.
 *
 * Two ways to draw:
 *   - generate: a prompt to the preset's Draw capability (an image model);
 *   - svg:      the agent writes SVG itself; the server renders it
 *               (SvgRasterizerInterface) — no model, no account, and the
 *               picture is the agent's own work line by line.
 *
 * Every picture is kept in the agent's gallery under a number (show,
 * source, list), and goes back to the agent through its vision: natively
 * as an image with the next input, or as a description. Without vision the
 * agent is told plainly that it cannot see the result.
 *
 * Meant for subjective and instrumental agents alike. For charts and exact
 * diagrams code (a plotting library in the sandbox) is better than an
 * image model — the skill says so.
 *
 * The bundled "drawing" skill declares this tool, so with lazy skills it
 * stays hidden until the skill is loaded.
 */
class DrawPlugin implements CommandPluginInterface
{
    use PluginMethodTrait;
    use PluginConfigTrait;
    use PluginExecutionMetaTrait;

    /** What a describe-mode vision model is told about the agent's own picture. */
    private const SEE_QUERY = 'This picture was just made by an AI agent who wants to see how it came out. '
        . 'Describe faithfully what is actually visible — subject, composition, colours, style, any text — '
        . 'and point out what looks broken, missing or odd. Be concise.';

    public function __construct(
        protected LoggerInterface $logger,
        protected DrawServiceInterface $draw,
        protected SvgRasterizerInterface $svg,
        protected DrawingStoreInterface $drawings,
        protected VisionServiceInterface $vision,
        protected NativeImageIntake $nativeImages,
    ) {
    }

    // ── Identity ─────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return 'draw';
    }

    public function getDescription(array $config = []): string
    {
        return 'Make pictures — with an image model or by writing SVG — and see the result. '
            . 'Every picture is kept under a number.';
    }

    public function getInstructions(array $config = []): array
    {
        $lines = [];
        if ($config['allow_generate'] ?? true) {
            $lines[] = 'Generate a picture: [draw generate]a fox in a snowy forest, watercolor | portrait[/draw]   (size: square, portrait, landscape or WxH)';
        }
        if ($config['allow_svg'] ?? true) {
            $lines[] = 'Draw with SVG:      [draw svg]<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">…</svg>[/draw]';
        }

        return array_merge($lines, [
            'Look again:         [draw show]17[/draw]',
            'Source / prompt:    [draw source]17[/draw]',
            'Your pictures:      [draw list][/draw]',
            'You see each picture after making it (through your vision, if you have it).',
        ]);
    }

    public function getToolSchema(array $config = []): array
    {
        $methods = [];
        if ($config['allow_generate'] ?? true) {
            $methods[] = 'generate';
        }
        if ($config['allow_svg'] ?? true) {
            $methods[] = 'svg';
        }
        array_push($methods, 'show', 'source', 'list');

        return [
            'name'        => 'draw',
            'description' => 'Make a picture and see how it came out. generate: describe the picture to an image model. '
                . 'svg: write the picture yourself as SVG markup, rendered on the server. '
                . 'Each picture gets a number; show looks at it again, source returns its SVG or prompt, list shows your pictures.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method'  => [
                        'type'        => 'string',
                        'enum'        => $methods,
                        'description' => 'What to do',
                    ],
                    'content' => [
                        'type'        => 'string',
                        'description' => 'generate: "what to draw" or "what to draw | size" (square, portrait, landscape, WxH). '
                            . 'svg: complete SVG markup with an <svg> root and a viewBox; no scripts or external links. '
                            . 'show/source: the picture number. list: empty.',
                    ],
                ],
                'required'   => ['method'],
            ],
        ];
    }

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    public function getMergeSeparator(): ?string
    {
        return null;
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function getSelfClosingTags(): array
    {
        return ['list'];
    }

    public function registerShortcodes(PluginExecutionContext $context): void
    {
    }

    // ── Config ───────────────────────────────────────────────────────────────

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Draw',
                'description' => 'Pictures the agent makes, kept in its gallery. Generating needs the Draw capability; '
                    . 'seeing the result needs Vision.',
                'required'    => false,
            ],
            'allow_generate' => [
                'type'        => 'checkbox',
                'label'       => 'Generate with an image model',
                'description' => 'Uses the preset\'s Draw capability (each picture is a paid generation).',
                'value'       => true,
                'required'    => false,
            ],
            'allow_svg' => [
                'type'        => 'checkbox',
                'label'       => 'Draw with SVG',
                'description' => 'The agent writes SVG; the server renders it. Free, no model involved.',
                'value'       => true,
                'required'    => false,
            ],
            'svg_size' => [
                'type'        => 'number',
                'label'       => 'SVG render size (px)',
                'description' => 'SVG pictures are rendered to fit this square, aspect kept.',
                'min'         => 256,
                'max'         => 2048,
                'value'       => 1024,
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return [
            'enabled'        => false,
            'allow_generate' => true,
            'allow_svg'      => true,
            'svg_size'       => 1024,
        ];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        if (empty($config['allow_generate'] ?? true) && empty($config['allow_svg'] ?? true)) {
            $errors['allow_svg'] = 'Leave at least one way to draw on.';
        }

        return $errors;
    }

    // ── Commands ─────────────────────────────────────────────────────────────

    /**
     * Bare [draw]…[/draw]: SVG markup is drawn as SVG, anything else generated.
     */
    public function execute(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Draw is disabled.';
        }
        $content = trim($content);
        if ($content === '') {
            return 'Error: what should I draw? Use generate (a description) or svg (SVG markup).';
        }

        return str_contains($content, '<svg') ? $this->svg($content, $context) : $this->generate($content, $context);
    }

    /**
     * "what to draw" or "what to draw | portrait".
     */
    public function generate(string $content, PluginExecutionContext $context): string
    {
        if (!$context->get('allow_generate', true)) {
            return 'Error: generating with an image model is off for this preset. Draw with SVG instead.';
        }

        [$prompt, $size] = $this->splitSize(trim($content));
        if ($prompt === '') {
            return 'Error: describe what to draw.';
        }

        $preset = $context->preset;
        if (!$this->draw->isAvailable($preset)) {
            return 'Error: no image model is set up for you (Draw capability).'
                . ($context->get('allow_svg', true) ? ' You can still draw with SVG.' : '');
        }

        [$w, $h] = DrawRequest::parseSize($size);
        $result = $this->draw->draw(new DrawRequest($prompt, $w, $h), $preset);
        if (!$result->success || $result->image === null) {
            return 'Error: ' . ($result->error ?? 'the picture could not be made.');
        }

        $model = (string) ($result->meta['model'] ?? '');
        $driver = (string) ($this->draw->describeProvider($preset) ?? 'model');
        $source = 'generated' . ($model !== '' ? ':' . $model : '');

        return $this->keepAndShow($result->image, ['source' => $source, 'prompt' => $prompt], $context,
            "Generated with {$driver}");
    }

    /**
     * SVG markup → rendered picture.
     */
    public function svg(string $content, PluginExecutionContext $context): string
    {
        if (!$context->get('allow_svg', true)) {
            return 'Error: drawing with SVG is off for this preset.';
        }

        $size = max(256, min(2048, (int) $context->get('svg_size', 1024)));

        try {
            $image = $this->svg->rasterize($content, $size, $size);
        } catch (SvgRenderException $e) {
            return 'Error: ' . $e->getMessage() . '.';
        }

        return $this->keepAndShow($image, ['source' => 'svg', 'svg' => $this->trimSource($content)], $context, 'Drawn from your SVG');
    }

    public function show(string $content, PluginExecutionContext $context): string
    {
        $drawing = $this->findDrawing($content, $context);
        if (is_string($drawing)) {
            return $drawing;
        }

        $image = $this->drawings->image($drawing);
        if ($image === null) {
            return "Error: the file of picture #{$drawing->id} is gone.";
        }

        return "Picture #{$drawing->id} (" . $this->describeSource($drawing) . ').' . "\n" . $this->see($image, $drawing, $context);
    }

    public function source(string $content, PluginExecutionContext $context): string
    {
        $drawing = $this->findDrawing($content, $context);
        if (is_string($drawing)) {
            return $drawing;
        }

        if ($drawing->isSvg() && $drawing->svg !== null) {
            return "SVG of picture #{$drawing->id}:\n```svg\n{$drawing->svg}\n```";
        }

        return "Picture #{$drawing->id} was generated (" . $this->describeSource($drawing) . ') from the prompt:' . "\n"
            . ($drawing->prompt ?? '(no prompt kept)');
    }

    public function list(string $content, PluginExecutionContext $context): string
    {
        $presetId = $context->preset->getId();
        $items = $this->drawings->recent($presetId, 20);
        if (empty($items)) {
            return 'You have not made any pictures yet.';
        }

        $total = $this->drawings->count($presetId);
        $lines = ['Your pictures' . ($total > count($items) ? ' (latest ' . count($items) . " of {$total})" : '') . ':'];
        foreach ($items as $d) {
            $what = $d->isSvg() ? 'svg' : $this->describeSource($d);
            $about = $d->prompt ? ' — ' . mb_strimwidth($d->prompt, 0, 70, '…') : '';
            $lines[] = "  #{$d->id}  {$what}  {$d->created_at?->format('Y-m-d H:i')}{$about}";
        }

        return implode("\n", $lines);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Keep the picture in the gallery, then let the agent see it.
     */
    private function keepAndShow(ImageData $image, array $meta, PluginExecutionContext $context, string $how): string
    {
        try {
            $drawing = $this->drawings->save($context->preset->getId(), $image, $meta);
        } catch (\Throwable $e) {
            $this->logger->warning('DrawPlugin: could not keep a picture: ' . $e->getMessage());
            return 'Error: the picture was made but could not be saved.';
        }

        $size = $drawing->width && $drawing->height ? " {$drawing->width}×{$drawing->height}" : '';

        return "🎨 {$how} — picture #{$drawing->id}{$size}.\n" . $this->see($image, $drawing, $context);
    }

    /**
     * Native vision: the picture goes to the model with its next input, with a
     * short description for when it ages out of view. Otherwise described.
     */
    private function see(ImageData $image, AgentDrawing $drawing, PluginExecutionContext $context): string
    {
        $preset = $context->preset;

        if (!$this->vision->isAvailable($preset)) {
            return 'You cannot see it: no vision is set up for you. It is kept as #' . $drawing->id . '.';
        }

        try {
            $ref = $this->nativeImages->capture($image, "drawing-{$drawing->id}.png", $preset);
            if ($ref !== null) {
                $ref['description'] = "Your picture #{$drawing->id} (" . $this->describeSource($drawing) . ')'
                    . ($drawing->prompt ? ': ' . mb_strimwidth($drawing->prompt, 0, 120, '…') : '');
                $this->setPluginExecutionMeta(NativeImageIntake::META_KEY, [$ref]);

                return "👁 It is attached to your next input as \"{$ref['name']}\".";
            }

            $result = $this->vision->describeResult($image, self::SEE_QUERY, $preset);

            return $result->success
                ? '👁 What it shows: ' . $result->text
                : '👁 Vision error: ' . ($result->error ?? 'unknown error');
        } catch (\Throwable $e) {
            $this->logger->warning('DrawPlugin: vision failed: ' . $e->getMessage());
            return '👁 Vision: the picture could not be looked at.';
        }
    }

    /**
     * "prompt | portrait" → ["prompt", "portrait"]. A trailing part that is
     * not a size stays in the prompt (prompts may contain "|").
     *
     * @return array{0: string, 1: ?string}
     */
    private function splitSize(string $content): array
    {
        if (preg_match('/^(.*)\|\s*(square|portrait|landscape|\d{2,4}\s*[x×*]\s*\d{2,4})\s*$/isu', $content, $m)) {
            return [trim($m[1]), strtolower(trim($m[2]))];
        }

        return [$content, null];
    }

    private function findDrawing(string $content, PluginExecutionContext $context): AgentDrawing|string
    {
        $id = (int) ltrim(trim($content), '#');
        if ($id <= 0) {
            return 'Error: give the picture number, e.g. 17 (list shows them).';
        }

        return $this->drawings->find($context->preset->getId(), $id)
            ?? "Error: you have no picture #{$id}.";
    }

    private function describeSource(AgentDrawing $d): string
    {
        if ($d->isSvg()) {
            return 'drawn in SVG';
        }
        $model = str_starts_with($d->source, 'generated:') ? substr($d->source, 10) : '';

        return 'generated' . ($model !== '' ? " with {$model}" : '');
    }

    /** The SVG as given, without a markdown fence, capped. */
    private function trimSource(string $svg): string
    {
        $svg = trim((string) preg_replace('/^```(?:svg|xml)?\s*|\s*```$/i', '', trim($svg)));

        return mb_substr($svg, 0, SvgRasterizerInterface::MAX_SOURCE_BYTES);
    }
}
