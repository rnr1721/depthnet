<?php

namespace App\Services\Agent\Enricher\Rag\Renderers;

use App\Contracts\Agent\Enricher\Rag\RagItemInterface;
use App\Contracts\Agent\Enricher\Rag\RagSectionInterface;
use App\Contracts\Agent\PulseServiceInterface;
use App\Services\Agent\Enricher\Rag\Renderers\Concerns\FormatsPulseLabel;

/**
 * Shared rendering for all memory section variants.
 *
 * Memory items expect metadata:
 *   - 'document' or 'memory'  : the memory model (must implement getTextContent + getCreatedAt)
 *   - 'similarity'            : similarity to the query — the percentage shown
 *   - 'linked' (opt)          : reached through another memory; shown instead of it
 *
 * Variants only differ in default label — concrete renderers configure it via
 * constructor.
 *
 * Pulse coordinate labels (e.g. "day 89 pulse 605") are appended to the
 * date block when the section's render options enable show_pulse_date.
 * The label is derived from the memory's getCreatedAt() — the moment the
 * insight was crystallised in the agent's life — via PulseService.
 */
abstract class AbstractMemoryRenderer extends AbstractSectionRenderer
{
    use FormatsPulseLabel;

    public function __construct(
        protected readonly string                $sectionType,
        protected readonly string                $label,
        protected readonly PulseServiceInterface $pulse,
    ) {
    }

    public function supports(): string
    {
        return $this->sectionType;
    }

    public function defaultLabel(): string
    {
        return $this->label;
    }

    public function render(RagSectionInterface $section): array
    {
        $options          = $section->getRenderOptions();
        $maxContentLimit  = (int) $this->option($options, 'max_content_limit', self::DEFAULT_CONTENT_LIMIT);
        $showRelativeDate = (bool) $this->option($options, 'show_relative_date', false);

        $lines = [];
        $num   = 1;

        foreach ($section->getItems() as $item) {
            $lines[] = $this->renderItem($num++, $item, $maxContentLimit, $showRelativeDate, $options);
        }

        return $lines;
    }

    private function renderItem(
        int              $num,
        RagItemInterface $item,
        int              $maxContentLimit,
        bool             $showRelativeDate,
        array            $options,
    ): string {
        $meta = $item->getMetadata();

        $text        = $meta['text'] ?? $item->getContent();
        $createdIso  = $meta['created_at_iso'] ?? null;

        if ($createdIso === null) {
            // No date anchor — pulse label is skipped, mirror the old model-less fallback.
            $score = round(($item->getScore() ?? 0) * 100, 1);
            return sprintf('%d. [— | %s%%] %s', $num, $score, mb_substr($text, 0, $maxContentLimit));
        }

        $created = \Carbon\Carbon::parse($createdIso);

        // What the agent sees is the plain similarity; the composite score only
        // orders the list. A linked memory was not matched to the query at all.
        $score = !empty($meta['linked'])
            ? 'linked'
            : round(($meta['similarity'] ?? $item->getScore() ?? 0) * 100, 1) . '%';
        $content = mb_substr($text, 0, $maxContentLimit);
        $dateStr = $created->format('Y-m-d');

        if ($showRelativeDate) {
            $dateStr .= ' (' . $this->formatRelativeDate($created) . ')';
        }

        $pulseLabel = $this->formatPulseLabel($created, $options);
        $pulsePart  = $pulseLabel !== null ? ' | ' . $pulseLabel : '';

        return sprintf('%d. [%s%s | %s] %s', $num, $dateStr, $pulsePart, $score, $content);
    }
}
