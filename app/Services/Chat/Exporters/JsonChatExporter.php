<?php

namespace App\Services\Chat\Exporters;

use App\Contracts\Chat\ChatExporterInterface;

class JsonChatExporter implements ChatExporterInterface
{
    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'json';
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return 'JSON';
    }

    /**
     * @inheritDoc
     */
    public function getExtension(): string
    {
        return 'json';
    }

    /**
     * @inheritDoc
     */
    public function getMimeType(): string
    {
        return 'application/json';
    }

    /**
     * Export chat messages to JSON format
     *
     * @param \Illuminate\Database\Eloquent\Collection $messages
     * @param array $options
     * @return string
     */
    public function export(iterable $messages, int $total, array $options = []): iterable
    {
        // The envelope is written by hand around the messages, so that they never
        // have to be in memory together.
        yield "{\n"
            . '    "exported_at": ' . $this->encode(now()->toISOString()) . ",\n"
            . '    "total_messages": ' . $total . ",\n"
            . '    "options": ' . $this->encode($options, 1) . ",\n"
            . '    "messages": [';

        $separator = "\n";

        foreach ($messages as $message) {
            yield $separator . '        ' . $this->encode([
                'id' => $message->id,
                'role' => $message->role,
                'content' => $message->content,
                'from_user_id' => $message->from_user_id,
                'is_visible_to_user' => $message->is_visible_to_user,
                'created_at' => $message->created_at->toISOString(),
                'metadata' => $message->metadata
            ], 2);

            $separator = ",\n";
        }

        yield ($separator === "\n" ? '' : "\n    ") . "]\n}";
    }

    /** Broken bytes in one message (cut command output) must not break the whole file. */
    private function encode(mixed $value, int $depth = 0): string
    {
        $json = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        return str_replace("\n", "\n" . str_repeat('    ', $depth), $json);
    }
}
