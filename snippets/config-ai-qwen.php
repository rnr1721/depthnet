<?php
// Add to config/ai.php → 'engines' => [ ... ]  (next to 'deepseek' / 'openrouter')

'qwen' => [
    'enabled'      => env('AI_QWEN_ENABLED', true),
    'is_default'   => env('AI_QWEN_DEFAULT', false),
    'display_name' => 'Qwen (Alibaba Cloud)',

    'api_key'  => env('QWEN_API_KEY', ''),
    // intl (Singapore) | us (Virginia) | cn (Beijing) | hk (Hong Kong) — must match the key
    'region'   => env('QWEN_REGION', 'intl'),
    // Optional override, e.g. a workspace endpoint
    'base_url' => env('QWEN_BASE_URL', ''),

    'model'      => env('QWEN_MODEL', 'qwen-plus'),
    'max_tokens' => (int) env('QWEN_MAX_TOKENS', 8192),
    'thinking'   => env('QWEN_THINKING', ''),   // '' = auto | on | off
    'timeout'    => (int) env('QWEN_TIMEOUT', 180),
    'log_usage'  => env('QWEN_LOG_USAGE', true),
    'models_cache_lifetime' => 3600,

    'validation' => [
        'temperature'      => ['min' => 0,  'max' => 2],
        'top_p'            => ['min' => 0,  'max' => 1],
        'presence_penalty' => ['min' => -2, 'max' => 2],
        'max_tokens'       => ['min' => 1,  'max' => 65536],
        'thinking_budget'  => ['min' => 1,  'max' => 81920],
    ],
],
