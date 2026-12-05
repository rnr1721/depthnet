<?php

namespace App\Contracts\Agent\Console;

use App\Models\AiPreset;

/**
 * Admin console: run plugin commands by hand, as a preset, without a model.
 *
 * Goes through the same CommandExecutor as the agent (same enabled checks,
 * cross-preset rules, error handling), but:
 *   - nothing is written to the chat history or the command-result pool;
 *   - execution meta (handoff, speak, turn, skill load…) is returned for
 *     inspection, never applied;
 *   - native images returned by tools are shown inline and their files dropped
 *     (no message references them).
 */
interface PluginConsoleServiceInterface
{
    /**
     * Plugins of the preset for the console sidebar / autocomplete.
     *
     * @return array<int, array{name: string, description: string, enabled: bool,
     *               methods: string[], self_closing: string[], instructions: string[]}>
     */
    public function describe(AiPreset $preset): array;

    /**
     * Run tag-syntax input: "[plugin method]content[/plugin]" (several allowed).
     *
     * @return array{results: array, error: ?string}
     */
    public function run(AiPreset $preset, string $input): array;

    /**
     * Run one command given as fields — no tag parsing, so the content may
     * contain anything (including "[/plugin]").
     *
     * @return array{results: array, error: ?string}
     */
    public function runSingle(AiPreset $preset, string $plugin, string $method, string $content): array;
}
