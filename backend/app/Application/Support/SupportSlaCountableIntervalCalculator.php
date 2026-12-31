<?php

declare(strict_types=1);

namespace App\Application\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Calculates actual countable seconds and applies only explicitly enabled customer-wait pauses. */
final readonly class SupportSlaCountableIntervalCalculator
{
    /** @param list<mixed> $countableIntervals
     * @param  list<mixed>  $customerWaitIntervals
     */
    public function secondsForPolicy(
        SupportSlaThresholdPolicy $policy,
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $countableIntervals,
        array $customerWaitIntervals,
    ): int {
        $evidence = $this->intervalEvidence($start, $end, $countableIntervals, $customerWaitIntervals);

        return $this->secondsForEvidence($evidence, $policy->customerWaitPauses);
    }

    /** @param list<mixed> $countableIntervals @param list<mixed> $customerWaitIntervals */
    public function intervalEvidence(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $countableIntervals,
        array $customerWaitIntervals,
    ): SupportSlaIntervalEvidence {
        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('Support SLA interval bounds are unavailable.');
        }
        $period = new SupportSlaInterval($start, $end);

        return new SupportSlaIntervalEvidence(
            $this->union($this->clip($countableIntervals, $period)),
            $this->union($this->clip($customerWaitIntervals, $period)),
        );
    }

    public function secondsForEvidence(SupportSlaIntervalEvidence $evidence, bool $customerWaitPauses): int
    {
        $countable = $this->union($evidence->countableIntervals);
        if (! $customerWaitPauses || $countable === []) {
            return array_sum(array_map(static fn (SupportSlaInterval $interval): int => $interval->seconds(), $countable));
        }
        $excluded = [];
        $pauses = $this->union($evidence->customerWaitIntervals);
        foreach ($countable as $window) {
            foreach ($pauses as $pause) {
                $intersection = $window->intersection($pause);
                if ($intersection !== null) {
                    $excluded[] = $intersection;
                }
            }
        }

        return array_sum(array_map(static fn (SupportSlaInterval $interval): int => $interval->seconds(), $countable))
            - array_sum(array_map(static fn (SupportSlaInterval $interval): int => $interval->seconds(), $this->union($excluded)));
    }

    /** @param list<mixed> $countableIntervals
     * @param  list<mixed>  $customerWaitIntervals
     */
    public function secondsBetween(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $countableIntervals,
        array $customerWaitIntervals,
        bool $customerWaitPauses,
    ): int {
        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('Support SLA interval bounds are unavailable.');
        }
        return $this->secondsForEvidence(
            $this->intervalEvidence($start, $end, $countableIntervals, $customerWaitIntervals),
            $customerWaitPauses,
        );
    }

    /** @param list<mixed> $intervals
     * @return list<SupportSlaInterval>
     */
    private function clip(array $intervals, SupportSlaInterval $period): array
    {
        $result = [];
        foreach ($intervals as $interval) {
            if (! $interval instanceof SupportSlaInterval) {
                throw new InvalidArgumentException('Support SLA interval collection is unavailable.');
            }
            $intersection = $interval->intersection($period);
            if ($intersection !== null) {
                $result[] = $intersection;
            }
        }

        return $result;
    }

    /** @param list<SupportSlaInterval> $intervals
     * @return list<SupportSlaInterval>
     */
    private function union(array $intervals): array
    {
        usort($intervals, static function (SupportSlaInterval $left, SupportSlaInterval $right): int {
            if ($left->start->equalTo($right->start)) {
                return 0;
            }

            return $left->start->lessThan($right->start) ? -1 : 1;
        });
        $result = [];
        foreach ($intervals as $interval) {
            $last = $result[count($result) - 1] ?? null;
            if ($last === null || $interval->start->greaterThan($last->end)) {
                $result[] = $interval;

                continue;
            }
            $end = $interval->end->greaterThan($last->end) ? $interval->end : $last->end;
            $result[count($result) - 1] = new SupportSlaInterval($last->start, $end);
        }

        return $result;
    }
}
