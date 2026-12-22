<?php

namespace Fleetbase\ExtendedServiceRates\Billing;

/**
 * One billing period, from start (included) to end (excluded), at midnight in the time zone of the
 * date it was asked for. Schedules: monthly, semimonthly (1st to 15th, 16th to month end), weekly
 * (from Monday) and biweekly (every two weeks, counted from the anchor date).
 */
final class BillingPeriod
{
    public readonly \DateTimeImmutable $start;

    public readonly \DateTimeImmutable $end;

    private function __construct(\DateTimeImmutable $start, \DateTimeImmutable $end)
    {
        // Date arithmetic keeps a clock time a skipped midnight shifted, so pin both again.
        $this->start = $start->setTime(0, 0);
        $this->end   = $end->setTime(0, 0);
    }

    public static function containing(\DateTimeImmutable $date, string $schedule = 'monthly', ?\DateTimeImmutable $anchor = null): self
    {
        $day   = $date->setTime(0, 0);
        $first = $day->modify('first day of this month');

        switch ($schedule) {
            case 'monthly':
                return new self($first, $first->modify('+1 month'));
            case 'semimonthly':
                $middle = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), 16);

                return $day < $middle ? new self($first, $middle) : new self($middle, $first->modify('+1 month'));
            case 'weekly':
                $monday = $day->modify('-' . ((int) $day->format('N') - 1) . ' days');

                return new self($monday, $monday->modify('+7 days'));
            case 'biweekly':
                if ($anchor === null) {
                    throw new \InvalidArgumentException('A biweekly period needs a start date.');
                }
                // Compare calendar days, so a clock change never shifts the boundary.
                $utc   = new \DateTimeZone('UTC');
                $since = (int) (new \DateTimeImmutable($anchor->format('Y-m-d'), $utc))
                    ->diff(new \DateTimeImmutable($day->format('Y-m-d'), $utc))->format('%r%a');
                $into  = (($since % 14) + 14) % 14;
                $start = $day->modify("-$into days");

                return new self($start, $start->modify('+14 days'));
            default:
                throw new \InvalidArgumentException("Unknown billing schedule: $schedule");
        }
    }
}
