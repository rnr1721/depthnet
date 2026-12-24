<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One price of a model, valid from effective_from. See the migration. */
class ModelPrice extends Model
{
    public const ANY_MODEL = '*';

    protected $fillable = [
        'provider',
        'model',
        'effective_from',
        'input',
        'output',
        'cache_read',
        'cache_write',
        'peak',
    ];

    protected $casts = [
        'effective_from' => 'datetime',
        'input'          => 'float',
        'output'         => 'float',
        'cache_read'     => 'float',
        'cache_write'    => 'float',
        'peak'           => 'array',
    ];
}
