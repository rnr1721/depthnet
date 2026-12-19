<?php

namespace App\Services\Agent\Plugins\Traits;

use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Contracts\Agent\Models\PresetServiceInterface;

/**
 * Provides a reusable handoff dispatch helper for plugins that need to
 * transfer control to another preset via execution meta.
 *
 * Requires the consuming class to provide:
 *
 * @property PresetServiceInterface $presetService
 *
 * Requires the consuming class to use:
 * @see PluginExecutionMetaTrait::setPluginExecutionMeta()
 *
 */

trait PluginHandoffTrait
{
    /**
     * Resolve preset by code and set handoff execution meta.
     * Returns success/error string for the agent.
     */
    protected function dispatchHandoff(
        string $presetCode,
        ?string $message,
        PluginExecutionContext $context,
        ?bool $await = null
    ): string {
        $preset = $this->presetService->findByCode($presetCode);

        if (!$preset) {
            return "Error: Preset '{$presetCode}' not found.";
        }

        if (!$preset->allow_handoff_to) {
            return "Error: Preset '{$presetCode}' does not allow handoff transfers.";
        }

        // Await by default: most handoffs are questions, and the caller should
        // sleep until the answer comes instead of spinning empty cycles.
        // A plugin config 'handoff_await' => false restores fire-and-forget.
        $await   ??= (bool) $context->get('handoff_await', true);
        $timeout   = (int) $context->get('handoff_await_timeout', (int) config('ai.handoff.await_timeout', 600));

        $this->setPluginExecutionMeta('handoff', [
            'target_preset'   => $presetCode,
            'handoff_message' => $message,
            'error_behavior'  => $preset->error_behavior ?? 'stop',
            'await'           => $await,
            'await_timeout'   => $timeout,
        ]);

        $messageInfo = $message ? " with message: '{$message}'" : '';

        return $await
            ? "Sent to {$presetCode}{$messageInfo}. Waiting for its reply: you will be woken when it arrives "
                . "(or after {$timeout} s without one). No need to check in meanwhile."
            : "Transferring control to agent: {$presetCode}{$messageInfo}";
    }
}
