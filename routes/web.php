<?php

use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\AgentTaskController;
use App\Http\Controllers\Admin\BehaviorController;
use App\Http\Controllers\Admin\ContractController;
use App\Http\Controllers\Admin\EngineController;
use App\Http\Controllers\Admin\ExchangeController;
use App\Http\Controllers\Admin\FileController;
use App\Http\Controllers\Admin\GoalController;
use App\Http\Controllers\Admin\JournalController;
use App\Http\Controllers\Admin\KnownSourceController;
use App\Http\Controllers\Admin\LogViewerController;
use App\Http\Controllers\Admin\MemoryController;
use App\Http\Controllers\Admin\OntologyController;
use App\Http\Controllers\Admin\PersonController;
use App\Http\Controllers\Admin\PluginController;
use App\Http\Controllers\Admin\PresetCapabilityController;
use App\Http\Controllers\Admin\PresetController;
use App\Http\Controllers\Admin\PresetInnerVoiceConfigController;
use App\Http\Controllers\Admin\PresetMcpController;
use App\Http\Controllers\Admin\PresetPluginDataController;
use App\Http\Controllers\Admin\PresetPromptController;
use App\Http\Controllers\Admin\PresetRagConfigController;
use App\Http\Controllers\Admin\PresetSandboxController;
use App\Http\Controllers\Admin\SandboxBackendController;
use App\Http\Controllers\Admin\SandboxController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SkillController;
use App\Http\Controllers\Admin\UsageController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VectorMemoryController;
use App\Http\Controllers\Admin\WakeScheduleController;
use App\Http\Controllers\Admin\WorkspaceController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ChatConsoleController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\VoiceController;
use App\Http\Controllers\WelcomeController;
use App\Http\Middleware\AdminMiddleware;
use Illuminate\Support\Facades\Route;

// Mainpage route
Route::get('/', [WelcomeController::class,'index'])->name('home');

// Authentication routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    // Self-hosted instance: registration can be closed via config('auth.registration_enabled')
    if (config('auth.registration_enabled', true)) {
        Route::get('/register', [AuthController::class, 'showRegistrationForm'])->name('register');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    }
    Route::get('/forgot-password', [AuthController::class, 'showForgotPasswordForm'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPasswordForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update');
});

// Routes for authenticated users
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Chat routes
    // Available to every authenticated user. Preset access is checked in the
    // controller: non-admins only see/post to the default preset.
    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [ChatController::class, 'index'])->name('index');
        Route::post('message', [ChatController::class, 'sendMessage'])->middleware('throttle:30,1')->name('message');
        Route::get('latest-messages', [ChatController::class, 'getLatestMessages'])->name('latest-messages');
        Route::get('older-messages', [ChatController::class, 'loadOlderMessages'])->name('older-messages');
        Route::get('new-messages/{lastId?}', [ChatController::class, 'getNewMessages'])->name('new-messages');
        Route::get('users', [ChatController::class, 'getUsers'])->name('users');
        Route::get('status', [ChatController::class, 'getAgentStatus'])->name('status');
        // Images shown to a native-vision model (thumbnails). Access follows the
        // message's preset — checked in the controller, like the rest of chat.
        Route::get('image/{messageId}/{index}', [ChatController::class, 'showImage'])
            ->where(['messageId' => '[0-9]+', 'index' => '[0-9]+'])
            ->name('image');
        // How the agent chose to appear (set only by the agent itself).
        Route::get('self-image/{presetId}', [\App\Http\Controllers\SelfImageController::class, 'show'])
            ->where('presetId', '[0-9]+')
            ->name('self-image');

        // Admin only: destructive actions and agent configuration
        Route::middleware(AdminMiddleware::class)->group(function () {
            Route::delete('message/{messageId}', [ChatController::class, 'deleteMessage'])->name('delete-message');
            Route::delete('self-image/{presetId}', [\App\Http\Controllers\SelfImageController::class, 'destroy'])
                ->where('presetId', '[0-9]+')
                ->name('self-image.destroy');
            Route::post('clear', [ChatController::class, 'clearHistory'])->name('clear');
            Route::post('retry', [ChatController::class, 'retryCycle'])->middleware('throttle:10,1')->name('retry');
            Route::post('preset-settings', [ChatController::class, 'updatePresetSettings'])->name('preset-settings');
            Route::post('export', [ChatController::class, 'exportChat'])->name('export');
            Route::put('preset/{id}', [ChatController::class, 'updatePreset'])->name('preset.update');
            Route::get('message/{messageId}/system-prompt', [ChatController::class, 'getSystemPrompt'])->name('message.system-prompt');
        });

        Route::get('console/plugins', [ChatConsoleController::class, 'plugins'])->name('console.plugins');
        Route::post('console/run', [ChatConsoleController::class, 'run'])->middleware('throttle:60,1')->name('console.run');

    });

    // Voice: speak/transcribe call paid external APIs -> rate limit
    Route::prefix('voice')->name('voice.')->group(function () {
        Route::get('config', [VoiceController::class, 'config'])->name('config');
        Route::post('speak', [VoiceController::class, 'speak'])->middleware('throttle:60,1')->name('speak');
        Route::post('transcribe', [VoiceController::class, 'transcribe'])->middleware('throttle:30,1')->name('transcribe');
    });
    // Profile routes
    Route::prefix('profile')->name('profile.')->group(function () {
        Route::get('/', [ProfileController::class, 'show'])->name('show');
        Route::put('/', [ProfileController::class, 'update'])->name('update');
        Route::put('password', [ProfileController::class, 'updatePassword'])->name('password');

        Route::prefix('/api-keys')->name('api-keys.')->group(function () {
            Route::get('/', [ApiKeyController::class, 'index'])  ->name('index');
            Route::post('/', [ApiKeyController::class, 'store'])  ->name('store');
            Route::delete('/{id}', [ApiKeyController::class, 'destroy'])->name('destroy');
        });

    });

    // Admin routes
    Route::prefix('admin')->middleware(AdminMiddleware::class)->name('admin.')->group(function () {
        Route::get('settings', [SettingsController::class, 'index'])
        ->name('settings');
        Route::post('save-options', [SettingsController::class, 'saveOptions'])->name('save-options');

        // Laravel log viewer (JSON, used by the "Log" tab in chat)
        Route::get('logs', [LogViewerController::class, 'index'])->name('logs.index');
        Route::post('logs/clear', [LogViewerController::class, 'clear'])->name('logs.clear');

        // Users management routes
        Route::prefix('users')->name('users.')->group(function () {
            Route::get('/', [UserController::class, 'index'])->name('index');
            Route::get('/export', [UserController::class, 'export'])->name('export');
            Route::post('/', [UserController::class, 'store'])->name('store');
            Route::put('/{user}', [UserController::class, 'update'])->name('update');
            Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
            Route::patch('/{user}/toggle-admin', [UserController::class, 'toggleAdmin'])->name('toggle-admin');

        });

        // AI Presets management routes
        Route::prefix('presets')->name('presets.')->group(function () {
            Route::get('/', [PresetController::class, 'index'])->name('index');
            Route::post('/', [PresetController::class, 'store'])->name('store');
            Route::get('/{id}', [PresetController::class, 'show'])->name('show');
            Route::put('/{id}', [PresetController::class, 'update'])->name('update');
            Route::delete('/{id}', [PresetController::class, 'destroy'])->name('destroy');
            Route::post('/{id}/set-default', [PresetController::class, 'setDefault'])->name('set-default');
            Route::get('/{id}/duplicate', [PresetController::class, 'duplicate'])->name('duplicate');

            if (config('sandbox.enabled', false)) {
                Route::prefix('{presetId}/sandbox')->name('sandbox.')->group(function () {
                    Route::get('/', [PresetSandboxController::class, 'getAssignedSandbox'])->name('get');
                    Route::post('/assign', [PresetSandboxController::class, 'assignSandbox'])->name('assign');
                    Route::post('/create', [PresetSandboxController::class, 'createAndAssignSandbox'])->name('create');
                    Route::delete('/', [PresetSandboxController::class, 'unassignSandbox'])->name('unassign');
                    Route::get('/check', [PresetSandboxController::class, 'hasAssignedSandbox'])->name('check');
                });
            }

            Route::prefix('/{presetId}/rag-configs')->name('rag-configs.')->group(function () {
                Route::get('/', [PresetRagConfigController::class, 'index'])->name('index');
                Route::post('/', [PresetRagConfigController::class, 'store'])->name('store');
                Route::put('/{configId}', [PresetRagConfigController::class, 'update'])->name('update');
                Route::delete('/{configId}', [PresetRagConfigController::class, 'destroy'])->name('destroy');
                Route::post('/reorder', [PresetRagConfigController::class, 'reorder'])->name('reorder');
            });

            Route::prefix('/{presetId}/inner-voice-configs')->name('inner-voice-configs.')->group(function () {
                Route::get('/', [PresetInnerVoiceConfigController::class, 'index'])->name('index');
                Route::post('/', [PresetInnerVoiceConfigController::class, 'store'])->name('store');
                Route::put('/{configId}', [PresetInnerVoiceConfigController::class, 'update'])->name('update');
                Route::delete('/{configId}', [PresetInnerVoiceConfigController::class, 'destroy'])->name('destroy');
                Route::post('/reorder', [PresetInnerVoiceConfigController::class, 'reorder'])->name('reorder');
            });

            // MCP management routes
            Route::prefix('/{presetId}/mcp')->name('mcp.')->group(function () {
                Route::get('/', [PresetMcpController::class, 'index'])->name('index');
                Route::post('/', [PresetMcpController::class, 'store'])->name('store');
                Route::delete('/{serverId}', [PresetMcpController::class, 'destroy'])->name('destroy');
                Route::patch('/{serverId}/toggle', [PresetMcpController::class, 'toggle'])->name('toggle');
                Route::post('/{serverId}/ping', [PresetMcpController::class, 'ping'])->name('ping');
            });

            // Preset Prompts
            Route::prefix('/{id}/prompts')->name('prompts.')->group(function () {
                Route::get('/', [PresetPromptController::class, 'index'])->name('index');
                Route::post('/', [PresetPromptController::class, 'store'])->name('store');
                Route::put('/{promptId}', [PresetPromptController::class, 'update'])->name('update');
                Route::delete('/{promptId}', [PresetPromptController::class, 'destroy'])->name('destroy');
                Route::patch('/{promptId}/activate', [PresetPromptController::class, 'activate'])->name('activate');
                Route::post('/{promptId}/duplicate', [PresetPromptController::class, 'duplicate'])->name('duplicate');

                // ── Version history ──────────────────────────────────────────────────────
                Route::get('/{promptId}/versions', [PresetPromptController::class, 'versions'])->name('versions');
                Route::get('/{promptId}/versions/{version}', [PresetPromptController::class, 'version'])
                    ->name('version')->where('version', '[0-9]+');
                Route::post('/{promptId}/versions/{version}/revert', [PresetPromptController::class, 'revert'])
                    ->name('version.revert')->where('version', '[0-9]+');
            });

            // Plugin Data — universal key-value storage for plugins
            Route::prefix('/{presetId}/plugin-data/{pluginCode}')->name('plugin-data.')->group(function () {
                Route::get('/', [PresetPluginDataController::class, 'index'])->name('index');
                Route::post('/', [PresetPluginDataController::class, 'store'])->name('store');
                Route::put('/{id}', [PresetPluginDataController::class, 'update'])->name('update');
                Route::delete('/{id}', [PresetPluginDataController::class, 'destroy'])->name('destroy');
                Route::post('/reorder', [PresetPluginDataController::class, 'reorder'])->name('reorder');
            });

        });

        // AI Preset management routes (import and export bundles for agents and presets)
        Route::prefix('exchange')->name('exchange.')->group(function () {

            // Import page (upload + preview + confirm)
            Route::get('/import', [ExchangeController::class, 'importForm'])->name('import.form');

            // Import step 1: validate uploaded bundle, return report (writes nothing)
            Route::post('/import/preflight', [ExchangeController::class, 'preflight'])->name('import.preflight');

            // Import step 2: commit the (already-previewed) bundle
            Route::post('/import', [ExchangeController::class, 'import'])->name('import');

            // Export a single preset (with its dependency closure) — streams a JSON file
            Route::get('/export/preset/{id}', [ExchangeController::class, 'exportPreset'])
                ->name('export.preset')->where('id', '[0-9]+');

            // Export an agent (planner + roles + closure) — streams a JSON file
            Route::get('/export/agent/{id}', [ExchangeController::class, 'exportAgent'])
                ->name('export.agent')->where('id', '[0-9]+');
        });

        // AI Engines management routes
        Route::prefix('engines')->name('engines.')->group(function () {
            Route::get('/', [EngineController::class, 'index'])->name('index');
            Route::get('/{engineName}/models', [EngineController::class, 'getAvailableModels'])->name('models');
            Route::get('/{engineName}/defaults', [EngineController::class, 'getDefaults'])->name('defaults');
            Route::post('/{engineName}/validate', [EngineController::class, 'validateConfig'])->name('validate');
            Route::get('/{engineName}/test', [EngineController::class, 'testConnection'])->name('test');
            Route::get('/{engineName}/config-fields', [EngineController::class, 'getConfigFields'])->name('config-fields');
            Route::get('/{engineName}/recommended-presets', [EngineController::class, 'getRecommendedPresets'])->name('recommended-presets');
            Route::post('/{engineName}/test-config', [EngineController::class, 'testWithConfig'])->name('test-config');
            Route::get('/{engineName}/info', [EngineController::class, 'show'])->name('info');
        });

        // Command Plugin management routes
        Route::prefix('plugins')->name('plugins.')->group(function () {
            Route::get('/{presetId?}', [PluginController::class, 'index'])->name('index')->where('presetId', '[0-9]+');
            Route::post('/copy-configurations', [PluginController::class, 'copyConfigurations'])->name('copy-configurations');

            Route::prefix('{pluginName}')->group(function () {
                Route::get('/{presetId?}', [PluginController::class, 'show'])->name('show')->where('presetId', '[0-9]+');
                Route::post('/toggle/{presetId?}', [PluginController::class, 'toggle'])->name('toggle')->where('presetId', '[0-9]+');
                Route::post('/update/{presetId?}', [PluginController::class, 'update'])->name('update')->where('presetId', '[0-9]+');
                Route::post('/reset/{presetId?}', [PluginController::class, 'reset'])->name('reset')->where('presetId', '[0-9]+');
            });
        });

        // Memory Management routes
        Route::prefix('memory')->name('memory.')->group(function () {
            Route::get('/', [MemoryController::class, 'index'])->name('index');
            Route::post('/', [MemoryController::class, 'store'])->name('store');
            Route::put('/{itemId}', [MemoryController::class, 'update'])->name('update');
            Route::delete('/{itemNumber}', [MemoryController::class, 'destroy'])->name('destroy');
            Route::post('/clear', [MemoryController::class, 'clear'])->name('clear');
            Route::post('/search', [MemoryController::class, 'search'])->name('search');
            Route::get('/export', [MemoryController::class, 'export'])->name('export');
            Route::post('/import', [MemoryController::class, 'import'])->name('import');
            Route::get('/stats', [MemoryController::class, 'stats'])->name('stats');
        });

        // Vector Memory Management routes
        Route::prefix('vector-memory')->name('vector-memory.')->group(function () {
            Route::get('/', [VectorMemoryController::class, 'index'])->name('index');
            Route::post('/', [VectorMemoryController::class, 'store'])->name('store');
            Route::put('/{memoryId}/importance', [VectorMemoryController::class, 'updateImportance'])->name('update-importance');
            Route::delete('/{memoryId}', [VectorMemoryController::class, 'destroy'])->name('destroy');
            Route::post('/clear', [VectorMemoryController::class, 'clear'])->name('clear');
            Route::post('/search', [VectorMemoryController::class, 'search'])->name('search');
            Route::get('/export', [VectorMemoryController::class, 'export'])->name('export');
            Route::post('/import', [VectorMemoryController::class, 'import'])->name('import');
            Route::get('/stats', [VectorMemoryController::class, 'stats'])->name('stats');
            Route::post('/purge-domain', [VectorMemoryController::class, 'purgeDomain'])->name('purge-domain');
        });

        // Document Management routes
        Route::prefix('documents')->name('documents.')->group(function () {
            Route::get('/', [FileController::class, 'index'])->name('index');
            Route::post('/', [FileController::class, 'store'])->name('store');
            Route::delete('/{fileId}', [FileController::class, 'destroy'])->name('destroy');
            Route::post('/search', [FileController::class, 'search'])->name('search');
            Route::post('/{fileId}/reprocess', [FileController::class, 'reprocess'])->name('reprocess');
            Route::get('/{fileId}/download', [FileController::class, 'download'])->name('download');
        });

        // Capabilities Management routes
        Route::prefix('capabilities')->name('capabilities.')->group(function () {
            // Index page — with optional preset selector (same pattern as plugins)
            Route::get('/{presetId?}', [PresetCapabilityController::class, 'index'])->name('index');
            // Reload capabilities JSON after preset switch
            Route::get('/{presetId}/data', [PresetCapabilityController::class, 'show'])->name('show');
            // Save config for a specific capability type
            Route::put('/{presetId}/{capability}', [PresetCapabilityController::class, 'update'])->name('update');
            // Test the current config
            Route::post('/{presetId}/{capability}/test', [PresetCapabilityController::class, 'test'])->name('test');
            // List available models for capabilities that support it (e.g. LLMs)
            Route::get('/{presetId}/{capability}/models', [PresetCapabilityController::class, 'models'])->name('models');
            Route::get('/{presetId}/{capability}/voices', [PresetCapabilityController::class, 'voices'])->name('voices');
            Route::get('/{presetId}/{capability}/auth', [PresetCapabilityController::class, 'authShow'])->name('auth.show');
            Route::post('/{presetId}/{capability}/auth', [PresetCapabilityController::class, 'authSubmit'])->name('auth.submit');
            Route::delete('/{presetId}/{capability}/auth', [PresetCapabilityController::class, 'authDestroy'])->name('auth.destroy');
        });

        // Skills Management routes
        Route::prefix('skills')->name('skills.')->group(function () {
            Route::get('/', [SkillController::class, 'index'])->name('index');
            Route::post('/', [SkillController::class, 'store'])->name('store');
            Route::post('/update', [SkillController::class, 'update'])->name('update');

            // Library (standard skills). Declared before /{number}; /{number} is
            // also constrained to digits so "library" can never be taken for a number.
            Route::get('/library', [SkillController::class, 'library'])->name('library');
            Route::post('/library/attach', [SkillController::class, 'attachLibrary'])->name('library.attach');
            Route::post('/library/refresh', [SkillController::class, 'refreshLibrary'])->name('library.refresh');

            Route::get('/{number}', [SkillController::class, 'show'])->name('show')->where('number', '[0-9]+');
            Route::post('/add-item', [SkillController::class, 'addItem'])->name('add-item');
            Route::post('/update-item', [SkillController::class, 'updateItem'])->name('update-item');
            Route::delete('/item', [SkillController::class, 'destroyItem'])->name('destroy-item');
            Route::delete('/{number}', [SkillController::class, 'destroy'])->name('destroy')->where('number', '[0-9]+');
        });

        // Known Sources Management routes
        Route::prefix('known-sources')->name('known-sources.')->group(function () {
            Route::get('/', [KnownSourceController::class, 'index'])->name('index');
            Route::post('/', [KnownSourceController::class, 'store'])->name('store');
            Route::post('/reorder', [KnownSourceController::class, 'reorder'])->name('reorder');
            Route::post('/pool', [KnownSourceController::class, 'poolStore'])->name('pool.store');
            Route::post('/pool/clear', [KnownSourceController::class, 'poolClear'])->name('pool.clear');
            Route::delete('/pool/{id}', [KnownSourceController::class, 'poolDestroy'])->name('pool.destroy');
            Route::put('/{id}', [KnownSourceController::class, 'update'])->name('update');
            Route::delete('/{id}', [KnownSourceController::class, 'destroy'])->name('destroy');
        });

        // Workspace Management routes
        Route::prefix('workspace')->name('workspace.')->group(function () {
            Route::get('/', [WorkspaceController::class, 'index'])  ->name('index');
            Route::post('/', [WorkspaceController::class, 'store'])  ->name('store');
            Route::put('/{key}', [WorkspaceController::class, 'update']) ->name('update');
            Route::delete('/{key}', [WorkspaceController::class, 'destroy'])->name('destroy');
            Route::post('/clear', [WorkspaceController::class, 'clear'])  ->name('clear');
        });

        // Goal Management routes
        Route::prefix('goals')->name('goals.')->group(function () {
            Route::get('/', [GoalController::class, 'index'])       ->name('index');
            Route::post('/', [GoalController::class, 'store'])       ->name('store');
            Route::get('/{number}', [GoalController::class, 'show'])        ->name('show');
            Route::post('/progress', [GoalController::class, 'storeProgress'])->name('progress');
            Route::patch('/{number}/status', [GoalController::class, 'setStatus'])   ->name('set-status');
            Route::delete('/{number}', [GoalController::class, 'destroy'])      ->name('destroy');
            Route::post('/clear', [GoalController::class, 'clear'])        ->name('clear');
        });

        // Agent Management routes
        Route::prefix('agents')->name('agents.')->group(function () {
            Route::get('/', [AgentController::class, 'index'])->name('index');
            Route::post('/', [AgentController::class, 'store'])->name('store');
            Route::get('/{id}', [AgentController::class, 'show'])->name('show');
            Route::put('/{id}', [AgentController::class, 'update'])->name('update');
            Route::delete('/{id}', [AgentController::class, 'destroy'])->name('destroy');
            Route::post('/{id}/clear', [AgentController::class, 'clear'])->name('agents.clear');

            // Roles
            Route::post('/{id}/roles', [AgentController::class, 'storeRole'])->name('roles.store');
            Route::put('/{id}/roles/{roleId}', [AgentController::class, 'updateRole'])->name('roles.update');
            Route::delete('/{id}/roles/{roleId}', [AgentController::class, 'destroyRole'])->name('roles.destroy');
        });

        // Agent Tasks (observation + manual control)
        Route::prefix('agent-tasks')->name('agent-tasks.')->group(function () {
            Route::get('/', [AgentTaskController::class, 'index'])->name('index');
            Route::post('/', [AgentTaskController::class, 'store'])->name('store');
            Route::patch('/{taskId}/status', [AgentTaskController::class, 'setStatus'])->name('set-status');
            Route::delete('/{taskId}', [AgentTaskController::class, 'destroy'])->name('destroy');
            Route::post('/clear', [AgentTaskController::class, 'clear'])->name('clear');
        });

        // Wake (temporal agency) management routes
        Route::prefix('wakes')->name('wakes.')->group(function () {
            Route::get('/', [WakeScheduleController::class, 'index'])->name('index');
            Route::post('/', [WakeScheduleController::class, 'store'])->name('store');
            Route::put('/{schedule}', [WakeScheduleController::class, 'update'])
                ->name('update')->where('schedule', '[0-9]+');
            Route::delete('/{schedule}', [WakeScheduleController::class, 'destroy'])
                ->name('destroy')->where('schedule', '[0-9]+');
        });

        // Token usage, cost and model prices
        Route::prefix('usage')->name('usage.')->group(function () {
            Route::get('/', [UsageController::class, 'index'])->name('index');
            Route::post('/prices', [UsageController::class, 'storePrice'])->name('prices.store');
            Route::put('/prices/{price}', [UsageController::class, 'updatePrice'])
                ->name('prices.update')->where('price', '[0-9]+');
            Route::delete('/prices/{price}', [UsageController::class, 'destroyPrice'])
                ->name('prices.destroy')->where('price', '[0-9]+');
        });

        // Person Memory Management routes
        Route::prefix('person-memory')->name('person-memory.')->group(function () {
            Route::get('/', [PersonController::class, 'index'])       ->name('index');
            Route::post('/fact', [PersonController::class, 'addFact'])     ->name('add-fact');
            Route::delete('/fact', [PersonController::class, 'deleteFact'])  ->name('delete-fact');
            Route::post('/forget', [PersonController::class, 'forgetPerson'])->name('forget');
            Route::post('/alias/add', [PersonController::class, 'addAlias'])    ->name('add-alias');
            Route::post('/alias/remove', [PersonController::class, 'removeAlias']) ->name('remove-alias');
            Route::post('/clear', [PersonController::class, 'clearAll'])    ->name('clear');
        });

        // Journal Management routes
        Route::prefix('journal')->name('journal.')->group(function () {
            Route::get('/', [JournalController::class, 'index'])->name('index');
            Route::post('/', [JournalController::class, 'store'])->name('store');
            Route::delete('/{entryId}', [JournalController::class, 'destroy'])->name('destroy');
            Route::post('/clear', [JournalController::class, 'clear'])->name('clear');
            Route::post('/search', [JournalController::class, 'search'])->name('search');
        });

        // Ontology Management routes
        Route::prefix('ontology')->name('ontology.')->group(function () {
            Route::get('/', [OntologyController::class, 'index'])       ->name('index');
            // Nodes
            Route::post('/nodes', [OntologyController::class, 'storeNode'])   ->name('node.store');
            Route::put('/nodes/{nodeId}', [OntologyController::class, 'updateNode'])  ->name('node.update');
            Route::delete('/nodes/{nodeId}', [OntologyController::class, 'destroyNode']) ->name('node.destroy');
            // Edges
            Route::post('/edges', [OntologyController::class, 'storeEdge'])   ->name('edge.store');
            Route::put('/edges/{edgeId}', [OntologyController::class, 'updateEdge'])  ->name('edge.update');
            Route::delete('/edges/{edgeId}', [OntologyController::class, 'destroyEdge']) ->name('edge.destroy');
            // Bulk
            Route::post('/clear', [OntologyController::class, 'clear'])       ->name('clear');
        });

        // Contract (metabolism) management routes
        Route::prefix('contracts')->name('contracts.')->group(function () {
            Route::get('/', [ContractController::class, 'index'])->name('index');
            Route::post('/', [ContractController::class, 'store'])->name('store');
            Route::delete('/{name}', [ContractController::class, 'destroy'])
                ->name('destroy')->where('name', '[a-zA-Z0-9_\-]+');

            // Lifecycle
            Route::post('/{name}/promote', [ContractController::class, 'promote'])
                ->name('promote')->where('name', '[a-zA-Z0-9_\-]+');
            Route::post('/{name}/suspend', [ContractController::class, 'suspend'])
                ->name('suspend')->where('name', '[a-zA-Z0-9_\-]+');
            Route::post('/{name}/resume', [ContractController::class, 'resume'])
                ->name('resume')->where('name', '[a-zA-Z0-9_\-]+');
            Route::post('/{name}/revoke', [ContractController::class, 'revoke'])
                ->name('revoke')->where('name', '[a-zA-Z0-9_\-]+');

            // Debug: tick the engine now (respects enablement + locks)
            Route::post('/tick/now', [ContractController::class, 'tick'])->name('tick');
        });

        // Behavior (adaptive behavior system) management routes
        Route::prefix('behavior')->name('behavior.')->group(function () {
            Route::get('/', [BehaviorController::class, 'index'])->name('index');
            Route::post('/', [BehaviorController::class, 'store'])->name('store');
            Route::delete('/{name}', [BehaviorController::class, 'destroy'])
                ->name('destroy')->where('name', '[a-zA-Z0-9_\-]+');

            // Lifecycle
            Route::post('/{name}/promote', [BehaviorController::class, 'promote'])
                ->name('promote')->where('name', '[a-zA-Z0-9_\-]+');
            Route::post('/{name}/retire', [BehaviorController::class, 'retire'])
                ->name('retire')->where('name', '[a-zA-Z0-9_\-]+');
            Route::post('/{name}/revoke', [BehaviorController::class, 'revoke'])
                ->name('revoke')->where('name', '[a-zA-Z0-9_\-]+');

            // Debug: run inactivity decay now (respects enablement + locks)
            Route::post('/decay/now', [BehaviorController::class, 'decay'])->name('decay');
        });


        if (config('sandbox.enabled', false)) {
            // Sandbox Management routes
            Route::prefix('sandboxes')->name('sandboxes.')->group(function () {
                Route::get('/', [SandboxController::class, 'index'])->name('index');
                Route::get('/list', [SandboxController::class, 'list'])->name('list');

                // Backends and SSH hosts — before the /{sandboxId} routes.
                Route::get('/backends', [SandboxBackendController::class, 'index'])->name('backends');
                Route::prefix('ssh-hosts')->name('ssh.')->group(function () {
                    Route::post('/scan', [SandboxBackendController::class, 'scan'])->name('scan');
                    Route::post('/', [SandboxBackendController::class, 'store'])->name('store');
                    Route::get('/{name}/setup', [SandboxBackendController::class, 'setup'])->name('setup');
                    Route::post('/{name}/check', [SandboxBackendController::class, 'check'])->name('check');
                    Route::post('/{name}/pin', [SandboxBackendController::class, 'pin'])->name('pin');
                    Route::post('/{name}/toggle', [SandboxBackendController::class, 'toggle'])->name('toggle');
                    Route::delete('/{name}', [SandboxBackendController::class, 'destroy'])->name('destroy');
                });
                Route::get('/config', [SandboxController::class, 'getConfig'])->name('config');
                Route::post('/', [SandboxController::class, 'store'])->name('store');
                Route::get('/{sandboxId}', [SandboxController::class, 'show'])->name('show');
                Route::post('/{sandboxId}/start', [SandboxController::class, 'start'])->name('start');
                Route::post('/{sandboxId}/stop', [SandboxController::class, 'stop'])->name('stop');
                Route::delete('/{sandboxId}', [SandboxController::class, 'destroy'])->name('destroy');
                Route::post('/{sandboxId}/reset', [SandboxController::class, 'reset'])->name('reset');
                Route::post('/{sandboxId}/execute-command', [SandboxController::class, 'executeCommand'])->name('execute-command');
                Route::post('/{sandboxId}/execute-code', [SandboxController::class, 'executeCode'])->name('execute-code');
                Route::post('/{sandboxId}/install-packages', [SandboxController::class, 'installPackages'])->name('install-packages');
                Route::post('/cleanup', [SandboxController::class, 'cleanup'])->name('cleanup');
                Route::get('/operation/{operationId}/status', [SandboxController::class, 'getOperationStatus'])->name('operation-status');
                Route::get('/supported-options', [SandboxController::class, 'getSupportedOptions'])->name('supported-options');
                Route::get('/operations/recent', [SandboxController::class, 'getRecentOperations'])->name('operations.recent');
                Route::post('/operations/clear', [SandboxController::class, 'clearOperations'])->name('operations.clear');
                Route::get('/operation/{operationId}/status', [SandboxController::class, 'getOperationStatus'])->name('operation-status');

                // Relations to presets
                Route::get('/{sandboxId}/presets', [PresetSandboxController::class, 'getPresetsForSandbox'])->name('presets');
                Route::delete('/{sandboxId}/cleanup-assignments', [PresetSandboxController::class, 'cleanupSandboxAssignments'])->name('cleanup-assignments');
                Route::post('/validate-assignments', [PresetSandboxController::class, 'validateAndCleanupAll'])->name('validate-assignments');
                Route::get('/assignment-stats', [PresetSandboxController::class, 'getStats'])->name('assignment-stats');

            });
        }
    });

});
