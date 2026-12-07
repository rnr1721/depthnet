<?php

namespace App\Services\Agent\Capabilities\Vision\Drivers;

use App\Contracts\Agent\CommandInstructionBuilderInterface;
use App\Contracts\Agent\Capabilities\NativeVisionProviderInterface;
use App\Contracts\Agent\Capabilities\PresetBoundProviderInterface;
use App\Contracts\Agent\Memory\MemoryServiceInterface;
use App\Contracts\Agent\Models\PresetRegistryInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\DTO\VisionResult;
use App\Services\Agent\Capabilities\Vision\Traits\ProvidesNormalizationFields;
use App\Services\Agent\DTO\ModelRequestDTO;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * Native vision: the preset's own chat model sees images.
 *
 * Two roles, one driver:
 *
 *   pass-through — callers that can (chat upload) check VisionService::isNative()
 *                  and attach the image to the message instead of describing it.
 *                  The engines render it as an image content block.
 *
 *   describe     — describeResult() asks the preset's OWN engine to describe the
 *                  image. Every text-only consumer (documents/RAG, browser,
 *                  messenger, aged images, the capability Test button) keeps
 *                  working with no changes on their side. The Test button thereby
 *                  becomes the "can this model actually see?" check.
 *
 * The describe call uses system_prompt_override, so the persona prompt (with its
 * RAG/memory placeholders) is NOT sent — just a short describer instruction.
 * No tools attached: we want text, not tool calls.
 *
 * Dependencies are resolved lazily from the container on first describe: the
 * registry prototype is built in AiServiceProvider together with everything
 * else, and resolving PresetRegistry/engines eagerly there invites cycles.
 *
 * Config keys (preset_capability_configs.config):
 *   visible_turns  — most recent image-bearing user turns kept as real images
 *   aged_images    — placeholder | describe (what replaces older images)
 *   prompt         — default question when none is given
 *   system_prompt  — instruction for the describe call
 *   norm_*         — normalization (shared trait), applied before storing/sending
 */
class NativeVisionProvider implements NativeVisionProviderInterface, PresetBoundProviderInterface
{
    use ProvidesNormalizationFields;

    public const DRIVER = 'native';

    /**
     * Context-entry metadata key holding runtime image blocks:
     *   [['base64' => '...', 'mime' => 'image/jpeg'], ...]
     * Lives ONLY in the in-memory context array for one generation — never
     * persisted (base64 in the messages table would be a disaster).
     */
    public const RESOLVED_KEY = 'images_resolved';

    private const DEFAULT_PROMPT        = 'Describe what is shown in this picture in detail and to the point.';
    private const DEFAULT_SYSTEM_PROMPT = 'You describe images. Report only what is actually visible: objects, '
        . 'people, text, layout, colours, notable details. No speculation, no preamble.';
    private const DEFAULT_VISIBLE_TURNS = 2;
    private const MAX_VISIBLE_TURNS     = 20;

    private ?AiPreset $preset = null;

    private int    $visibleTurns;
    private string $agedMode;
    private string $defaultPrompt;
    private string $systemPrompt;

    public function __construct(
        protected LoggerInterface $logger,
        protected Container $container,
        array $config = [],
    ) {
        $turns = (int) ($config['visible_turns'] ?? self::DEFAULT_VISIBLE_TURNS);
        $this->visibleTurns = max(1, min(self::MAX_VISIBLE_TURNS, $turns));

        $aged = $config['aged_images'] ?? self::AGED_PLACEHOLDER;
        $this->agedMode = in_array($aged, [self::AGED_PLACEHOLDER, self::AGED_DESCRIBE], true)
            ? $aged
            : self::AGED_PLACEHOLDER;

        $this->defaultPrompt = trim((string) ($config['prompt'] ?? '')) ?: self::DEFAULT_PROMPT;
        $this->systemPrompt  = trim((string) ($config['system_prompt'] ?? '')) ?: self::DEFAULT_SYSTEM_PROMPT;
    }

    // ── PresetBoundProviderInterface ─────────────────────────────────────────

    public function forPreset(AiPreset $preset): static
    {
        $clone = clone $this;
        $clone->preset = $preset;

        return $clone;
    }

    // ── CapabilityProviderInterface ──────────────────────────────────────────

    public function getDriverName(): string
    {
        return self::DRIVER;
    }

    public function getDisplayName(): string
    {
        return 'Native (the preset\'s own model sees images)';
    }

    public function getConfigFields(): array
    {
        return array_merge([
            'visible_turns' => [
                'type'        => 'number',
                'label'       => 'Images stay visible for (turns)',
                'description' => 'How many of the most recent messages with images keep sending the real image. '
                    . 'Every image is re-sent on every cycle while visible (~1–2k tokens each), so keep it small. '
                    . 'Use the Test button: it checks that the selected model really accepts images.',
                'min'         => 1,
                'max'         => self::MAX_VISIBLE_TURNS,
                'required'    => false,
            ],
            'aged_images' => [
                'type'        => 'select',
                'label'       => 'Older images become',
                'description' => 'What replaces an image once it leaves the visible range.',
                'required'    => false,
                'options'     => [
                    self::AGED_PLACEHOLDER => 'A short placeholder (free)',
                    self::AGED_DESCRIBE    => 'A description by this model (one extra call per image, cached)',
                ],
            ],
            'prompt' => [
                'type'        => 'text',
                'label'       => 'Default question',
                'description' => 'Used when an image must be turned into text and no question is given '
                    . '(documents, browser, messenger, aged images).',
                'placeholder' => self::DEFAULT_PROMPT,
                'required'    => false,
            ],
            'system_prompt' => [
                'type'        => 'textarea',
                'label'       => 'Describer instruction',
                'description' => 'System prompt for those describe calls. The preset\'s own persona prompt is NOT used there.',
                'placeholder' => self::DEFAULT_SYSTEM_PROMPT,
                'required'    => false,
            ],
        ], $this->normalizationFields());
    }

    public function getDefaultConfig(): array
    {
        return array_merge([
            'visible_turns' => self::DEFAULT_VISIBLE_TURNS,
            'aged_images'   => self::AGED_PLACEHOLDER,
            'prompt'        => self::DEFAULT_PROMPT,
            'system_prompt' => self::DEFAULT_SYSTEM_PROMPT,
        ], $this->normalizationDefaults());
    }

    public function validateConfig(array $config): array
    {
        $errors = [];

        if (isset($config['visible_turns']) && $config['visible_turns'] !== '') {
            $turns = (int) $config['visible_turns'];
            if ($turns < 1 || $turns > self::MAX_VISIBLE_TURNS) {
                $errors['visible_turns'] = 'Must be between 1 and ' . self::MAX_VISIBLE_TURNS . '.';
            }
        }

        if (!empty($config['aged_images'])
            && !in_array($config['aged_images'], [self::AGED_PLACEHOLDER, self::AGED_DESCRIBE], true)) {
            $errors['aged_images'] = 'Must be placeholder or describe.';
        }

        return $errors;
    }

    // ── NativeVisionProviderInterface ────────────────────────────────────────

    public function visibleTurns(): int
    {
        return $this->visibleTurns;
    }

    public function agedImagesMode(): string
    {
        return $this->agedMode;
    }

    // ── VisionProviderInterface ──────────────────────────────────────────────

    /**
     * Describe via the preset's own engine.
     *
     * The image goes in the context entry's runtime metadata (RESOLVED_KEY); the
     * engines turn that into a provider-specific image block. If the selected
     * model cannot take images, the provider's error comes back as the reason.
     */
    public function describeResult(ImageData $image, ?string $query = null): VisionResult
    {
        if ($this->preset === null) {
            return VisionResult::fail('Native vision: no preset bound (internal: use makeForPreset()).');
        }

        $prompt = ($query !== null && trim($query) !== '') ? trim($query) : $this->defaultPrompt;

        try {
            $engine = $this->container->make(PresetRegistryInterface::class)
                ->createInstance($this->preset->getId());

            $response = $engine->generate(new ModelRequestDTO(
                $this->preset,
                $this->container->make(MemoryServiceInterface::class),
                $this->container->make(CommandInstructionBuilderInterface::class),
                $this->container->make(ShortcodeManagerServiceInterface::class),
                $this->container->make(PluginMetadataServiceInterface::class),
                [[
                    'role'         => 'user',
                    'content'      => $prompt,
                    'from_user_id' => null,
                    'metadata'     => [
                        self::RESOLVED_KEY => [[
                            'base64' => $image->getBase64(),
                            'mime'   => $image->getMimeType(),
                        ]],
                    ],
                ]],
                ['system_prompt_override' => $this->systemPrompt] // no tools: text out
            ));

            if ($response->isError()) {
                // Engines prefix errors with "error\n" — strip it for a clean reason.
                $reason = trim(preg_replace('/^error\s*/i', '', (string) $response->getResponse()));

                return VisionResult::fail('Native vision (' . $this->preset->getName() . '): '
                    . ($reason !== '' ? mb_substr($reason, 0, 400) : 'model returned an error')
                    . ' — does this model accept images?');
            }

            $text = trim(strip_tags((string) $response->getResponse()));

            if ($text === '') {
                return VisionResult::fail('Native vision: the model returned an empty description.');
            }

            return VisionResult::ok($text);

        } catch (\Throwable $e) {
            $this->logger->warning('NativeVisionProvider: describe failed — ' . $e->getMessage(), [
                'preset_id' => $this->preset->getId(),
            ]);

            return VisionResult::fail('Native vision: request failed — ' . $e->getMessage());
        }
    }
}
