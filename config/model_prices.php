<?php

/*
|--------------------------------------------------------------------------
| Price templates for the usage page
|--------------------------------------------------------------------------
| Nothing here is applied by itself: a template only fills in the "add price"
| form, and the numbers are checked and saved by a person. Prices are USD per
| 1M tokens as published on the as_of date — check the source before saving.
*/

$deepseekPeak = [
    'timezone'   => 'UTC',
    'days'       => [1, 2, 3, 4, 5],
    'windows'    => [['01:00', '04:00'], ['06:00', '10:00']],
    'except'     => [], // Chinese public holidays are off-peak
    'multiplier' => 2,
];

return [
    'templates' => [
        [
            'label'      => 'DeepSeek Flash',
            'provider'   => 'deepseek',
            'model'      => 'deepseek-flash',
            'input'      => 0.15,
            'cache_read' => 0.003,
            'output'     => 0.60,
            'peak'       => $deepseekPeak,
            'as_of'      => '2026-12-24',
            'source'     => 'https://api-docs.deepseek.com/quick_start/pricing',
        ],
        [
            'label'      => 'DeepSeek V4 Pro',
            'provider'   => 'deepseek',
            'model'      => 'deepseek-v4-pro',
            'input'      => 0.66,
            'cache_read' => 0.022,
            'output'     => 1.98,
            'peak'       => $deepseekPeak,
            'as_of'      => '2026-12-24',
            'source'     => 'https://api-docs.deepseek.com/quick_start/pricing',
        ],
        [
            'label'      => 'Local (free)',
            'provider'   => 'local',
            'model'      => '*',
            'input'      => 0,
            'cache_read' => 0,
            'output'     => 0,
            'peak'       => null,
            'as_of'      => null,
            'source'     => null,
        ],
    ],
];
