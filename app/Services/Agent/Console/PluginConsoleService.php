<?php

namespace App\Services\Agent\Console;

use App\Contracts\Agent\CommandExecutorInterface;
use App\Contracts\Agent\CommandParserInterface;
use App\Contracts\Agent\CommandPreProcessorInterface;
use App\Contracts\Agent\Console\PluginConsoleServiceInterface;
use App\Contracts\Agent\PluginExecutionContextBuilderInterface;
use App\Contracts\Agent\PluginRegistryInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use App\Services\Agent\Plugins\DTO\CommandResult;
use App\Services\Agent\Plugins\DTO\ParsedCommand;
use Psr\Log\LoggerInterface;

/**
 * @see PluginConsoleServiceInterface
 *
 * Input is always tag syntax, whatever the preset's agent_result_mode:
 * tool_calls is only how a MODEL hands commands over. Both paths end in the
 * same ParsedCommand[] → CommandExecutor, so the console tests exactly what
 * the agent would run.
 */
class PluginConsoleService implements PluginConsoleServiceInterface
{
    /** Longer outputs are cut for the browser (the plugin still ran in full). */
    private const MAX_OUTPUT = 200_000;

    public function __construct(
        protected PluginRegistryInterface $registry,
        protected PluginExecutionContextBuilderInterface $contextBuilder,
        protected CommandPreProcessorInterface $preProcessor,
        protected CommandParserInterface $parser,
        protected CommandExecutorInterface $executor,
        protected VisionImageStore $imageStore,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function describe(AiPreset $preset): array
    {
        $this->registry->applyPreset($preset);

        $plugins = [];

        foreach ($this->registry->allRegistered() as $plugin) {
            $context = $this->contextBuilder->build($plugin, $preset);

            try {
                $description = (string) $plugin->getDescription($context->config);
            } catch (\Throwable) {
                $description = '';
            }

            try {
                $instructions = array_values(array_map('strval', (array) $plugin->getInstructions($context->config)));
            } catch (\Throwable) {
                $instructions = [];
            }

            $methods = array_map([$this, 'toKebab'], $plugin->getAvailableMethods());

            $plugins[] = [
                'name'         => $plugin->getName(),
                'description'  => $description,
                'enabled'      => $context->enabled,
                'methods'      => array_values(array_unique(array_merge(['execute'], $methods))),
                'self_closing' => array_values($plugin->getSelfClosingTags()),
                'instructions' => $instructions,
            ];
        }

        // Enabled first, then alphabetical.
        usort($plugins, fn ($a, $b) => [$b['enabled'], $a['name']] <=> [$a['enabled'], $b['name']]);

        return $plugins;
    }

    /**
     * @inheritDoc
     */
    public function run(AiPreset $preset, string $input): array
    {
        $this->registry->applyPreset($preset);

        $commands = $this->parser->parse($this->preProcessor->preProcess($input));

        if (empty($commands)) {
            return [
                'results' => [],
                'error'   => 'No commands found. Syntax: [plugin method]content[/plugin]',
            ];
        }

        return ['results' => $this->execute($preset, $commands), 'error' => null];
    }

    /**
     * @inheritDoc
     */
    public function runSingle(AiPreset $preset, string $plugin, string $method, string $content): array
    {
        $this->registry->applyPreset($preset);

        $method = strtolower(trim($method));

        $command = new ParsedCommand(
            strtolower(trim($plugin)),
            $method === '' ? 'execute' : $method,
            $content,
            0
        );

        return ['results' => $this->execute($preset, [$command]), 'error' => null];
    }

    /**
     * One executor call per command: per-command timing, and one command's
     * meta never merges into another's.
     *
     * @param ParsedCommand[] $commands
     */
    private function execute(AiPreset $preset, array $commands): array
    {
        $out = [];

        foreach ($commands as $command) {
            $started = hrtime(true);
            $exec    = $this->executor->executeCommands([$command], $preset);
            $ms      = (int) round((hrtime(true) - $started) / 1e6);

            foreach ($exec->results as $result) {
                $out[] = $this->present($preset, $result, $ms);
            }
        }

        return $out;
    }

    private function present(AiPreset $preset, CommandResult $r, int $ms): array
    {
        $meta = is_array($r->executionMeta ?? null) ? $r->executionMeta : [];

        // Native images from tools: show inline, then drop the files — in the
        // console they belong to no message, so nothing would ever clean them up.
        $images = [];
        $refs   = $meta[NativeImageIntake::META_KEY] ?? [];
        unset($meta[NativeImageIntake::META_KEY]);

        if (is_array($refs) && !empty($refs)) {
            $refs = array_values(array_filter($refs, 'is_array'));

            foreach ($refs as $ref) {
                $raw = $this->imageStore->rawFor($preset->getId(), $ref);
                if ($raw !== null) {
                    $images[] = [
                        'name' => (string) ($ref['name'] ?? 'image'),
                        'src'  => 'data:' . $raw['mime'] . ';base64,' . base64_encode($raw['bytes']),
                    ];
                }
            }

            try {
                $this->imageStore->deleteRefs($preset->getId(), $refs);
            } catch (\Throwable $e) {
                $this->logger->warning('Console: could not drop tool image files', ['error' => $e->getMessage()]);
            }
        }

        $output    = $this->scrub((string) ($r->success ? $r->result : $r->error));
        $truncated = mb_strlen($output) > self::MAX_OUTPUT;
        if ($truncated) {
            $output = mb_substr($output, 0, self::MAX_OUTPUT);
        }

        return [
            'plugin'      => $r->command->plugin,
            'method'      => $r->command->method,
            'success'     => (bool) $r->success,
            'output'      => $output,
            'truncated'   => $truncated,
            'duration_ms' => $ms,
            'meta'        => $this->scrubMeta($meta),
            'images'      => $images,
        ];
    }

    /** Tool output may contain binary (cat of a session file…) — keep JSON valid. */
    private function scrub(string $value): string
    {
        return mb_scrub($value, 'UTF-8');
    }

    private function scrubMeta(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->scrub($value);
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->scrubMeta($v), $value);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return '(' . get_debug_type($value) . ')';
    }

    /** lspStart → lsp-start: how the method is written in a command tag. */
    private function toKebab(string $method): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $method));
    }
}
