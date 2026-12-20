<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An agent's self-image, current or past. See the preset_self_images migration.
 *
 * @property int         $id
 * @property int         $preset_id
 * @property int|null    $drawing_id
 * @property string      $file
 * @property string      $mime
 * @property string|null $caption
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property string|null $ended_by
 */
class PresetSelfImage extends Model
{
    public const ENDED_REPLACED = 'replaced';
    public const ENDED_AGENT    = 'agent';
    public const ENDED_ADMIN    = 'admin';

    protected $table = 'preset_self_images';

    protected $fillable = ['preset_id', 'drawing_id', 'file', 'mime', 'caption', 'ended_at', 'ended_by'];

    protected $casts = [
        'preset_id'  => 'integer',
        'drawing_id' => 'integer',
        'ended_at'   => 'datetime',
    ];

    public function scopeForPreset($query, int $presetId)
    {
        return $query->where('preset_id', $presetId);
    }

    public function scopeCurrent($query)
    {
        return $query->whereNull('ended_at');
    }
}
