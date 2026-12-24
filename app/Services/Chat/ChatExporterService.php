<?php

namespace App\Services\Chat;

use App\Contracts\Chat\ChatExporterServiceInterface;
use App\Contracts\Chat\ChatExporterRegistryInterface;
use App\Contracts\Chat\ChatServiceInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatExporterService implements ChatExporterServiceInterface
{
    public function __construct(
        protected ChatExporterRegistryInterface $exporterRegistry,
        protected ChatServiceInterface $chatService
    ) {
    }

    /**
     * @inheritDoc
     */
    public function export(string $format, int $presetId, array $options = []): StreamedResponse
    {
        $exporter = $this->exporterRegistry->get($format);
        ['total' => $total, 'messages' => $messages] = $this->chatService->streamAllMessages($presetId);

        $filename = 'chat_export_preset_' . $presetId . '_' . date('Y-m-d_H-i-s') . '.' . $exporter->getExtension();

        return response()->stream(function () use ($exporter, $messages, $total, $options) {
            foreach ($exporter->export($messages, $total, $options) as $part) {
                echo $part;
            }
        }, 200, [
            'Content-Type'        => $exporter->getMimeType(),
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getAvailableFormats(): array
    {
        $exporters = $this->exporterRegistry->all();

        return array_map(function ($exporter) {
            return [
                'name' => $exporter->getName(),
                'displayName' => $exporter->getDisplayName(),
                'extension' => $exporter->getExtension()
            ];
        }, $exporters);
    }
}
