<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority to one exact Support metrics scope and UTC window before aggregation. */
final readonly class AuthorizedSupportMetricsOperations
{
    public function __construct(
        private SupportMetricsReader $metrics,
        private AuthorityChangeGuard $authority,
    ) {}

    /** @return array<string,mixed> */
    public function snapshot(
        string $scopeReference,
        DateTimeInterface $from,
        DateTimeInterface $to,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        if ($scopeReference === '' || trim($scopeReference) !== $scopeReference
            || mb_strlen($scopeReference) > 150 || preg_match('/[\r\n\x00]/', $scopeReference) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support metrics request is unavailable.');
        }
        $fromAt = CarbonImmutable::instance($from)->utc();
        $toAt = CarbonImmutable::instance($to)->utc();
        if ($fromAt->greaterThanOrEqualTo($toAt)) {
            throw new InvalidArgumentException('Support metrics window is unavailable.');
        }
        $scope = [
            'record_family' => 'support',
            'record_type' => 'support_metrics',
            'scope_reference' => $scopeReference,
        ];
        return DB::transaction(function () use ($scopeReference, $fromAt, $toAt, $actor, $reason, $scope): array {
            SecurityChangeFence::acquire();
            $this->authority->verify('support_metrics.read', $actor, $scope, [
                ...$scope,
                'window_from' => $fromAt->toIso8601String(),
                'window_to' => $toAt->toIso8601String(),
                'timezone' => 'UTC',
            ], $reason);

            return $this->metrics->snapshot($scopeReference, $fromAt, $toAt);
        }, 3);
    }
}
