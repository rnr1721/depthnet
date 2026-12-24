<?php

namespace App\Models;

use App\Contracts\Agent\Plugins\TfIdfDocumentInterface;
use App\Models\Concerns\RemembersCycle;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VectorMemory Model
 *
 * @property int $id
 * @property int $preset_id
 * @property string $domain
 * @property string $content
 * @property array $tfidf_vector
 * @property array $keywords
 * @property float $importance
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
class VectorMemory extends Model implements TfIdfDocumentInterface
{
    use HasFactory;
    use RemembersCycle;

    /**
     * Default domain assigned when none is specified.
     * Existing records before the migration also fall into this domain.
     */
    public const DEFAULT_DOMAIN = 'global';

    protected $fillable = [
        'preset_id',
        'domain',
        'content',
        'tfidf_vector',
        'embedding',
        'embedding_dim',
        'embedding_model',
        'keywords',
        'importance',
        'access_count',
        'last_accessed_at'
    ];

    protected $casts = [
        'tfidf_vector' => 'array',
        'embedding'     => 'array',
        'embedding_dim' => 'integer',
        'keywords' => 'array',
        'importance' => 'float',
        'access_count'     => 'integer',
        'last_accessed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    protected $attributes = [
        'domain' => self::DEFAULT_DOMAIN,
    ];

    /**
     * Get the preset that owns this vector memory
     */
    public function preset(): BelongsTo
    {
        return $this->belongsTo(AiPreset::class, 'preset_id');
    }

    /**
     * Scope to filter by preset
     */
    public function scopeForPreset($query, int $presetId)
    {
        return $query->where('preset_id', $presetId);
    }

    /**
     * Scope to filter by domain(s).
     *
     * @param  string|string[]  $domains  Single domain or list. Empty array = no filter.
     */
    public function scopeInDomains($query, string|array $domains)
    {
        if (is_string($domains)) {
            return $query->where('domain', $domains);
        }

        if (empty($domains)) {
            return $query;
        }

        return $query->whereIn('domain', $domains);
    }

    /**
     * Scope to get recent memories
     */
    public function scopeRecent($query, int $limit = 10)
    {
        return $query->orderBy('created_at', 'desc')->limit($limit);
    }

    /**
     * Scope to get important memories
     */
    public function scopeImportant($query, float $threshold = 1.5)
    {
        return $query->where('importance', '>=', $threshold);
    }

    /**
     * Scope to get memories containing a keyword
     */
    public function scopeFrequentlyAccessed($query, int $minCount = 5)
    {
        return $query->where('access_count', '>=', $minCount);
    }

    /**
     * Scope to get recently accessed memories
     */
    public function scopeRecentlyAccessed($query, int $days = 7)
    {
        return $query->where('last_accessed_at', '>=', now()->subDays($days));
    }

    /**
     * Get vector size (number of features)
     */
    public function getVectorSizeAttribute(): int
    {
        return count($this->tfidf_vector ?? []);
    }

    /**
     * Get keywords count
     */
    public function getKeywordsCountAttribute(): int
    {
        return count($this->keywords ?? []);
    }

    /**
     * Get truncated content for display
     */
    public function getTruncatedContentAttribute(): string
    {
        if (empty($this->content)) {
            return '';
        }

        $content = $this->ensureValidUtf8($this->content);

        $maxLength = 100;

        if (mb_strlen($content, 'UTF-8') <= $maxLength) {
            return $content;
        }

        $truncated = mb_substr($content, 0, $maxLength, 'UTF-8');

        $lastSpace = mb_strrpos($truncated, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > $maxLength * 0.8) {
            $truncated = mb_substr($truncated, 0, $lastSpace, 'UTF-8');
        }

        return trim($truncated) . '...';
    }

    /**
     * @inheritDoc  TfIdfDocumentInterface
     */
    public function getTfIdfVector(): array
    {
        // $this->tfidf_vector is already cast to array via $casts on the model
        return $this->tfidf_vector ?? [];
    }

    /**
     * @inheritDoc  TfIdfDocumentInterface
     */
    public function getTextContent(): string
    {
        return $this->content ?? '';
    }

    /**
     * @inheritDoc  TfIdfDocumentInterface
     */
    public function getCreatedAt(): ?\Carbon\Carbon
    {
        return $this->created_at;
    }

    /**
     * Ensure content is valid UTF-8
     *
     * @param string $text
     * @return string
     */
    protected function ensureValidUtf8(string $text): string
    {
        if (empty($text)) {
            return '';
        }

        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');

        if (!mb_check_encoding($text, 'UTF-8')) {
            $detected = mb_detect_encoding($text, ['UTF-8', 'Windows-1251', 'ISO-8859-1'], true);
            if ($detected) {
                $text = mb_convert_encoding($text, 'UTF-8', $detected);
            }
        }

        return $text;
    }

    /**
     * Check if memory contains specific keyword
     */
    public function hasKeyword(string $keyword): bool
    {
        return in_array(strtolower($keyword), array_map('strtolower', $this->keywords ?? []));
    }

    /**
     * Get age in days
     */
    public function getAgeInDaysAttribute(): int
    {
        return $this->created_at->diffInDays(now());
    }

    /**
     * Boost importance of this memory
     */
    public function boost(float $amount = 0.1): self
    {
        $this->importance = min(5.0, $this->importance + $amount);
        $this->save();

        return $this;
    }

    /**
     * Decrease importance of this memory
     */
    public function diminish(float $amount = 0.1): self
    {
        $this->importance = max(0.1, $this->importance - $amount);
        $this->save();

        return $this;
    }
}
