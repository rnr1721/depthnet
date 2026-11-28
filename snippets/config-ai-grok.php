<?php
// Add to config/ai.php → 'engines' => [ ... ]

'grok' => [
    'enabled'      => env('AI_GROK_ENABLED', true),
    'is_default'   => env('AI_GROK_DEFAULT', false),
    'display_name' => 'Grok (xAI)',

    'api_key'  => env('GROK_API_KEY', ''),
    'region'   => env('GROK_REGION', 'global'),   // global | us
    'base_url' => env('GROK_BASE_URL', ''),       // optional override

    'model'            => env('GROK_MODEL', 'grok-4.7'),
    'max_tokens'       => (int) env('GROK_MAX_TOKENS', 16384),
    'reasoning_effort' => env('GROK_REASONING_EFFORT', ''),   // '' | low | medium | high | xhigh
    'timeout'          => (int) env('GROK_TIMEOUT', 300),     // reasoning models can be slow
    'log_usage'        => env('GROK_LOG_USAGE', true),
    'models_cache_lifetime' => 3600,

    'validation' => [
        'temperature' => ['min' => 0, 'max' => 2],
        'top_p'       => ['min' => 0, 'max' => 1],
        'max_tokens'  => ['min' => 1, 'max' => 131072],
    ],
],
