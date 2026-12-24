<?php

namespace App\Services\Agent\Usage;

/**
 * Peak hours of a provider: weekly windows in the provider's timezone, minus
 * exception dates (public holidays), with one multiplier for all prices.
 *
 * A window includes its start and excludes its end. "22:00–02:00" crosses
 * midnight and belongs to the day it started on.
 */
final class PeakSchedule
{
    /**
     * @param int[]                               $days    ISO weekdays, 1 = Monday
     * @param array<int, array{0:string,1:string}> $windows "HH:MM" pairs
     * @param string[]                            $except  "YYYY-MM-DD"
     */
    private function __construct(
        private readonly \DateTimeZone $timezone,
        private readonly array $days,
        private readonly array $windows,
        private readonly array $except,
        public readonly float $multiplier,
    ) {
    }

    public static function fromArray(?array $data): ?self
    {
        if (empty($data['windows']) || !isset($data['multiplier'])) {
            return null;
        }

        return new self(
            new \DateTimeZone($data['timezone'] ?? 'UTC'),
            array_map('intval', $data['days'] ?? [1, 2, 3, 4, 5, 6, 7]),
            $data['windows'],
            $data['except'] ?? [],
            (float) $data['multiplier'],
        );
    }

    public function isPeak(\DateTimeInterface $at): bool
    {
        $local     = \DateTimeImmutable::createFromInterface($at)->setTimezone($this->timezone);
        $time      = $local->format('H:i');
        $yesterday = $local->modify('-1 day');

        foreach ($this->windows as [$from, $to]) {
            if ($from < $to) {
                if ($time >= $from && $time < $to && $this->isPeakDay($local)) {
                    return true;
                }
                continue;
            }

            // Crosses midnight (or runs to 00:00)
            if (($time >= $from && $this->isPeakDay($local))
                || ($time < $to && $this->isPeakDay($yesterday))) {
                return true;
            }
        }

        return false;
    }

    private function isPeakDay(\DateTimeImmutable $day): bool
    {
        return in_array((int) $day->format('N'), $this->days, true)
            && !in_array($day->format('Y-m-d'), $this->except, true);
    }
}
