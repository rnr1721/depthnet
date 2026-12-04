<?php

namespace App\Services\Agent;

use App\Contracts\Agent\CommandExecutorInterface;
use App\Contracts\Agent\PluginExecutionContextBuilderInterface;
use App\Contracts\Agent\PluginRegistryInterface;
use App\Exceptions\PluginUserException;
use App\Models\AiPreset;
use App\Services\Agent\Plugins\DTO\CommandExecutionResult;
use App\Services\Agent\Plugins\DTO\CommandResult;
use App\Services\Agent\Plugins\DTO\ParsedCommand;
use App\Services\Agent\Status\TracksAgentStatus;
use Psr\Log\LoggerInterface;

class CommandExecutor implements CommandExecutorInterface
{
    use TracksAgentStatus;

    public function __construct(
        protected PluginRegistryInterface $pluginRegistry,
        protected PluginExecutionContextBuilderInterface $contextBuilder,
        protected LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function executeCommands(array $commands, AiPreset $preset, ?AiPreset $mainPreset = null): CommandExecutionResult
    {
        $results = [];
        $hasErrors = false;
        $pluginExecutionMeta = [];
        $containedLongContextPlugin = false;

        $mainPresetCommands = [];
        if ($mainPreset) {
            $mainPresetCommands = explode(',', $mainPreset->getVoiceMpCommands()) ?? [];
        }

        foreach ($commands as $command) {
            $runAs  = ($mainPreset && in_array($command->plugin, $mainPresetCommands)) ? $mainPreset : $preset;
            $label  = $command->method === 'execute' ? $command->plugin : "{$command->plugin} {$command->method}";
            $result = $this->trackStatus('tool', $label, fn () => $this->executeCommand($command, $runAs));
            $results[] = $result;
            $pluginExecutionMeta = $this->mergeExecutionMetaStrings($pluginExecutionMeta, $result->executionMeta);

            // ── NEW: observe whether any executed plugin needs procedural continuity.
            // Read-only signal for the work-mode detector. Resolved by plugin name —
            // needsLongContext() is a static class property, independent of preset,
            // so cross-preset execution doesn't change it.
            if (!$containedLongContextPlugin && $result->success) {
                $plugin = $this->pluginRegistry->get($command->plugin);
                if ($plugin && $plugin->needsLongContext()) {
                    $containedLongContextPlugin = true;
                }
            }

            if (!$result->success) {
                $hasErrors = true;
            }
        }

        $formattedMessage = $this->formatMessage($results);

        return new CommandExecutionResult(
            $results,
            $formattedMessage,
            $hasErrors,
            $pluginExecutionMeta,
            $containedLongContextPlugin,
        );
    }

    /**
     * Execute single command with proper plugin configuration
     *
     * @inheritDoc
     */
    protected function executeCommand(ParsedCommand $command, AiPreset $preset): CommandResult
    {
        try {
            // Check if plugin exists in registry
            if (!$this->pluginRegistry->has($command->plugin)) {
                return new CommandResult(
                    $command,
                    '',
                    false,
                    "Unknown plugin: {$command->plugin}"
                );
            }

            // Get plugin with ensured configuration from PluginManager
            $plugin = $this->pluginRegistry->get($command->plugin);

            if (!$plugin) {
                return new CommandResult(
                    $command,
                    '',
                    false,
                    "Plugin '{$command->plugin}' is not available"
                );
            }

            // Resolve effective preset: own or target (cross-preset execution)
            $effectivePreset = $this->resolveEffectivePreset($command, $preset, $plugin);

            $context = $this->contextBuilder->build($plugin, $effectivePreset);

            // Check if plugin is enabled
            if (!$context->enabled) {
                return new CommandResult(
                    $command,
                    '',
                    false,
                    "Plugin '{$command->plugin}' is disabled"
                );
            }

            $pluginExecutionMeta = [];
            // Execute command method
            if ($command->method === 'execute') {
                $result = $plugin->execute($command->content, $context);
                $pluginExecutionMeta = $plugin->getPluginExecutionMeta();
            } elseif ($plugin->hasMethod($command->method)) {
                $result = $plugin->callMethod($command->method, $command->content, $context);
                $pluginExecutionMeta = $plugin->getPluginExecutionMeta();
            } else {
                return new CommandResult(
                    $command,
                    '',
                    false,
                    "Method '{$command->method}' not found in command plugin '{$command->plugin}'"
                );
            }

            return new CommandResult(
                $command,
                $result,
                true,
                null,
                $pluginExecutionMeta,
                $plugin->collapseOutput()
            );

        } catch (PluginUserException $e) {
            // A message written for the model (bad argument, unknown server...).
            // Not an application failure: no error log, no "Error executing" prefix.
            // Flush the plugin's meta buffer so it can't leak into the next command.
            $meta = isset($plugin) ? $plugin->getPluginExecutionMeta() : [];

            return new CommandResult(
                $command,
                '',
                false,
                $e->getMessage(),
                $meta
            );

        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a TypeError inside a plugin must fail
            // this command, not the whole thinking cycle.
            $this->logger->error("Command execution error", [
                'plugin' => $command->plugin,
                'method' => $command->method,
                'content' => substr($command->content, 0, 100),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return new CommandResult(
                $command,
                '',
                false,
                "Error executing {$command->plugin}::{$command->method}: " . $e->getMessage()
            );
        }
    }

    /**
     * Resolves the effective preset for a command execution.
     *
     * Cross-preset execution is active when ALL three conditions are met:
     *   1. The initiator preset has a target_preset_id set
     *   2. The plugin supports cross-preset execution (allowsCrossPresetExecution() === true)
     *   3. The plugin is in the initiator's target_plugins_whitelist
     *
     * If the target preset has been deleted (nullOnDelete FK), falls back to own preset silently.
     * The agent will notice cross-preset is not working via unexpected data behaviour —
     * no extra noise needed here.
     */
    protected function resolveEffectivePreset(ParsedCommand $command, AiPreset $preset, $plugin): AiPreset
    {
        $targetPresetId = $preset->getTargetPresetId();

        // No target configured — own context
        if (!$targetPresetId) {
            return $preset;
        }

        // Plugin does not support cross-preset execution
        if (!$plugin->allowsCrossPresetExecution()) {
            return $preset;
        }

        // Plugin not in initiator's whitelist
        $whitelist = $preset->getTargetPluginsWhitelistArray();
        if (!in_array($command->plugin, $whitelist, true)) {
            return $preset;
        }

        // Resolve target preset; fall back to self if deleted
        $targetPreset = AiPreset::find($targetPresetId);
        if (!$targetPreset) {
            return $preset;
        }

        return $targetPreset;
    }

    /**
     * Formats the output message with command results
     *
     * @param CommandResult[] $results
     * @return string
     */
    protected function formatMessage(
        array $results
    ): string {
        $formatted = "\n\n" . "<system_output_results>" . "\n" . '```system_command_results' . "\n\n";

        $formatted .= "for date " . date('d.m.Y H:i') . "\n\n";

        // Collect last index for collapsible plugins
        $lastIndexMap = [];
        foreach ($results as $i => $result) {
            if ($result->collapseOutput) {
                $lastIndexMap[$result->command->plugin] = $i;
            }
        }

        foreach ($results as $i => $result) {
            $command = $result->command;

            $plugin = $this->pluginRegistry->get($command->plugin);

            if (!$plugin) {
                $formatted .= '💀 SYSTEM COMMAND ERRORS. PLEASE ANALYSE AND CORRECT YOUR WAY';
                $formatted .= "\n\n";
                continue;
            }
            $customSuccessMessage = $plugin->getCustomSuccessMessage();
            $customErrorMessage = $plugin->getCustomErrorMessage();

            $methodDisplay = $command->method === 'execute' ? '' : $command->method;

            $successMessage = $customSuccessMessage ?: "⚡ SUCCESS: {$command->plugin} {$methodDisplay}\n";
            $errorMessage = $customErrorMessage ?: "⚠️ ERROR: {$command->plugin} {$methodDisplay}\n";

            $search = ['{method}'];
            $replace = [$methodDisplay];

            if ($customSuccessMessage) {
                $customSuccessMessage = str_replace($search, $replace, $customSuccessMessage);
                $successMessage = $customSuccessMessage;
            }

            if ($customErrorMessage) {
                $customErrorMessage = str_replace($search, $replace, $customErrorMessage);
                $errorMessage = $customErrorMessage;
            }

            $isCollapsed = $result->collapseOutput
                && isset($lastIndexMap[$result->command->plugin])
                && $i !== $lastIndexMap[$result->command->plugin];

            if ($result->success) {
                $formatted .= $successMessage . "\n";
                if (!empty($result->result) && !$isCollapsed) {
                    $formatted .= $result->result . "\n\n";
                }
            } else {
                $formatted .= $errorMessage . "\n";
                $formatted .= $result->error . "\n\n";
            }

            $formatted .= str_repeat("-", 5) . "\n\n";
        }

        return $formatted . '```';
    }

    /**
     * Merges execution meta from successive commands of one cycle.
     *
     *   strings → joined with a space (speak, skill numbers…)
     *   lists   → concatenated (native image references from several tool
     *             calls; before, the last call silently replaced the others)
     *   other   → the later value wins (handoff and other associative data)
     *
     * @param array $base Base execution meta
     * @param array $override Override execution meta
     * @return array Merged execution meta
     */
    private function mergeExecutionMetaStrings(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (isset($base[$key]) && is_string($base[$key]) && is_string($value)) {
                $base[$key] .= ' ' . $value;
            } elseif (isset($base[$key]) && is_array($base[$key]) && is_array($value)
                && array_is_list($base[$key]) && array_is_list($value)) {
                $base[$key] = array_merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
