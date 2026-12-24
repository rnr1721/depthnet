<?php

namespace App\Contracts\Chat;

use Symfony\Component\HttpFoundation\StreamedResponse;

interface ChatExporterServiceInterface
{
    /**
     * Export chat with specified format
     *
     * @param string $format
     * @param int $presetId
     * @param array $options
     * @return StreamedResponse
     */
    public function export(string $format, int $presetId, array $options = []): StreamedResponse;

    /**
     * Get available export formats
     *
     * @return array
     */
    public function getAvailableFormats(): array;
}
