<?php

namespace App\Services\Agent\Capabilities\Home;

use App\Contracts\Agent\Capabilities\CapabilityTesterInterface;
use App\Contracts\Agent\Capabilities\FrameSignatureInterface;
use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Models\AiPreset;
use Psr\Clock\ClockInterface;

/**
 * Five checks, each of which has failed in real life:
 *
 *   1. the hub answers and accepts the token
 *   2. every configured entity exists in the hub (renamed ones don't)
 *   3. every camera gives a frame
 *   4. frames decode here (GD without JPEG support decodes nothing, and
 *      "wait until the picture stops changing" then waits forever)
 *   5. the recorder is on, so history can be asked
 *
 * Stops after 1: nothing else can be checked without a connection.
 */
class HomeTester implements CapabilityTesterInterface
{
    public function __construct(
        protected HomeRegistry $registry,
        protected FrameSignatureInterface $frames,
        protected ClockInterface $clock,
    ) {
    }

    public function getCapability(): string
    {
        return HomeProviderInterface::CAPABILITY;
    }

    public function test(AiPreset $preset): array
    {
        if (!$this->registry->isAvailableForPreset($preset)) {
            return ['success' => false, 'message' => 'No active home configuration for this preset.'];
        }

        /** @var HomeProviderInterface $home */
        $home     = $this->registry->makeForPreset($preset);
        $settings = $home->settings();
        $passed   = [];
        $failed   = [];

        // 1. Connection.
        try {
            $info = $home->ping();
        } catch (HomeException $e) {
            return ['success' => false, 'message' => $e->getMessage() . '.'];
        }
        $passed[] = 'Home Assistant ' . $info->version . ($info->locationName ? " «{$info->locationName}»" : '');

        if ($settings->isEmpty()) {
            return [
                'success' => false,
                'message' => 'Connected (' . $passed[0] . '), but no cameras or sensors are configured.',
            ];
        }

        // 2. Entities.
        $frame = null;
        try {
            $states  = $home->states();
            $missing = array_values(array_diff($settings->entityIds(), array_keys($states)));
            $silent  = array_values(array_filter(
                $settings->entityIds(),
                fn (string $id) => isset($states[$id]) && $states[$id]->isUnknown(),
            ));

            if ($missing !== []) {
                $failed[] = 'not in Home Assistant: ' . implode(', ', $missing);
            } else {
                $passed[] = count($settings->entityIds()) . ' entities found'
                    . ($silent !== [] ? ' (unavailable now: ' . implode(', ', $silent) . ')' : '');
            }
        } catch (HomeException $e) {
            $failed[] = 'states: ' . $e->getMessage();
        }

        // 3. Cameras.
        if ($settings->cameras !== []) {
            $broken = [];
            foreach ($settings->cameras as $alias => $camera) {
                try {
                    $got   = $home->cameraImage($camera->entityId);
                    $frame ??= $got;
                } catch (HomeException $e) {
                    $broken[] = "{$alias} ({$e->getMessage()})";
                }
            }
            $total = count($settings->cameras);
            if ($broken === []) {
                $passed[] = "{$total}/{$total} cameras gave a frame";
            } else {
                $failed[] = 'no frame from ' . implode(', ', $broken);
            }

            // 4. Decoding.
            if ($frame !== null) {
                if ($this->frames->signature($frame->bytes) !== null) {
                    $passed[] = 'frames decode';
                } else {
                    $failed[] = "frames arrive ({$frame->mimeType}) but cannot be decoded here — "
                        . 'is GD built with JPEG support?';
                }
            }
        }

        // 5. History.
        if (!$info->has('recorder')) {
            $failed[] = 'the recorder integration is not loaded — no history';
        } elseif ($settings->sensors !== []) {
            $sensor = $settings->sensors[array_key_first($settings->sensors)];
            $now    = $this->clock->now();
            try {
                $home->history([$sensor->entityId], $now->modify('-1 hour'), $now);
                $passed[] = 'history available';
            } catch (HomeException $e) {
                $failed[] = 'history: ' . $e->getMessage();
            }
        }

        if ($failed === []) {
            return [
                'success' => true,
                'message' => 'All checks passed: ' . implode(' · ', $passed) . '.',
            ];
        }

        return [
            'success' => false,
            'message' => ucfirst(implode(' · ', $failed)) . '.'
                . ($passed !== [] ? ' Working: ' . implode(' · ', $passed) . '.' : ''),
        ];
    }
}
