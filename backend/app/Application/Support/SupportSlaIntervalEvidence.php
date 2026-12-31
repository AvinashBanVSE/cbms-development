<?php

declare(strict_types=1);

namespace App\Application\Support;

use InvalidArgumentException;
use JsonException;

/** Normalized calendar and customer-wait intervals used by one SLA measurement. */
final readonly class SupportSlaIntervalEvidence
{
    /** @var list<SupportSlaInterval> */
    public array $countableIntervals;

    /** @var list<SupportSlaInterval> */
    public array $customerWaitIntervals;

    /** @param list<mixed> $countableIntervals @param list<mixed> $customerWaitIntervals */
    public function __construct(array $countableIntervals, array $customerWaitIntervals)
    {
        $this->countableIntervals = self::normalize($countableIntervals);
        $this->customerWaitIntervals = self::normalize($customerWaitIntervals);
    }

    /** @return array{countable:list<array{start_at:string,end_at:string}>,customer_wait:list<array{start_at:string,end_at:string}>} */
    public function toArray(): array
    {
        return [
            'countable' => self::serialize($this->countableIntervals),
            'customer_wait' => self::serialize($this->customerWaitIntervals),
        ];
    }

    public function canonicalJson(): string
    {
        try {
            return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Support SLA interval evidence is unavailable.', previous: $exception);
        }
    }

    public function digest(): string
    {
        return hash('sha256', $this->canonicalJson());
    }

    /** @param array<array-key,mixed> $intervals @return list<SupportSlaInterval> */
    private static function normalize(array $intervals): array
    {
        if (! array_is_list($intervals)) {
            throw new InvalidArgumentException('Support SLA interval evidence is unavailable.');
        }
        /** @var list<SupportSlaInterval> $validated */
        $validated = [];
        foreach ($intervals as $interval) {
            if (! $interval instanceof SupportSlaInterval) {
                throw new InvalidArgumentException('Support SLA interval evidence is unavailable.');
            }
            $validated[] = $interval;
        }

        usort($validated, static function (SupportSlaInterval $left, SupportSlaInterval $right): int {
            if ($left->start->equalTo($right->start)) {
                return 0;
            }

            return $left->start->lessThan($right->start) ? -1 : 1;
        });
        $normalized = [];
        foreach ($validated as $interval) {
            $lastIndex = count($normalized) - 1;
            $last = $normalized[$lastIndex] ?? null;
            if ($last === null || $interval->start->greaterThan($last->end)) {
                $normalized[] = $interval;

                continue;
            }

            $end = $interval->end->greaterThan($last->end) ? $interval->end : $last->end;
            $normalized[$lastIndex] = new SupportSlaInterval($last->start, $end);
        }

        return $normalized;
    }

    /** @param list<SupportSlaInterval> $intervals @return list<array{start_at:string,end_at:string}> */
    private static function serialize(array $intervals): array
    {
        return array_map(static fn (SupportSlaInterval $interval): array => [
            'start_at' => $interval->start->format('Y-m-d\TH:i:s.u\Z'),
            'end_at' => $interval->end->format('Y-m-d\TH:i:s.u\Z'),
        ], $intervals);
    }
}
