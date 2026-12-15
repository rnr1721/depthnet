<?php

namespace App\Services\Agent\VectorMemory;

use App\Contracts\Agent\VectorMemory\VectorMemoryServiceInterface;
use App\Models\AiPreset;
use App\Models\VectorMemory;

/**
 * Forget a note described by its content — without deleting the wrong one.
 *
 * Deletion is irreversible. A note is deleted on its own only when the match
 * is near-verbatim AND clearly ahead of the runner-up; anything weaker is
 * answered with candidates + ids and nothing is deleted. Associative
 * neighbours and time-window listings are never candidates: their score
 * doesn't measure the match to what was asked.
 *
 * Shared by the knowledge facade and the vectormemory plugin.
 */
class NoteForgetter
{
    public const AUTO_THRESHOLD = 0.92;
    public const AUTO_MARGIN    = 0.05;
    public const CANDIDATES     = 5;
    public const MIN_SIMILARITY = 0.3;

    /**
     * @return array{success: bool, message: string, deleted?: VectorMemory}
     */
    public function forgetByContent(
        VectorMemoryServiceInterface $service,
        AiPreset $preset,
        string $content,
        string $retryHint = 'call forget again with its id'
    ): array {
        $search = $service->searchVectorMemories($preset, $content, [
            'search_limit'         => self::CANDIDATES,
            'similarity_threshold' => self::MIN_SIMILARITY,
            'track_access'         => false, // looking for something to delete is not recalling it
        ]);

        if (empty($search['success']) || empty($search['results'])) {
            return ['success' => false, 'message' => "No note found matching \"{$content}\". Nothing was deleted."];
        }

        $candidates = $this->candidates($search['results']);

        if (empty($candidates)) {
            return ['success' => false, 'message' => "No note directly matches \"{$content}\". Nothing was deleted."];
        }

        $top      = $candidates[0];
        $runnerUp = $candidates[1]['similarity'] ?? 0.0;

        if ($top['similarity'] >= self::AUTO_THRESHOLD
            && ($top['similarity'] - $runnerUp) >= self::AUTO_MARGIN
        ) {
            $result = $service->deleteVectorMemory($preset, $top['memory']->id);
            return [
                'success' => (bool) ($result['success'] ?? false),
                'message' => (string) ($result['message'] ?? ''),
                'deleted' => $top['memory'],
            ];
        }

        $lines = array_map(
            fn (array $c) => sprintf(
                '• [#%d] (%d%%) %s',
                $c['memory']->id,
                (int) round($c['similarity'] * 100),
                $this->clip($c['memory']->getTextContent())
            ),
            $candidates
        );

        return [
            'success' => true,
            'message' => "Nothing was deleted — no single note matches \"{$content}\" closely enough.\n"
                . "Candidates:\n" . implode("\n", $lines) . "\n"
                . "To forget one, {$retryHint}.",
        ];
    }

    /**
     * Keep only results whose similarity was measured against the query itself.
     *
     * @param  array<int, array<string, mixed>> $results
     * @return array<int, array{memory: VectorMemory, similarity: float}>
     */
    public function candidates(array $results): array
    {
        $indirect   = ['temporal', 'embedding_graph_hop', 'cross_domain_bridge'];
        $candidates = [];
        $seenIds    = [];

        foreach ($results as $r) {
            if (in_array($r['source'] ?? null, $indirect, true)) {
                continue;
            }
            if ((int) ($r['chain_step'] ?? 0) > 0) {
                continue;
            }
            $similarity = $r['similarity'] ?? null;
            $memory     = $r['memory'] ?? ($r['document'] ?? null);
            if ($similarity === null || $memory === null || isset($seenIds[$memory->id])) {
                continue;
            }
            $seenIds[$memory->id] = true;
            $candidates[] = ['memory' => $memory, 'similarity' => (float) $similarity];
        }

        usort($candidates, fn ($a, $b) => $b['similarity'] <=> $a['similarity']);

        return $candidates;
    }

    private function clip(string $s, int $len = 200): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
    }
}
