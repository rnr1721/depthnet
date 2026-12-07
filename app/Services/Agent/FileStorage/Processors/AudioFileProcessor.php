<?php

namespace App\Services\Agent\FileStorage\Processors;

use App\Contracts\Agent\FileStorage\ProcessingResult;
use App\Models\File;
use Illuminate\Process\Factory as ProcessFactory;
use Psr\Log\LoggerInterface;

/**
 * Processor for audio files (mp3, wav, ogg, flac, m4a, ...).
 *
 * Turns a recording into text an agent can read via music-bridge
 * (`music-bridge listen`): tempo, key, sections and a coarse timeline,
 * every value marked measured / inferred with its confidence.
 * Same role as ImageFileProcessor plays for images with Vision.
 *
 * Error visibility follows ImageFileProcessor: a missing binary or a decode
 * failure THROWS with a readable reason; AbstractFileProcessor::process()
 * turns it into ProcessingResult::fail(), and the file shows ❌ with the reason.
 *
 * Chunking: the listen text is a table. The generic chunker collapses runs of
 * spaces (breaking column alignment) and may cut rows in half, so this
 * processor chunks by blocks and timeline rows instead, repeating the header
 * line in every timeline chunk so each chunk stands on its own in RAG.
 */
class AudioFileProcessor extends AbstractFileProcessor
{
    public function __construct(
        protected ProcessFactory $process,
        LoggerInterface $logger,
        protected string $binary = 'music-bridge',
        protected int $timeout = 180,
    ) {
        parent::__construct($logger);
    }

    /** @inheritDoc */
    public function supportedMimeTypes(): array
    {
        return [
            'audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/wave',
            'audio/ogg', 'audio/flac', 'audio/x-flac', 'audio/mp4', 'audio/x-m4a',
            'audio/aac', 'audio/webm', 'audio/opus',
        ];
    }

    /**
     * Any audio/* type: finfo reports the same format under several names,
     * and ffmpeg (music-bridge's decoder) reads all of them.
     */
    public function supports(string $mimeType): bool
    {
        return str_starts_with(strtolower($mimeType), 'audio/');
    }

    /** @inheritDoc */
    protected function extractText(File $file, string $absolutePath): array
    {
        if (!is_file($absolutePath)) {
            throw new \RuntimeException('Could not read the audio file from storage.');
        }

        $command = [$this->binary, 'listen', $absolutePath];

        $name = trim((string) ($file->original_name ?? ''));
        if ($name !== '') {
            // The stored file name is usually a hash; the upload name is what
            // the user knows. music-bridge marks it "caller-provided, unverified".
            $command[] = '--title';
            $command[] = $name;
        }

        $result = $this->process->timeout($this->timeout)->run($command);

        if (!$result->successful()) {
            $error = trim($result->errorOutput()) ?: trim($result->output());

            if ($result->exitCode() === 127 || str_contains($error, 'not found')) {
                throw new \RuntimeException(
                    "music-bridge is not installed in the app container ({$this->binary}). "
                    . 'Install it (see Dockerfile) and re-process the file.'
                );
            }

            throw new \RuntimeException('music-bridge failed: ' . ($error ?: "exit code {$result->exitCode()}"));
        }

        $text = trim($result->output());
        if ($text === '') {
            throw new \RuntimeException('music-bridge returned no description.');
        }

        $label = $name !== '' ? $name : basename($absolutePath);

        return [
            'text' => "[Audio: {$label}]\n" . $text,
            'meta' => array_merge(['described_by' => 'music-bridge'], $this->parseMeta($text)),
        ];
    }

    /** @inheritDoc */
    public function process(File $file, string $absolutePath): ProcessingResult
    {
        try {
            ['text' => $text, 'meta' => $meta] = $this->extractText($file, $absolutePath);

            $chunks = $this->chunkListenText($text, $this->defaultChunkSize);

            return ProcessingResult::ok(
                chunks: $chunks,
                meta: array_merge($meta, ['chunk_count' => count($chunks)]),
            );
        } catch (\Throwable $e) {
            $this->logger->error(static::class . '::process failed', [
                'file_id' => $file->id,
                'error'   => $e->getMessage(),
            ]);

            return ProcessingResult::fail($e->getMessage());
        }
    }

    /**
     * Chunk the listen output without breaking table rows.
     *
     *   chunk 1: label + header (tempo/key/level) + sections + "not captured"
     *   chunk 2+: label + timeline caption + column header + as many rows as fit
     *
     * @return string[]
     */
    protected function chunkListenText(string $text, int $maxChars): array
    {
        $blocks = preg_split("/\n{2,}/", str_replace("\r\n", "\n", trim($text)));
        $label  = strtok($blocks[0] ?? '', "\n") ?: '[Audio]';

        $timeline = null;
        $rest     = [];
        foreach ($blocks as $block) {
            if (str_starts_with($block, 'timeline')) {
                $timeline = $block;
            } else {
                $rest[] = $block;
            }
        }

        $chunks = $this->chunkByUnits($rest, $maxChars);

        if ($timeline !== null) {
            $lines  = explode("\n", $timeline);
            $head   = $label . "\n" . implode("\n", array_slice($lines, 0, 2));
            $rows   = array_slice($lines, 2);
            $buffer = [];

            foreach ($rows as $row) {
                $candidate = $head . "\n" . implode("\n", array_merge($buffer, [$row]));
                if ($buffer !== [] && mb_strlen($candidate) > $maxChars) {
                    $chunks[] = $head . "\n" . implode("\n", $buffer);
                    $buffer   = [];
                }
                $buffer[] = $row;
            }

            if ($buffer !== []) {
                $chunks[] = $head . "\n" . implode("\n", $buffer);
            }
        }

        return $chunks;
    }

    /**
     * Small facts for the file's meta (UI, filtering). Informational only —
     * the text itself is the source of truth.
     */
    private function parseMeta(string $text): array
    {
        $meta = [];

        if (preg_match('/^music-bridge (\S+) · .*? · (\d+):(\d{2}) · sha256 (\w+)/mu', $text, $m)) {
            $meta['music_bridge_version'] = $m[1];
            $meta['duration_s']           = (int) $m[2] * 60 + (int) $m[3];
            $meta['sha256_prefix']        = $m[4];
        }

        if (preg_match('/^tempo\s+~([\d.]+) BPM\s+inferred, confidence ([\d.]+)/mu', $text, $m)) {
            $meta['tempo_bpm']        = (float) $m[1];
            $meta['tempo_confidence'] = (float) $m[2];
        }

        if (preg_match('/^key\s+(.+?)\s{2,}inferred, confidence ([\d.]+)/mu', $text, $m)) {
            $meta['key']            = $m[1];
            $meta['key_confidence'] = (float) $m[2];
        }

        if (preg_match('/^sections — .*?\n(?:.*\n)*?/mu', $text)) {
            $meta['sections'] = preg_match_all('/^\s{2}\d+\s+\d+:\d{2}–/mu', $text);
        }

        return $meta;
    }
}
