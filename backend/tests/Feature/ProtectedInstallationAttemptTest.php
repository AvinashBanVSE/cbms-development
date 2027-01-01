<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\DomainTransactionBoundary;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Installation\HmacDeploymentSecretVerifier;
use App\Application\Installation\InstallationAttempt;
use App\Application\Installation\ProtectedConsoleAuthority;
use App\Application\Installation\ProtectedConsolePurpose;
use App\Application\Installation\ProtectedInstallationAttempt;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class ProtectedInstallationAttemptTest extends TestCase
{
    use DatabaseTransactions;

    private function attempt(bool $authorized = true): ProtectedInstallationAttempt
    {
        $authority = new class($authorized) implements ProtectedConsoleAuthority
        {
            public function __construct(private readonly bool $authorized) {}

            public function assertAuthorized(CanonicalIdentifier $target, ProtectedConsolePurpose $purpose): void
            {
                if (! $this->authorized || $purpose !== ProtectedConsolePurpose::MainPortalInstallation) {
                    throw new InvalidArgumentException('Protected installation authority unavailable.');
                }
            }
        };

        return new ProtectedInstallationAttempt(
            new DomainTransactionBoundary(new ExecutionTransaction(new EventRegistry)),
            new ExecutionTransaction(new EventRegistry),
            $authority,
            new HmacDeploymentSecretVerifier,
        );
    }

    private function openOwnerSetup(CanonicalIdentifier $target, InstallationAttempt $attempt): void
    {
        DB::table('installation_owner_setups')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'target_id' => $target->value,
            'secret_id' => $attempt->secretId,
            'generation' => $attempt->generation,
            'account_id' => CanonicalIdentifier::generate()->value,
            'fingerprint' => str_repeat('a', 64),
            'mode' => 'both_required',
            'session_verifier' => str_repeat('b', 64),
            'expires_at' => $attempt->expiresAt,
            'created_at' => now(),
        ]);
    }

    private function expiringAttempt(bool $alreadyExpired): array
    {
        $target = CanonicalIdentifier::generate();
        $secretId = CanonicalIdentifier::generate();
        $key = random_bytes(32);
        $now = CarbonImmutable::now();
        $issuedAt = $alreadyExpired ? $now->subSeconds(2) : $now;
        $expiresAt = $alreadyExpired ? $now->subSecond() : $now->addSecond();
        $secret = bin2hex(random_bytes(32));
        DB::table('installation_controls')->insert([
            'target_id' => $target->value, 'state' => 'preparing', 'generation' => 2,
            'operator_reference' => 'operator-1', 'created_at' => $issuedAt, 'updated_at' => $issuedAt,
        ]);
        DB::table('deployment_secrets')->insert([
            'id' => $secretId->value, 'target_id' => $target->value, 'generation' => 2,
            'operator_reference' => 'operator-1',
            'verifier_reference' => (new HmacDeploymentSecretVerifier)->issueVerifier($secret, $key),
            'state' => 'issued', 'issued_at' => $issuedAt, 'expires_at' => $expiresAt,
        ]);
        $attempt = new InstallationAttempt($target, $secretId->value, 2, $secret, $expiresAt);
        $setupAttempt = new InstallationAttempt($target, $secretId->value, 2, $secret, $now->addMinutes(5));
        $this->openOwnerSetup($target, $setupAttempt);

        return [$attempt, $key];
    }

    public function test_begin_issues_one_non_reversible_secret_and_records_non_secret_audit(): void
    {
        $target = CanonicalIdentifier::generate();
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', random_bytes(32));

        $beginAudit = DB::table('mandatory_audit')->where('context_key', $target->value)->where('event', 'installation.begin')->first();
        $this->assertSame($target->value, $attempt->target->value);
        $this->assertSame(64, strlen($attempt->secret));
        $this->assertSame('preparing', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $row = DB::table('deployment_secrets')->where('id', $attempt->secretId)->first();
        $this->assertNotNull($row);
        $this->assertNotSame($attempt->secret, $row->verifier_reference);
        $this->assertSame('issued', $row->state);
        $this->assertNotNull($beginAudit);
        $encodedFacts = $beginAudit->facts;
        if (! is_string($encodedFacts)) {
            self::fail('Installation audit facts must be stored as a string.');
        }
        $facts = json_decode($encodedFacts, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($facts)) {
            self::fail('Installation audit facts must decode to an array.');
        }
        $this->assertSame('authorized isolated test', $facts['reason'] ?? null);
    }

    public function test_duplicate_begin_and_unauthorized_begin_fail_closed(): void
    {
        $target = CanonicalIdentifier::generate();
        $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', random_bytes(32));

        try {
            $this->attempt()->begin($target, 'operator-1', 'duplicate', 'request-2', random_bytes(32));
            self::fail('A duplicate installation attempt must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $unauthorizedTarget = CanonicalIdentifier::generate();
        try {
            $this->attempt(false)->begin($unauthorizedTarget, 'operator-2', 'unauthorized', 'request-3', random_bytes(32));
            self::fail('An unauthorized installation attempt must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_installation_attempt_rejects_request_keys_over_the_execution_identity_limit(): void
    {
        try {
            $this->attempt()->begin(CanonicalIdentifier::generate(), 'operator-1', 'authorized isolated test',
                str_repeat('k', 151), random_bytes(32));
            self::fail('An oversized request key was accepted for installation execution.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_begin_rejects_malformed_utf8_and_control_bytes_before_persisting_attempt_evidence(): void
    {
        $target = CanonicalIdentifier::generate();
        foreach ([
            ['operator', "operator\nreference"],
            ['operator', "operator\xFFreference"],
            ['reason', "reason\rwith-break"],
            ['reason', "reason\x00with-nul"],
            ['reason', "reason\xFFinvalid-utf8"],
            ['request', "request\tkey"],
            ['request', "request\x00key"],
            ['request', "request\xFFkey"],
        ] as [$field, $value]) {
            $operator = $field === 'operator' ? $value : 'operator-1';
            $reason = $field === 'reason' ? $value : 'authorized isolated test';
            $requestKey = $field === 'request' ? $value : 'request-1';
            try {
                $this->attempt()->begin($target, $operator, $reason, $requestKey, random_bytes(32));
                self::fail('Malformed UTF-8 or control bytes were accepted in installation evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Installation reference is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, DB::table('installation_controls')->where('target_id', $target->value)->count());
        self::assertSame(0, DB::table('deployment_secrets')->where('target_id', $target->value)->count());
        self::assertSame(0, DB::table('mandatory_audit')->where('context_key', $target->value)->count());
    }

    public function test_begin_rejects_a_new_target_after_the_main_portal_singleton_exists(): void
    {
        $existingTarget = CanonicalIdentifier::generate();
        $existingPortal = CanonicalIdentifier::generate();
        $existingOwnership = CanonicalIdentifier::generate();
        $existingOwner = CanonicalIdentifier::generate();
        DB::table('installation_controls')->insert([
            'target_id' => $existingTarget->value, 'state' => 'uninitialized', 'generation' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('owner_masters')->insert([
            'id' => $existingOwner->value, 'owner_type' => 'individual', 'official_name' => 'Existing owner',
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ownership_sets')->insert([
            'id' => $existingOwnership->value, 'business_type' => 'main', 'business_id' => $existingPortal->value,
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ownership_links')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'set_id' => $existingOwnership->value,
            'owner_id' => $existingOwner->value, 'created_at' => now(),
        ]);
        DB::table('main_portal_identity')->insert([
            'slot' => 1, 'id' => $existingPortal->value, 'target_id' => $existingTarget->value,
            'ownership_set_id' => $existingOwnership->value, 'legal_name' => 'Existing legal name',
            'legal_form' => 'Private Limited', 'created_at' => now(),
        ]);

        $newTarget = CanonicalIdentifier::generate();
        try {
            $this->attempt()->begin($newTarget, 'operator-2', 'new installation', 'request-new-target', random_bytes(32));
            self::fail('A second installation attempt must be rejected after the Main Portal singleton exists.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Installation attempt is unavailable.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('installation_controls')->where('target_id', $newTarget->value)->count());
        $this->assertSame(0, DB::table('deployment_secrets')->where('target_id', $newTarget->value)->count());
        $audit = DB::table('mandatory_audit')->where('context_key', $newTarget->value)
            ->where('event', 'installation.begin')->first();
        $this->assertNotNull($audit);
        $facts = json_decode((string) $audit->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('unavailable', $facts['outcome'] ?? null);
        $this->assertSame('installed', $facts['state'] ?? null);
        $this->assertArrayNotHasKey('secret', $facts);
        $this->assertArrayNotHasKey('protected_key', $facts);
    }

    public function test_wrong_secret_revokes_after_five_attempts_and_blocks_target(): void
    {
        $target = CanonicalIdentifier::generate();
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', random_bytes(32));
        $this->openOwnerSetup($target, $attempt);
        $key = random_bytes(32);
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->attempt()->verify($target, 'operator-1', 'wrong-secret', $key);
                $this->fail('Invalid installation secret must be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('revoked', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        $this->assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertNotNull(DB::table('installation_controls')->where('target_id', $target->value)->value('blocked_until'));
        $setup = DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->sole();
        $this->assertNotNull($setup->closed_at);
        $this->assertNull($setup->session_verifier);
    }

    public function test_expiry_is_terminal_and_cleans_preparing_state(): void
    {
        [$attempt, $key] = $this->expiringAttempt(true);
        $target = $attempt->target;
        try {
            $this->attempt()->verify($target, 'operator-1', $attempt->secret, $key);
            self::fail('An expired installation secret must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('expired', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        $this->assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertNull(DB::table('installation_controls')->where('target_id', $target->value)->value('operator_reference'));
        $setup = DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->sole();
        $this->assertNotNull($setup->closed_at);
        $this->assertNull($setup->session_verifier);
    }

    public function test_valid_secret_can_be_verified_and_abort_cleans_only_preparing_attempt(): void
    {
        $target = CanonicalIdentifier::generate();
        $key = random_bytes(32);
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', $key);
        $verification = $this->attempt()->verify($target, 'operator-1', $attempt->secret, $key);
        $this->openOwnerSetup($target, $attempt);

        $this->assertSame($attempt->secretId, $verification->secretId);
        $this->assertSame($attempt->generation, $verification->generation);
        $auditCount = DB::table('mandatory_audit')->where('context_key', $target->value)->count();
        $this->attempt()->abort($target, 'operator-1', 'test cleanup', 'abort-request-1');
        $this->assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertSame('revoked', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        $this->assertNull(DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('verifier_reference'));
        $setup = DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->sole();
        $this->assertNotNull($setup->closed_at);
        $this->assertNull($setup->session_verifier);
        $this->assertSame($auditCount + 1, DB::table('mandatory_audit')->where('context_key', $target->value)->count());
        $abortAudit = DB::table('mandatory_audit')->where('context_key', $target->value)->where('event', 'installation.abort')->first();
        $this->assertNotNull($abortAudit);
        $encodedFacts = $abortAudit->facts;
        if (! is_string($encodedFacts)) {
            self::fail('Installation abort audit facts must be stored as a string.');
        }
        $facts = json_decode($encodedFacts, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($facts)) {
            self::fail('Installation abort audit facts must decode to an array.');
        }
        $this->assertSame('test cleanup', $facts['reason'] ?? null);
    }

    public function test_secret_verification_records_secret_free_success_and_rejected_outcomes(): void
    {
        $target = CanonicalIdentifier::generate();
        $key = random_bytes(32);
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', $key);

        try {
            $this->attempt()->verify($target, 'operator-1', 'wrong-secret', $key,
                'verify rejected secret', 'verify-request-1');
            self::fail('Invalid installation secret must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $rejected = DB::table('mandatory_audit')->where('context_key', $target->value)
            ->where('event', 'installation.verify')->where('attempt_id', '!=', $attempt->secretId)->first();
        $this->assertNotNull($rejected);
        $rejectedFacts = json_decode((string) $rejected->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('invalid', $rejectedFacts['outcome'] ?? null);
        $this->assertArrayNotHasKey('secret', $rejectedFacts);
        $this->assertArrayNotHasKey('protected_key', $rejectedFacts);

        $verification = $this->attempt()->verify($target, 'operator-1', $attempt->secret, $key,
            'verify accepted secret', 'verify-request-2');
        $this->assertSame($attempt->secretId, $verification->secretId);
        $accepted = DB::table('mandatory_audit')->where('context_key', $target->value)
            ->where('event', 'installation.verify')->get()->first(static function (object $audit): bool {
                $facts = json_decode((string) $audit->facts, true, 512, JSON_THROW_ON_ERROR);

                return is_array($facts) && ($facts['outcome'] ?? null) === 'verified';
            });
        $this->assertNotNull($accepted);
        $acceptedFacts = json_decode((string) $accepted->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('verified', $acceptedFacts['outcome'] ?? null);
        $this->assertSame($attempt->secretId, $acceptedFacts['secret_id'] ?? null);
        $this->assertArrayNotHasKey('secret', $acceptedFacts);
        $this->assertArrayNotHasKey('protected_key', $acceptedFacts);
    }

    public function test_expired_attempt_reconciliation_cleans_stale_preparing_state_without_installing(): void
    {
        [$attempt, $key] = $this->expiringAttempt(true);
        $target = $attempt->target;

        $this->attempt()->reconcileExpired($target, 'operator-1', 'expired test cleanup', 'reconcile-request-1');

        $this->assertSame('expired', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        $this->assertNull(DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('verifier_reference'));
        $this->assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertNull(DB::table('installation_controls')->where('target_id', $target->value)->value('operator_reference'));
        $this->assertSame(0, DB::table('main_portal_identity')->count());
        $setup = DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->sole();
        $this->assertNotNull($setup->closed_at);
        $this->assertNull($setup->session_verifier);
        $audit = DB::table('mandatory_audit')->where('context_key', $target->value)
            ->where('event', 'installation.reconcile-expired')->first();
        $this->assertNotNull($audit);
    }

    public function test_verification_rejects_secret_expiry_while_waiting_for_secret_lock(): void
    {
        [$attempt, $key] = $this->expiringAttempt(false);
        $target = $attempt->target;
        $this->waitPastDeploymentSecretExpiryAfterLock($target);

        try {
            $this->attempt()->verify($target, 'operator-1', $attempt->secret, $key, 'verify after expiry', 'verify-after-expiry');
            self::fail('An installation secret was verified after expiring during row-lock wait.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Installation secret verification failed.', $exception->getMessage());
        }

        self::assertSame('expired', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        self::assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        self::assertNotNull(DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->value('closed_at'));
    }

    public function test_expiry_reconciliation_succeeds_when_secret_expires_during_row_lock_wait(): void
    {
        [$attempt, $key] = $this->expiringAttempt(false);
        $target = $attempt->target;
        $this->waitPastDeploymentSecretExpiryAfterLock($target);

        $this->attempt()->reconcileExpired($target, 'operator-1', 'expiry during reconciliation', 'reconcile-after-expiry');

        self::assertSame('expired', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        self::assertSame('uninitialized', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        self::assertNotNull(DB::table('installation_owner_setups')->where('secret_id', $attempt->secretId)->value('closed_at'));
    }

    public function test_unexpired_attempt_cannot_be_reconciled_as_expired(): void
    {
        $target = CanonicalIdentifier::generate();
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', random_bytes(32));

        try {
            $this->attempt()->reconcileExpired($target, 'operator-1', 'premature cleanup', 'reconcile-request-1');
            self::fail('An unexpired installation attempt must not be reconciled.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Expired installation reconciliation is unavailable.', $exception->getMessage());
        }

        $this->assertSame('preparing', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertSame('issued', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));

        $audit = DB::table('mandatory_audit')->where('context_key', $target->value)
            ->where('event', 'installation.reconcile-expired')->first();
        $this->assertNotNull($audit);
        $facts = json_decode((string) $audit->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('unavailable', $facts['outcome'] ?? null);
        $this->assertSame('preparing', $facts['state'] ?? null);
        $this->assertSame('issued', $facts['secret_state'] ?? null);
        $this->assertArrayNotHasKey('secret', $facts);
        $this->assertArrayNotHasKey('protected_key', $facts);
    }

    private function waitPastDeploymentSecretExpiryAfterLock(CanonicalIdentifier $target): void
    {
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited, $target): void {
            $sql = strtolower(ltrim($query->sql));
            if (! $waited && str_starts_with($sql, 'select') && str_contains($sql, 'deployment_secrets')
                && in_array($target->value, $query->bindings, true)) {
                $waited = true;
                usleep(1_100_000);
            }
        });
    }

    public function test_abort_rejection_records_secret_free_audit_without_changing_the_attempt(): void
    {
        $target = CanonicalIdentifier::generate();
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', random_bytes(32));

        try {
            $this->attempt()->abort($target, 'different-operator', 'unauthorized cleanup', 'abort-request-1');
            self::fail('An abort by a different operator must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Installation abort is unavailable.', $exception->getMessage());
        }

        $this->assertSame('preparing', DB::table('installation_controls')->where('target_id', $target->value)->value('state'));
        $this->assertSame('issued', DB::table('deployment_secrets')->where('id', $attempt->secretId)->value('state'));
        $audit = DB::table('mandatory_audit')->where('context_key', $target->value)
            ->where('event', 'installation.abort')->first();
        $this->assertNotNull($audit);
        $facts = json_decode((string) $audit->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('unavailable', $facts['outcome'] ?? null);
        $this->assertSame('preparing', $facts['state'] ?? null);
        $this->assertArrayNotHasKey('secret', $facts);
        $this->assertArrayNotHasKey('protected_key', $facts);
    }

    public function test_protected_status_projection_contains_lifecycle_facts_without_secret_material(): void
    {
        $target = CanonicalIdentifier::generate();
        $key = random_bytes(32);
        $before = $this->attempt()->status($target);

        $this->assertSame('uninitialized', $before->state);
        $this->assertSame(0, $before->generation);
        $this->assertNull($before->secretState);
        $this->assertNull($before->expiresAt);
        $this->assertNull($before->blockedUntil);

        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', $key);
        $status = $this->attempt()->status($target);

        $this->assertSame('preparing', $status->state);
        $this->assertSame($attempt->generation, $status->generation);
        $this->assertSame('issued', $status->secretState);
        $this->assertSame($attempt->expiresAt->toIso8601String(), $status->expiresAt?->toIso8601String());
        $this->assertSame(0, $status->wrongAttempts);
        $this->assertNull($status->blockedUntil);
        self::assertObjectNotHasProperty('secret', $status);
        self::assertObjectNotHasProperty('verifierReference', $status);
    }

    public function test_status_projection_reports_wrong_attempts_and_terminal_cleanup(): void
    {
        $target = CanonicalIdentifier::generate();
        $key = random_bytes(32);
        $attempt = $this->attempt()->begin($target, 'operator-1', 'authorized isolated test', 'request-1', $key);

        try {
            $this->attempt()->verify($target, 'operator-1', 'wrong-secret', $key);
            self::fail('Invalid installation secret must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $failed = $this->attempt()->status($target);
        $this->assertSame('preparing', $failed->state);
        $this->assertSame('issued', $failed->secretState);
        $this->assertSame(1, $failed->wrongAttempts);
        $this->assertSame($attempt->generation, $failed->generation);

        $this->attempt()->abort($target, 'operator-1', 'test cleanup', 'abort-request-1');
        $aborted = $this->attempt()->status($target);
        $this->assertSame('uninitialized', $aborted->state);
        $this->assertSame('revoked', $aborted->secretState);
        $this->assertSame($attempt->generation, $aborted->generation);
        $this->assertSame($attempt->expiresAt->toIso8601String(), $aborted->expiresAt?->toIso8601String());
    }
}
