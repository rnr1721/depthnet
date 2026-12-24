<?php

namespace App\Contracts\Agent\Capabilities;

use App\Models\AiPreset;

interface EmbeddingServiceInterface
{
    /**
     * Get embedding vector for a single text.
     *
     * @param  string   $text
     * @param  AiPreset $preset
     * @return float[]|null
     */
    public function embed(string $text, AiPreset $preset): ?array;

    /**
     * Get embedding vectors for multiple texts.
     *
     * @param  string[] $texts
     * @param  AiPreset $preset
     * @return array<int, float[]|null>
     */
    public function embedBatch(array $texts, AiPreset $preset): array;

    /**
     * Cosine similarity between two dense vectors.
     *
     * @param  float[] $a
     * @param  float[] $b
     */
    public function cosineSimilarity(array $a, array $b): float;

    /**
     * Check whether embedding is available for the given preset.
     */
    public function isAvailable(AiPreset $preset): bool;

    /**
     * Identity of the vector space the preset embeds into — driver + model,
     * e.g. "novita:baai/bge-m3" — or null when embedding is unavailable.
     * Stored next to every vector; vectors with another key are not compared.
     */
    public function modelKey(AiPreset $preset): ?string;

    /**
     * Similarity threshold for embedding matches: the store's own default,
     * raised to the capability's relevance floor when one is configured.
     */
    public function threshold(AiPreset $preset, float $default): float;

    /**
     * How similar two stored memories must be to count as linked in the
     * associative walk: the capability's link floor, or the given default.
     */
    public function linkThreshold(AiPreset $preset, float $default): float;
}
