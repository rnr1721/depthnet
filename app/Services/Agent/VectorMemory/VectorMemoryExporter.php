<?php

namespace App\Services\Agent\VectorMemory;

use App\Contracts\Agent\VectorMemory\VectorMemoryExporterInterface;
use App\Models\AiPreset;
use App\Models\VectorMemory;

/**
 * Service for exporting vector memories as JSON downloads.
 *
 * Format versions:
 *   v1 — initial format (created_at only, no access/importance metadata)
 *   v2 — added access_count, last_accessed_at, updated_at
 *   v3 — added per-record `domain` field
 *
 * The importer reads any version transparently. Newer exports are still
 * compatible with older imports — unknown fields are ignored.
 */
class VectorMemoryExporter implements VectorMemoryExporterInterface
{
    /**
     * Current export format version. Bump when adding new fields.
     */
    private const EXPORT_VERSION = 3;

    /**
     * @inheritDoc
     */
    public function export(AiPreset $preset, iterable $memories, int $total): array
    {
        $filename = $this->generateFilename($preset);

        return [
            'success'  => true,
            'stream'   => function () use ($preset, $memories, $total): void {
                foreach ($this->parts($preset, $memories, $total) as $part) {
                    echo $part;
                }
            },
            'filename' => $filename,
            'headers'  => [
                'Content-Type'        => 'application/json',
                'Content-Disposition' => "attachment; filename=\"{$filename}\""
            ]
        ];
    }

    /**
     * The envelope is written by hand around the memories, so that they never
     * have to be in memory together.
     *
     * @param  iterable<VectorMemory> $memories
     * @return iterable<string>
     */
    private function parts(AiPreset $preset, iterable $memories, int $total): iterable
    {
        yield "{\n"
            . '    "preset": ' . $this->encode(['id' => $preset->id, 'name' => $preset->name], 1) . ",\n"
            . '    "export_date": ' . $this->encode(now()->toISOString()) . ",\n"
            . '    "export_version": ' . self::EXPORT_VERSION . ",\n"
            . '    "total_memories": ' . $total . ",\n"
            . '    "memories": [';

        $separator = "\n";

        foreach ($memories as $memory) {
            yield $separator . '        ' . $this->encode([
                'id'               => $memory->id,
                'domain'           => $memory->domain ?? VectorMemory::DEFAULT_DOMAIN,
                'content'          => $memory->content,
                'keywords'         => $memory->keywords,
                'importance'       => $memory->importance,
                'access_count'     => $memory->access_count ?? 0,
                'last_accessed_at' => $memory->last_accessed_at?->toISOString(),
                'vector_size'      => count($memory->tfidf_vector ?? []),
                'created_at'       => $memory->created_at->toISOString(),
                'updated_at'       => $memory->updated_at->toISOString(),
            ], 2);

            $separator = ",\n";
        }

        yield ($separator === "\n" ? '' : "\n    ") . "]\n}";
    }

    /** Broken bytes in one memory must not break the whole file. */
    private function encode(mixed $value, int $depth = 0): string
    {
        $json = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        return str_replace("\n", "\n" . str_repeat('    ', $depth), $json);
    }

    /**
     * Generate filename for export
     *
     * @param AiPreset $preset
     * @return string
     */
    protected function generateFilename(AiPreset $preset): string
    {
        $sanitizedName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $preset->name);
        $timestamp     = date('Y-m-d_H-i-s');

        return "vector_memory_preset_{$preset->id}_{$sanitizedName}_{$timestamp}.json";
    }
}
