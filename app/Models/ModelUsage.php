<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tokens and cost of one finished model call. See the migration for what the
 * columns mean; NULL in cache_read / cost means "unknown", not zero.
 */
class ModelUsage extends Model
{
    public const UPDATED_AT = null;

    public const COST_FROM_PRICE    = 'price';
    public const COST_FROM_PROVIDER = 'provider';

    /** Phase of calls made outside a thinking cycle. */
    public const PHASE_BACKGROUND = 'background';

    protected $table = 'model_usage';

    protected $fillable = [
        'preset_id',
        'preset_name',
        'cycle_id',
        'phase',
        'provider',
        'model',
        'input',
        'output',
        'reasoning',
        'cache_read',
        'cache_write',
        'cost',
        'cost_source',
        'is_peak',
        'created_at',
    ];

    protected $casts = [
        'preset_id'   => 'integer',
        'input'       => 'integer',
        'output'      => 'integer',
        'reasoning'   => 'integer',
        'cache_read'  => 'integer',
        'cache_write' => 'integer',
        'cost'        => 'float',
        'is_peak'     => 'boolean',
        'created_at'  => 'datetime',
    ];

    public function preset(): BelongsTo
    {
        return $this->belongsTo(AiPreset::class, 'preset_id');
    }
}
