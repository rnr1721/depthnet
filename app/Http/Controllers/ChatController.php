<?php

namespace App\Http\Controllers;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\Drawing\SelfImageServiceInterface;
use App\Contracts\Agent\Cleanup\PresetCleanupServiceInterface;
use App\Contracts\Agent\Models\EngineRegistryInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Agent\Orchestrator\AgentServiceInterface;
use App\Contracts\Agent\Orchestrator\AgentTaskServiceInterface;
use App\Contracts\Agent\PluginRegistryInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Contracts\Auth\AuthServiceInterface;
use App\Contracts\Chat\ChatExporterServiceInterface;
use App\Contracts\Chat\ChatFileAttachmentServiceInterface;
use App\Contracts\Chat\ChatServiceInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use App\Contracts\Chat\InputPoolServiceInterface;
use App\Contracts\Chat\PresetAccessServiceInterface;
use App\Contracts\Settings\OptionsServiceInterface;
use App\Contracts\Users\UserServiceInterface;
use App\Exceptions\PresetException;
use App\Http\Requests\Admin\Preset\UpdatePresetRequest;
use App\Http\Requests\Chat\ChatExportRequest;
use App\Http\Requests\Chat\SendMessageRequest;
use App\Http\Requests\Chat\UpdatePresetSettingsRequest;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ChatController extends Controller
{
    public function __construct(
        protected ChatServiceInterface $chatService,
        protected PresetServiceInterface $presetService,
        protected AuthServiceInterface $authService,
        protected LoggerInterface $logger,
        protected PresetAccessServiceInterface $presetAccess,
        protected AgentStatusServiceInterface $agentStatus,
        protected SelfImageServiceInterface $selfImages
    ) {
    }

    /**
     * Agent status for the UI. Admins get labels + timeline (plugin names, RAG
     * presets, voices); others only the state and timing.
     */
    protected function agentStatusFor(int $presetId): array
    {
        $user = $this->authService->getCurrentUser();

        // The agent's self-image rides along (a cache read), so a new one shows up live.
        return $this->agentStatus->get($presetId, (bool) ($user && $user->isAdmin()))
            + ['self_image' => $this->selfImageFor($presetId)];
    }

    /**
     * For the UI: picture URL (versioned) + caption + since, or null.
     */
    protected function selfImageFor(int $presetId): ?array
    {
        $summary = $this->selfImages->summary($presetId);
        if ($summary === null) {
            return null;
        }

        return $summary + [
            'url' => route('chat.self-image', ['presetId' => $presetId, 'v' => $summary['id']]),
        ];
    }

    /**
     * GET chat/status?preset_id= — cheap (one cache read), polled every ~2s
     * by the UI while the agent is working.
     */
    /**
     * POST chat/retry {preset_id} — admin: run a cycle now after a failure
     * (cancels a pending automatic retry).
     */
    public function retryCycle(Request $request, AgentJobServiceFactoryInterface $agentJobServiceFactory): JsonResponse
    {
        $preset  = $this->resolveAccessiblePreset($request);
        $service = $agentJobServiceFactory->make();

        $started = method_exists($service, 'retryNow')
            ? $service->retryNow($preset->getId())
            : $service->start($preset->getId(), true);

        return response()->json([
            'success'     => (bool) $started,
            'agentStatus' => $this->agentStatusFor($preset->getId()),
        ]);
    }

    public function getAgentStatus(Request $request): JsonResponse
    {
        $preset = $this->resolveAccessiblePreset($request);

        return response()->json($this->agentStatusFor($preset->getId()));
    }

    /**
     * Preset the current user may work with (see PresetAccessService):
     * admin — requested preset_id or default; others — default only, else 403.
     */
    protected function resolveAccessiblePreset(Request $request)
    {
        return $this->presetAccess->resolve((int) $request->input('preset_id', 0));
    }

    /**
     * Chat index page.
     */
    public function index(
        ChatExporterServiceInterface $chatExporterService,
        EngineRegistryInterface $engineRegistry,
        ChatStatusServiceInterface $chatStatusService,
        UserServiceInterface $userService,
        PluginRegistryInterface $pluginRegistry,
        AgentServiceInterface $agentService,
        ShortcodeManagerServiceInterface $shortcodeManager,
        OptionsServiceInterface $optionsService
    ) {
        $defaultPreset = $this->presetService->getDefaultPreset();
        $user          = $this->authService->getCurrentUser();
        $users         = $userService->getAllUsers();
        $toLabel       = __('To');

        $data = [
            'messages'           => [],
            'user'               => $user,
            'presetMetadata'     => $defaultPreset->metadata ?? [],
            'showAgentResults'   => $optionsService->get('agent_show_results', true),
            'showCommandResults' => $optionsService->get('agent_show_commands', true),
            'currentPresetId'    => $defaultPreset->getId(),
            'currentPreset'      => $defaultPreset ? [
                'id'                  => $defaultPreset->id,
                'name'                => $defaultPreset->name,
                'engine_name'         => $defaultPreset->engine_name,
                'engine_display_name' => $defaultPreset->engine_display_name ?? $defaultPreset->engine_name,
                'model'               => $defaultPreset->engine_config['model'] ?? null,
                'metadata'            => $defaultPreset->metadata ?? [],
                'self_image'          => $this->selfImageFor($defaultPreset->id),
            ] : null,
            'agents' => $agentService->getAgentsForChat()
        ];

        if ($user && $user->isAdmin()) {
            $availablePresets = $this->presetService->getActivePresets();

            $pluginRegistry->applyPreset($defaultPreset);
            $shortcodeManager->setDefaultShortcodes($defaultPreset);
            $placeholders = $shortcodeManager->getRegisteredShortcodes();
            $engines      = $engineRegistry->getAvailableEngines();

            // Build per-preset active status map: { presetId: bool }
            $presetActiveMap = [];
            foreach ($availablePresets as $preset) {
                $presetActiveMap[$preset->id] = $chatStatusService->getPresetStatus($preset->id);
            }

            $data = array_merge($data, [
                'availablePresets' => $availablePresets->map(fn ($preset) => [
                    'id'                      => $preset->id,
                    'is_spawned'               => $preset->is_spawned,
                    'parent_preset_id'        => $preset->parent_preset_id,
                    'name'                    => $preset->name,
                    'description'             => $preset->description,
                    'engine_name'             => $preset->engine_name,
                    'engine_display_name'     => $preset->engine_display_name ?? $preset->engine_name,
                    'is_default'              => $preset->is_default,
                    'model'                   => $preset->engine_config['model'] ?? null,
                    'metadata'                => $preset->metadata ?? [],
                    'preset_code'             => $preset->preset_code,
                    'rag_preset_id'           => $preset->rag_preset_id,
                    'voice_preset_id'         => $preset->voice_preset_id,
                    'cycle_prompt_preset_id'  => $preset->cycle_prompt_preset_id,
                    'voice_mp_commands'       => $preset->voice_mp_commands,
                    'chat_active'             => $presetActiveMap[$preset->id] ?? false,
                    'self_image'              => $this->selfImageFor($preset->id),
                ])->toArray(),
                // Legacy global flag: true if at least one preset is active
                'chatActive'    => $chatStatusService->getChatStatus(),
                'exportFormats' => array_values($chatExporterService->getAvailableFormats()),
                'engines'       => $engines,
                'placeholders'  => $placeholders,
            ]);
        }

        $data = array_merge($data, [
            'users'   => $users->map(fn ($user) => [
                'id'       => $user->id,
                'name'     => $user->name,
                'is_admin' => $user->is_admin ?? false,
            ])->toArray(),
            'toLabel' => $toLabel,
        ]);

        return Inertia::render('Chat/Index', $data);
    }

    /**
     * Send a message to the chat from the user.
     *
     * The message is sent to whichever preset is currently selected by the user.
     * The loop for that preset is started inside ChatService if needed.
     */
    public function sendMessage(
        SendMessageRequest $request,
        AuthServiceInterface $authService,
        ChatStatusServiceInterface $chatStatusService,
        ChatFileAttachmentServiceInterface $chatFileAttachmentService,
        InputPoolServiceInterface $inputPoolService
    ) {
        $user     = $authService->getCurrentUser();
        $preset   = $this->resolveAccessiblePreset($request);
        $presetId = $preset->getId();

        // May be empty when only files were sent (see SendMessageRequest).
        $content = (string) ($request->validated()['content'] ?? '');

        $files = $request->file('files', []);

        $attachmentResult = ['file_ids' => [], 'files' => [], 'images' => []];
        $photoResult = ['photos' => [], 'images' => []];

        $presetActive = $chatStatusService->getPresetStatus($presetId);
        $dispatch = !$presetActive;

        // Native vision attaches images to the message row itself. A pool that
        // only accumulates (no dispatch) creates no row yet — and pool items are
        // plain text — so there the image is described instead.
        $allowNative = $dispatch || !$inputPoolService->isEnabled($preset);

        if (!empty($files)) {
            $attachMode = $request->input('attach_mode', 'documents');

            // Non-admins can show files to the agent, but not write them into
            // the preset's documents / vector memory.
            if (!$user || !$user->isAdmin()) {
                $attachMode = 'chat';
            }

            if ($attachMode === 'chat') {
                $photoResult = $chatFileAttachmentService->describeForChat($files, $preset, $allowNative);
                if ($photoResult['annotation']) {
                    $content .= $photoResult['annotation'];
                }
            } else {
                $attachmentResult = $chatFileAttachmentService->process($files, $preset, $allowNative);
                if ($attachmentResult['annotation']) {
                    $content .= $attachmentResult['annotation'];
                }
            }
        }

        // Native-vision images must be on the row when it is created: the agent
        // job is dispatched inside sendUserMessage() and may build its context
        // before any later update() lands.
        $images = array_merge($photoResult['images'] ?? [], $attachmentResult['images'] ?? []);
        $createMeta = $images ? [VisionImageStore::META_KEY => $images] : [];

        // NOTE: pass the augmented $content (with annotations), not the raw validated one.
        $message = $this->chatService->sendUserMessage(
            $user,
            $presetId,
            $content,                       // was $request->validated()['content']
            $dispatch,
            $createMeta
        );

        // Metadata for the UI only (chips): stored doc attachments + in-chat photos.
        // Nothing the agent depends on goes here — see $createMeta above.
        $meta = $message->metadata ?? [];
        if (!empty($attachmentResult['file_ids'])) {
            $meta['attachments'] = $attachmentResult['files'];
        }
        if (!empty($photoResult['photos'])) {
            $meta['photos'] = $photoResult['photos']; // [{original_name, described, error?}]
        }
        if ($meta !== ($message->metadata ?? []) && $message->exists) {
            $message->update(['metadata' => $meta]);
        }

        // JSON for the chat UI (axios): no full Inertia reload of index() —
        // presets, plugins, agents, users — on every single message.
        if ($request->expectsJson()) {
            // Pool mode without dispatch: the input went to the pool and no
            // visible message was created (make(), not create()).
            $visible = $message->exists && $message->is_visible_to_user;

            return response()->json([
                'success'     => true,
                'message'     => $visible ? $message->fresh() : null,
                'pooled'      => !$message->exists,
                'agentStatus' => $this->agentStatusFor($presetId),
            ]);
        }

        return back();
    }

    /**
     * Clear the chat history for the currently selected preset.
     * Optionally clear additional data (memory, vector memory, workspace, etc.)
     * If clear_agent is true and the preset belongs to an agent, clears all agent presets.
     */
    public function clearHistory(
        Request $request,
        PresetCleanupServiceInterface $cleanupService,
        AgentTaskServiceInterface $agentTaskService
    ): JsonResponse|RedirectResponse {
        try {
            $presetId = (int) $request->input('preset_id', 0);

            if (!$presetId) {
                $currentPreset = $this->presetService->getDefaultPreset();
                $presetId      = $currentPreset->getId();
            } else {
                $currentPreset = $this->presetService->findById($presetId);
            }

            if (!$currentPreset) {
                return response()->json(['success' => false, 'message' => 'Preset not found'], 404);
            }

            $options = $request->all();
            $cleared = [];

            if ($request->boolean('clear_agent')) {
                $agent = $agentTaskService->findAgentForPreset($currentPreset);
                if ($agent) {
                    $agentCleared = $cleanupService->clearAgent($agent, $options);
                    foreach ($agentCleared as $presetName => $items) {
                        foreach ($items as $item) {
                            $cleared[] = "{$presetName}:{$item}";
                        }
                    }
                } else {
                    $cleared = $cleanupService->clearPreset($currentPreset, $options);
                }
            } else {
                $cleared = $cleanupService->clearPreset($currentPreset, $options);
            }

            if (empty($cleared)) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Nothing selected to clear'], 400);
                }
                return back()->withErrors(['error' => 'Nothing selected to clear']);
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Selected items cleared successfully',
                    'cleared' => $cleared,
                ]);
            }

            return back()->with('success', 'Selected items cleared successfully');

        } catch (\Exception $e) {
            $this->logger->error('Failed to clear chat history', [
                'error'     => $e->getMessage(),
                'preset_id' => $presetId ?? null,
            ]);

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to clear: ' . $e->getMessage()], 500);
            }

            return back()->withErrors(['error' => 'Failed to clear: ' . $e->getMessage()]);
        }
    }

    /**
     * Get new messages after a given message ID for the specified preset.
     */
    public function getNewMessages(Request $request, int $lastMessageId): JsonResponse
    {
        try {
            $limit  = min(max((int) $request->get('limit', 50), 1), 200);
            $preset = $this->resolveAccessiblePreset($request);

            $messages = $this->chatService->getNewMessages($preset->getId(), $lastMessageId, $limit);

            $response = [
                'messages'    => $messages,
                'agentStatus' => $this->agentStatusFor($preset->getId()),
            ];

            if (count($messages) > 0) {
                $preset->refresh();
                $response['presetMetadata'] = $preset->metadata ?? [];
            }

            return response()->json($response);

        } catch (HttpExceptionInterface $e) {
            throw $e; // 403/404 from resolveAccessiblePreset
        } catch (\Exception $e) {
            $this->logger->error('Error fetching new messages', ['error' => $e->getMessage()]);
            return response()->json(['messages' => []], 500);
        }
    }

    /**
     * Get paginated latest messages.
     */
    public function getLatestMessages(Request $request): JsonResponse
    {
        try {
            $perPage = min(max((int) $request->get('per_page', 30), 1), 100);
            $preset  = $this->resolveAccessiblePreset($request);

            $result = $this->chatService->getLatestMessagesWithPagination($preset->getId(), $perPage);

            return response()->json([
                'success'        => true,
                'messages'       => $result['messages'],
                'pagination'     => $result['pagination'],
                'presetMetadata' => $preset->metadata ?? [],
                'presetId'       => $preset->getId(),
                'agentStatus'    => $this->agentStatusFor($preset->getId()),
            ]);
        } catch (HttpExceptionInterface $e) {
            throw $e; // 403/404 from resolveAccessiblePreset
        } catch (\Exception $e) {
            $this->logger->error('Error fetching latest messages', ['error' => $e->getMessage()]);
            return response()->json([
                'success'  => false,
                'error'    => 'Failed to fetch messages',
                'messages' => [],
            ], 500);
        }
    }

    /**
     * Load older messages (any page).
     */
    public function loadOlderMessages(Request $request): JsonResponse
    {
        try {
            $page    = max(1, (int) $request->get('page', 1));
            $perPage = min(max((int) $request->get('per_page', 30), 1), 100);
            $preset  = $this->resolveAccessiblePreset($request);

            $result = $this->chatService->getMessagesPaginatedEnhanced($preset->getId(), $page, $perPage);

            return response()->json([
                'success'    => true,
                'messages'   => $result['messages'],
                'pagination' => $result['pagination'],
                'presetId'   => $preset->getId(),
            ]);
        } catch (HttpExceptionInterface $e) {
            throw $e; // 403/404 from resolveAccessiblePreset
        } catch (\Exception $e) {
            $this->logger->error('Error loading older messages', ['error' => $e->getMessage()]);
            return response()->json([
                'success'  => false,
                'error'    => 'Failed to load older messages',
                'messages' => [],
            ], 500);
        }
    }

    /**
     * Delete a specific message.
     */
    public function deleteMessage(int $messageId): RedirectResponse
    {
        $deleted = $this->chatService->deleteMessage($messageId);

        if ($deleted) {
            return back()->with('success', 'Message deleted successfully');
        }

        return back()->with('error', 'Message not found or could not be deleted');
    }

    /**
     * Update chat preset settings (toggle loop on/off for a specific preset).
     *
     * Request must include: preset_id (int), chat_active (bool).
     */
    public function updatePresetSettings(
        UpdatePresetSettingsRequest $request,
        AgentJobServiceFactoryInterface $agentJobServiceFactory
    ): RedirectResponse {
        try {
            $validated = $request->validated();

            $success = $agentJobServiceFactory->make()->updateModelSettings(
                $validated['preset_id'],
                $validated['chat_active']
            );

            if ($success) {
                return back()->with('success', 'Model settings updated successfully');
            }

            return back()->with('error', 'Failed to update model settings');

        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update chat settings: ' . $e->getMessage());
        }
    }

    /**
     * Update preset from chat page (stays on chat).
     */
    public function updatePreset(UpdatePresetRequest $request, int $id): JsonResponse
    {
        try {
            $this->presetService->updatePresetWithValidation($id, $request->validated());

            return response()->json(['success' => true, 'message' => 'Preset updated successfully']);

        } catch (PresetException $e) {
            return response()->json([
                'success' => false,
                'errors'  => ['engine_config' => $e->getMessage()],
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while updating the preset',
            ], 500);
        }
    }

    /**
     * Get current chat preset information.
     */
    public function getCurrentPreset(): JsonResponse
    {
        $preset = $this->presetService->getDefaultPreset();

        if (!$preset) {
            return response()->json(['success' => false, 'message' => 'No active preset found'], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                  => $preset->id,
                'name'                => $preset->name,
                'description'         => $preset->description,
                'engine_name'         => $preset->engine_name,
                'engine_display_name' => $preset->engine_display_name ?? $preset->engine_name,
                'model'               => $preset->engine_config['model'] ?? null,
                'is_active'           => $preset->is_active,
                'is_default'          => $preset->is_default,
            ],
        ]);
    }

    /**
     * Export chat history.
     */
    public function exportChat(ChatExportRequest $request, ChatExporterServiceInterface $chatExporterService): Response
    {
        $params        = $request->validated();
        $presetId      = (int) ($params['preset_id'] ?? 0);
        $currentPreset = $presetId
            ? $this->presetService->findById($presetId)
            : $this->presetService->getDefaultPreset();

        return $chatExporterService->export($params['format'], $currentPreset->getId());
    }

    /**
     * Get user list.
     */
    public function getUsers(UserServiceInterface $userService): JsonResponse
    {
        try {
            // Only what the chat needs (mentions). The full model could leak
            // email and other fields depending on $hidden.
            $users = $userService->getAllUsers()->map(fn ($user) => [
                'id'       => $user->id,
                'name'     => $user->name,
                'is_admin' => $user->is_admin ?? false,
            ])->values();

            return response()->json($users);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch users'], 500);
        }
    }

    /**
     * GET chat/image/{messageId}/{index} — an image the agent was shown
     * natively (Message::metadata['images'][index]).
     *
     * Same visibility as the message itself: PresetAccessService decides whether
     * the current user may see that preset (admins: any; others: the default
     * one) and throws 403/404 otherwise. The file name comes from the stored
     * reference and is validated by VisionImageStore, never from the URL.
     */
    public function showImage(int $messageId, int $index, VisionImageStore $imageStore): Response
    {
        $message = $this->chatService->find($messageId);
        if (!$message) {
            abort(404);
        }

        $this->presetAccess->resolve((int) $message->preset_id);

        $ref = VisionImageStore::refsFromMetadata($message->metadata)[$index] ?? null;
        $raw = $ref !== null ? $imageStore->rawFor((int) $message->preset_id, $ref) : null;

        if ($raw === null) {
            abort(404);
        }

        return response($raw['bytes'], 200, [
            'Content-Type'           => $raw['mime'],
            'Cache-Control'          => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Return the resolved system prompt for a specific message.
     * Admin only — system prompts contain internal agent configuration.
     *
     * Returns 404 when the message has no stored system prompt
     * (user/system/result messages, or messages created before this feature).
     */
    public function getSystemPrompt(int $messageId): JsonResponse
    {

        $message = $this->chatService->find($messageId);

        if (!$message) {
            return response()->json(['error' => 'Message not found'], 404);
        }

        if (empty($message->system_prompt)) {
            return response()->json(['error' => 'No system prompt stored for this message'], 404);
        }

        return response()->json([
            'message_id'    => $messageId,
            'system_prompt' => $message->system_prompt,
        ]);
    }

}
