<?php

namespace App\Contracts\Agent\VectorMemory;

use App\Models\AiPreset;

/**
 * Interface for vector memory export operations
 */
interface VectorMemoryExporterInterface
{
    /**
     * Describe the download; the file itself is produced by calling 'stream',
     * which echoes it memory by memory and keeps nothing.
     *
     * @param AiPreset $preset
     * @param iterable<\App\Models\VectorMemory> $memories
     * @param int $total how many there will be
     * @return array{success: bool, stream: \Closure(): void, filename: string, headers: array<string, string>}
     */
    public function export(AiPreset $preset, iterable $memories, int $total): array;
}
