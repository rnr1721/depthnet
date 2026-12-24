<?php

namespace App\Console\Commands;

use App\Services\Agent\Usage\PriceBook;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class UsageRecalculate extends Command
{
    protected $signature = 'usage:recalculate
        {--provider= : Only this provider (deepseek, claude…)}
        {--from= : Only calls from this date (YYYY-MM-DD)}';

    protected $description = 'Re-price recorded model calls with the current price table';

    public function handle(PriceBook $prices): int
    {
        $from    = $this->option('from') ? Carbon::parse($this->option('from'))->startOfDay() : null;
        $changed = $prices->recalculate($this->option('provider') ?: null, $from);

        $this->info("Re-priced calls: {$changed}");

        return self::SUCCESS;
    }
}
