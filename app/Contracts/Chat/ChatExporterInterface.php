<?php

namespace App\Contracts\Chat;

interface ChatExporterInterface
{
    /**
     * Get exporter name
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Get display name for UI
     *
     * @return string
     */
    public function getDisplayName(): string;

    /**
     * Get file extension
     *
     * @return string
     */
    public function getExtension(): string;

    /**
     * Get MIME type
     *
     * @return string
     */
    public function getMimeType(): string;

    /**
     * Turn messages into the file, piece by piece.
     *
     * Yield as you go and keep nothing: a history can be larger than the memory
     * limit.
     *
     * @param iterable<\App\Models\Message> $messages
     * @param int $total how many there will be
     * @param array $options
     * @return iterable<string> consecutive parts of the file
     */
    public function export(iterable $messages, int $total, array $options = []): iterable;
}
