<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationConsentEvaluator;
use App\Application\Communication\NotificationConsentFact;
use App\Application\Communication\NotificationConsentOperation;
use App\Application\Communication\NotificationConsentOutcome;
use App\Application\Communication\NotificationConsentPurposeContract;
use App\Application\Communication\NotificationConsentPurposeRegistry;
use App\Application\Communication\NotificationConsentScope;
use App\Application\Communication\RecoveryNoticePurposeContract;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationConsentEvaluatorTest extends TestCase
{
    public function test_exact_current_grant_satisfies_only_its_full_delivery_scope(): void
    {
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $this->grant('2026-12-01T00:00:00Z', '2027-01-01T00:00:00Z'),
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::ValidConsent, $evaluation->outcome);
        self::assertSame(['consent-evidence:1'], $evaluation->evidenceReferences);
    }

    public function test_missing_evidence_does_not_satisfy_required_consent(): void
    {
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::NoConsent, $evaluation->outcome);
    }

    public function test_exactly_scoped_consent_does_not_transfer_to_another_endpoint(): void
    {
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $this->grant('2026-12-01T00:00:00Z', '2027-01-01T00:00:00Z', endpoint: 'email:endpoint-old'),
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::ScopeMismatch, $evaluation->outcome);
    }

    public function test_applicable_broad_withdrawal_overrides_an_older_narrow_grant(): void
    {
        $withdrawal = new NotificationConsentFact(
            NotificationConsentOperation::Withdrawn,
            'account:1', 'main:1', null, null, null, null, null, null,
            CarbonImmutable::parse('2026-12-15T00:00:00Z'), null, 'source:withdrawal', 'consent-evidence:withdrawn',
        );
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $this->grant('2026-12-01T00:00:00Z', '2027-01-01T00:00:00Z'), $withdrawal,
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::Withdrawn, $evaluation->outcome);
        self::assertSame(['consent-evidence:withdrawn'], $evaluation->evidenceReferences);
    }

    public function test_new_grant_after_withdrawal_is_an_independent_current_fact(): void
    {
        $withdrawal = new NotificationConsentFact(
            NotificationConsentOperation::Withdrawn,
            'account:1', 'main:1', null, null, null, null, null, null,
            CarbonImmutable::parse('2026-12-15T00:00:00Z'), null, 'source:withdrawal', 'consent-evidence:withdrawn',
        );
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $withdrawal, $this->grant('2026-12-20T00:00:00Z', '2027-01-01T00:00:00Z', evidence: 'consent-evidence:renewed'),
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::ValidConsent, $evaluation->outcome);
        self::assertSame(['consent-evidence:renewed'], $evaluation->evidenceReferences);
    }

    public function test_expired_grant_is_not_current_even_when_worker_runs_late(): void
    {
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $this->grant('2026-12-01T00:00:00Z', '2026-12-10T00:00:00Z'),
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::Expired, $evaluation->outcome);
    }

    public function test_conflicting_evidence_at_the_same_effective_time_is_indeterminate(): void
    {
        $withdrawal = new NotificationConsentFact(
            NotificationConsentOperation::Withdrawn,
            'account:1', 'main:1', 'org:1', 'sender:1', 'purpose:1', 'email', 'endpoint:1', 'statement:1',
            CarbonImmutable::parse('2026-12-15T00:00:00Z'), null, 'source:withdrawal', 'consent-evidence:withdrawn',
        );
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            $this->requiredRegistry(), $this->scope(), [
                $this->grant('2026-12-15T00:00:00Z', '2027-01-01T00:00:00Z'), $withdrawal,
            ], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::Indeterminate, $evaluation->outcome);
    }

    public function test_not_required_requires_a_source_contract_with_independent_basis(): void
    {
        $evaluation = (new NotificationConsentEvaluator)->evaluate(
            NotificationConsentPurposeRegistry::builtIn(), new NotificationConsentScope(
                'account:1', 'main:1', 'org:1', 'sender:1', RecoveryNoticePurposeContract::PURPOSE,
                'email', 'endpoint:1', 'statement:1',
            ), [], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::NotRequired, $evaluation->outcome);
        self::assertSame(RecoveryNoticePurposeContract::PURPOSE, $evaluation->purpose);
        self::assertSame([
            'security.recovery_notice.contract.v1', RecoveryNoticePurposeContract::BASIS_IDENTITY,
        ], $evaluation->evidenceReferences);
    }

    public function test_not_required_contract_without_basis_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationConsentPurposeContract('account.security', false, 'purpose-contract:recovery');
    }

    public function test_unregistered_purpose_cannot_define_its_own_consent_basis(): void
    {
        $scope = new NotificationConsentScope(
            'account:1', 'main:1', 'org:1', 'sender:1', 'purpose:unregistered',
            'email', 'endpoint:1', 'statement:1',
        );
        $this->expectException(InvalidArgumentException::class);

        (new NotificationConsentEvaluator)->evaluate(
            NotificationConsentPurposeRegistry::builtIn(), $scope, [], CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );
    }

    public function test_duplicate_purpose_contracts_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationConsentPurposeRegistry([$this->requiredContract(), $this->requiredContract()]);
    }

    private function requiredContract(): NotificationConsentPurposeContract
    {
        return new NotificationConsentPurposeContract('purpose:1', true, 'purpose-contract:1');
    }

    private function requiredRegistry(): NotificationConsentPurposeRegistry
    {
        return new NotificationConsentPurposeRegistry([$this->requiredContract()]);
    }

    private function scope(): NotificationConsentScope
    {
        return new NotificationConsentScope(
            'account:1', 'main:1', 'org:1', 'sender:1', 'purpose:1', 'email', 'endpoint:1', 'statement:1',
        );
    }

    private function grant(string $effectiveAt, string $validUntil, string $endpoint = 'endpoint:1',
        string $evidence = 'consent-evidence:1'): NotificationConsentFact
    {
        return new NotificationConsentFact(
            NotificationConsentOperation::Granted,
            'account:1', 'main:1', 'org:1', 'sender:1', 'purpose:1', 'email', $endpoint, 'statement:1',
            CarbonImmutable::parse($effectiveAt), CarbonImmutable::parse($validUntil), 'source:consent', $evidence,
        );
    }
}
