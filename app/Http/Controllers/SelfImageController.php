<?php

namespace App\Http\Controllers;

use App\Contracts\Agent\Drawing\SelfImageServiceInterface;
use App\Contracts\Chat\PresetAccessServiceInterface;
use App\Models\PresetSelfImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An agent's self-image in the chat UI.
 *
 * Anyone who may talk to the preset sees it. Nobody can set it here — only
 * the agent does, with its Agent tool. An admin can remove the current one
 * (moderation); the agent is told when it next looks.
 */
class SelfImageController extends Controller
{
    public function __construct(
        protected SelfImageServiceInterface $selfImages,
        protected PresetAccessServiceInterface $presetAccess,
    ) {
    }

    /**
     * GET chat/self-image/{presetId}?size=128&v=<id> — the current picture.
     * v (the self-image id) only busts caches; a stale v still gets the current one.
     */
    public function show(Request $request, int $presetId): Response
    {
        $preset = $this->presetAccess->resolve($presetId);
        $current = $this->selfImages->current($preset->getId());
        if ($current === null) {
            abort(404);
        }

        $size = $request->integer('size') ?: null;
        $picture = $this->selfImages->picture($current, $size);
        if ($picture === null) {
            abort(404);
        }

        return response($picture['bytes'], 200, [
            'Content-Type'           => $picture['mime'],
            'Cache-Control'          => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * DELETE chat/self-image/{presetId} — admin: take the current one down.
     */
    public function destroy(int $presetId): JsonResponse
    {
        $preset = $this->presetAccess->resolve($presetId);
        $removed = $this->selfImages->clear($preset->getId(), PresetSelfImage::ENDED_ADMIN);

        return response()->json(['success' => true, 'removed' => $removed]);
    }
}
