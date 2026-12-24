<?php

namespace App\Services\Chat\Exporters;

use App\Contracts\Chat\ChatExporterInterface;

class TxtChatExporter implements ChatExporterInterface
{
    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'txt';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return 'Text';
    }

    /**
     * @inheritDoc
     */
    public function getExtension(): string
    {
        return 'txt';
    }

    /**
     * @inheritDoc
     */
    public function getMimeType(): string
    {
        return 'text/plain';
    }

    /**
     * Export chat messages to plain text format
     *
     * @param \Illuminate\Database\Eloquent\Collection $messages
     * @param array $options
     * @return string
     */
    public function export(iterable $messages, int $total, array $options = []): iterable
    {
        yield implode("\n", [
            "Chat Export",
            "Generated: " . now()->format('Y-m-d H:i:s'),
            "Total messages: " . $total,
            str_repeat("=", 50),
            "",
        ]);

        foreach ($messages as $message) {
            $timestamp = $message->created_at->format('Y-m-d H:i:s');
            $role = $this->formatRole($message->role);

            yield "\n[{$timestamp}] {$role}:\n{$message->content}\n";
        }
    }

    /**
     * Format role name for display
     *
     * @param string $role
     * @return string
     */
    protected function formatRole(string $role): string
    {
        return match($role) {
            'user' => 'User',
            'assistant' => 'Assistant',
            'thinking' => 'AI Thinking',
            'speaking' => 'AI Speaking',
            'command' => 'Command',
            default => ucfirst($role)
        };
    }
}
