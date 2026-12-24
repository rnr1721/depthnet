<?php

namespace App\Services\Agent\Providers\Traits;

use App\Contracts\Agent\AiModelRequestInterface;

trait AiModelPromptTrait
{
    /** Whose engine this is — known from the first request; used for usage accounting. */
    protected ?int $requestPresetId = null;

    protected function prepareMessage(
        AiModelRequestInterface $request
    ): string {
        $initialMessage = $request->getAdditionalParam('system_prompt_override')
            ?? $request->getPreset()->getSystemPrompt();

        if (empty($initialMessage)) {
            $initialMessage = $this->config['system_prompt'] ?? '';
        }

        // The thinking cycle has put the desk at the end of the context and passes
        // its text here. Any other caller (a voice, a compressor, a cycle prompt)
        // runs the preset's prompt on its own: the desk then follows the prompt, so
        // its placeholders are not silently lost.
        $desk = $request->getAdditionalParam('desk');
        if ($desk === null && $request->getAdditionalParam('system_prompt_override') === null) {
            $template = $request->getPreset()->getDesk();
            if (trim($template) !== '') {
                $initialMessage .= "\n\n" . $template;
            }
        }

        $finalMessage = $request->getShortcodeManager()
        ->processShortcodes(
            $initialMessage,
            $request->getPreset()->getId()
        );

        $this->requestPresetId = $request->getPreset()->getId();

        // For people looking at what the agent saw: both halves, in reading order.
        $seen = empty($desk) ? $finalMessage : $finalMessage . "\n\n" . $desk;
        $request->setResolvedSystemPrompt($seen);
        $this->dumpPrompt($request->getPreset()->getId(), $seen);

        return $finalMessage;
    }

    private function dumpPrompt(int $presetId, string $prompt): void
    {
        $dir  = storage_path('logs/prompts');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents(
            $dir . '/preset_' . $presetId . '.txt',
            '[' . date('Y-m-d H:i:s') . ']' . PHP_EOL . $prompt . PHP_EOL
        );
    }

}
