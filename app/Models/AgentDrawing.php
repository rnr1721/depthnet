<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture an agent made (draw tool). See the agent_drawings migration.
 *
 * @property int         $id
 * @property int         $preset_id
 * @property string      $source
 * @property string|null $prompt
 * @property string|null $svg
 * @property string      $file
 * @property string      $mime
 * @property int|null    $width
 * @property int|null    $height
 * @property int         $bytes
 */
class AgentDrawing extends Model
{
    protected $table = 'agent_drawings';

    protected $fillable = ['preset_id', 'source', 'prompt', 'svg', 'file', 'mime', 'width', 'height', 'bytes'];

    protected $casts = [
        'preset_id' => 'integer',
        'width'     => 'integer',
        'height'    => 'integer',
        'bytes'     => 'integer',
    ];

    public function preset(): BelongsTo
    {
        return $this->belongsTo(AiPreset::class, 'preset_id');
    }

    public function isSvg(): bool
    {
        return $this->source === 'svg';
    }

    public function scopeForPreset($query, int $presetId)
    {
        return $query->where('preset_id', $presetId);
    }
}
