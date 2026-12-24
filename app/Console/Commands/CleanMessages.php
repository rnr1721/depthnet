<?php

namespace App\Console\Commands;

use App\Models\AiPreset;
use App\Services\Chat\MessageCleaner;
use Illuminate\Console\Command;

/**
 * Apply every preset's "old messages" setting. Scheduled hourly; safe to run
 * by hand, --dry-run only counts.
 */
class CleanMessages extends Command
{
    protected $signature = 'messages:clean
        {--preset= : Only this preset id}
        {--dry-run : Only show how many messages would be affected}';

    protected $description = 'Drop stored prompts from, or delete, old messages of presets that ask for it';

    public function handle(MessageCleaner $cleaner): int
    {
        $dryRun  = (bool) $this->option('dry-run');
        $failed  = false;
        $presets = AiPreset::query()
            ->where('message_cleanup', '!=', MessageCleaner::KEEP)
            ->when($this->option('preset'), fn ($q, $id) => $q->where('id', (int) $id))
            ->get();

        foreach ($presets as $preset) {
            try {
                $result = $cleaner->clean($preset, $dryRun);
            } catch (\Throwable $e) {
                // One preset must not stop the others
                report($e);
                $this->error("#{$preset->id} {$preset->name}: {$e->getMessage()}");
                $failed = true;
                continue;
            }

            $what = $result['mode'] === MessageCleaner::DELETE ? 'messages deleted' : 'prompts cleared';
            $this->line("#{$preset->id} {$preset->name}: {$result['affected']} {$what}" . ($dryRun ? ' (dry run, nothing changed)' : ''));
        }

        if ($presets->isEmpty()) {
            $this->line('No preset asks for cleanup.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
