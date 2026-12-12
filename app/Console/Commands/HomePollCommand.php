<?php

namespace App\Console\Commands;

use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Models\PresetCapabilityConfig;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Events\HomePoller;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * Tell agents what changed in the house.
 *
 *   Scheduler (default, registered in routes/console.php): every minute.
 *   Supervisor, for lower latency: php artisan home:poll --loop --interval=15
 *
 * Use one or the other. Both together is safe with a lock-capable cache
 * (redis) — the per-preset lock prevents double delivery — but pointless.
 */
class HomePollCommand extends Command
{
    protected $signature = 'home:poll
        {--preset= : Only poll this preset id}
        {--loop : Keep polling until stopped (for supervisor)}
        {--interval=15 : Seconds between passes with --loop}
        {--reset : Drop the stored snapshot(s) and take a fresh baseline (nothing is replayed)}';

    protected $description = 'Detect changes of home sensors and deliver them to agents as events';

    private bool $stop = false;

    public function handle(HomePoller $poller, PresetServiceInterface $presets, LoggerInterface $logger): int
    {
        $loop     = (bool) $this->option('loop');
        $interval = max(5, (int) $this->option('interval'));

        if ($loop) {
            $this->trap([SIGTERM, SIGINT], function () {
                $this->stop = true;
            });
        }

        do {
            $started = microtime(true);

            foreach ($this->presetIds() as $presetId) {
                if ($this->stop) {
                    break;
                }

                $preset = $presets->findById($presetId);
                if (!$preset) {
                    continue;
                }

                try {
                    if ($this->option('reset')) {
                        $poller->reset($preset);
                        $this->line("preset #{$presetId}: snapshot reset");
                        continue;
                    }

                    $report = $poller->poll($preset);
                    if ($this->output->isVerbose() || $report->status !== 'skipped') {
                        $this->line("preset #{$presetId}: " . $report->summary());
                    }
                } catch (\Throwable $e) {
                    // One preset failing must not stop the others.
                    $logger->error('home:poll failed for preset', ['preset_id' => $presetId, 'error' => $e->getMessage()]);
                    $this->error("preset #{$presetId}: " . $e->getMessage());
                }
            }

            if ($loop && !$this->stop) {
                $sleep = $interval - (microtime(true) - $started);
                for ($t = 0; $t < $sleep && !$this->stop; $t += 0.5) {
                    usleep(500_000);
                }
            }
        } while ($loop && !$this->stop && !$this->option('reset'));

        return self::SUCCESS;
    }

    /**
     * Presets with an active home capability whose events are on. Re-read
     * every pass, so switching events needs no restart.
     *
     * @return int[]
     */
    private function presetIds(): array
    {
        $only = $this->option('preset');

        return PresetCapabilityConfig::query()
            ->forCapability(HomeProviderInterface::CAPABILITY)
            ->active()
            ->when($only, fn ($q) => $q->where('preset_id', (int) $only))
            ->get()
            ->filter(fn ($c) => $this->option('reset')
                || HomeSettings::fromConfig($c->config ?? [])->eventsMode !== HomeSettings::EVENTS_OFF)
            ->pluck('preset_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
