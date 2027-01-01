<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Authorization\EffectiveGrant;
use App\Application\Configuration\ReferenceData\AuthenticatedReferenceDataChange;
use App\Application\Configuration\ReferenceData\ReferenceDataAdministrationOperations;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthenticatedReferenceDataChangeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_composed_stage_and_activation_recheck_main_portal_authority_and_publish_the_validated_snapshot(): void
    {
        $main = $this->mainPortal();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $main, 'configuration');
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::exactly(3))->method('businessGrant')->with(
            $actor, $session, 'synthetic-session-secret', 'configuration.update', $main,
        )->willReturn(new EffectiveGrant('direct', 'configuration-grant-fixture'));
        $safeguards = new class implements AuthorityChangeGuard
        {
            /** @var list<array{operation:string,after:array<string,mixed>}> */
            public array $calls = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor,
                array $before, array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls[] = ['operation' => $operation, 'after' => $after];
            }
        };
        $operations = new ReferenceDataAdministrationOperations($authorization, $safeguards);
        $request = CanonicalIdentifier::generate();
        $dataset = 'india.district';
        $batch = $operations->stageCsv($actor, $session, 'synthetic-session-secret', $dataset, 1,
            'official.dataset.release-1', "code,label\nS1,State One\n", 'stage authoritative district source');
        $snapshot = $operations->activate($actor, $session, 'synthetic-session-secret',
            CanonicalIdentifier::fromString($batch), $request, 'activate reviewed district source');
        $replay = $operations->activate($actor, $session, 'synthetic-session-secret',
            CanonicalIdentifier::fromString($batch), $request, 'activate reviewed district source');

        self::assertSame([
            'platform_reference_data.stage_import',
            'platform_reference_data.activate_snapshot',
            'platform_reference_data.activate_snapshot',
        ], array_column($safeguards->calls, 'operation'));
        self::assertSame(['source' => 'direct', 'reference' => 'configuration-grant-fixture'],
            $safeguards->calls[0]['after']['authority']);
        self::assertSame($request->value, $safeguards->calls[1]['after']['request_key']);
        self::assertSame($dataset, $snapshot->batch->dataset);
        self::assertSame(1, $snapshot->batch->version);
        self::assertSame($snapshot->activationReference, $replay->activationReference);
        self::assertSame('S1', $snapshot->batch->records[0]->code);
        self::assertSame(1, (int) DB::table('platform_reference_data_active_versions')
            ->where('dataset', $dataset)->value('version'));
    }

    public function test_malformed_activation_binding_fails_before_configuration_authority(): void
    {
        $main = $this->mainPortal();
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::never())->method('businessGrant');
        $safeguards = $this->createMock(AuthorityChangeGuard::class);
        $account = CanonicalIdentifier::generate();
        $guard = new AuthenticatedReferenceDataChange(
            $authorization,
            TrustedContext::fromVerifiedFacts($account, $account, 'main', $main, 'configuration'),
            CanonicalIdentifier::generate(), 'synthetic-session-secret', $safeguards,
        );

        try {
            DB::transaction(function () use ($guard, $account): void {
                SecurityChangeFence::acquire();
                $guard->verify('platform_reference_data.activate_snapshot', $account, [
                    'dataset' => 'india.district', 'version' => null, 'activation_reference' => null,
                ], [
                    'dataset' => 'india.district', 'version' => 1,
                    'batch_reference' => 'not-a-canonical-identifier', 'batch_digest' => str_repeat('c', 64),
                    'request_key' => CanonicalIdentifier::generate()->value,
                ], 'reject unbound activation');
            });
            self::fail('Reference-data activation accepted a malformed batch binding.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Reference-data activation authority binding is unavailable.', $exception->getMessage());
        }
    }

    public function test_denied_configuration_grant_leaves_no_staged_reference_data(): void
    {
        $main = $this->mainPortal();
        $account = CanonicalIdentifier::generate();
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::once())->method('businessGrant')
            ->willThrowException(new InvalidArgumentException('Configuration authority unavailable.'));
        $safeguards = $this->createMock(AuthorityChangeGuard::class);
        $safeguards->expects(self::never())->method('verify');
        $operations = new ReferenceDataAdministrationOperations($authorization, $safeguards);
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $main, 'configuration');

        try {
            $operations->stageCsv($actor, CanonicalIdentifier::generate(), 'synthetic-session-secret',
                'india.pin', 1, 'official.pin.release-1', "code,label\n000001,Synthetic PIN\n",
                'reject stage without configuration authority');
            self::fail('Reference-data staging succeeded without current configuration authority.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Configuration authority unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('platform_reference_data_import_batches')
            ->where('dataset', 'india.pin')->count());
    }

    public function test_activation_authority_denial_keeps_the_batch_staged_and_does_not_publish_a_version(): void
    {
        $main = $this->mainPortal();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $main, 'configuration');
        $grantCalls = 0;
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::exactly(2))->method('businessGrant')
            ->willReturnCallback(function () use (&$grantCalls): EffectiveGrant {
                ++$grantCalls;
                if ($grantCalls === 1) {
                    return new EffectiveGrant('direct', 'configuration-grant-fixture');
                }

                throw new InvalidArgumentException('Configuration authority unavailable.');
            });
        $safeguards = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor,
                array $before, array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                ++$this->calls;
            }
        };
        $operations = new ReferenceDataAdministrationOperations($authorization, $safeguards);
        $batch = $operations->stageCsv($actor, $session, 'synthetic-session-secret', 'india.pin', 1,
            'official.pin.release-1', "code,label\n000001,Synthetic PIN\n", 'stage reviewed PIN source');

        try {
            $operations->activate($actor, $session, 'synthetic-session-secret',
                CanonicalIdentifier::fromString($batch), CanonicalIdentifier::generate(),
                'activate reviewed PIN source');
            self::fail('Reference-data activation succeeded without current configuration authority.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Configuration authority unavailable.', $exception->getMessage());
        }

        self::assertSame(2, $grantCalls);
        self::assertSame(1, $safeguards->calls);
        self::assertDatabaseHas('platform_reference_data_import_batches', [
            'id' => $batch,
            'dataset' => 'india.pin',
            'version' => 1,
            'state' => 'staged',
        ]);
        self::assertSame(0, DB::table('platform_reference_data_activations')->count());
        self::assertSame(0, DB::table('platform_reference_data_active_versions')
            ->where('dataset', 'india.pin')->count());
    }

    private function mainPortal(): CanonicalIdentifier
    {
        $portal = CanonicalIdentifier::generate();
        $target = CanonicalIdentifier::generate();
        $ownershipSet = CanonicalIdentifier::generate();
        DB::table('installation_controls')->insert([
            'target_id' => $target->value, 'state' => 'installed', 'generation' => 1,
        ]);
        DB::table('ownership_sets')->insert([
            'id' => $ownershipSet->value, 'business_type' => 'main', 'business_id' => $portal->value,
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('main_portal_identity')->insert([
            'slot' => 1, 'id' => $portal->value, 'target_id' => $target->value,
            'ownership_set_id' => $ownershipSet->value, 'legal_name' => 'Portal',
            'legal_form' => 'Company', 'created_at' => now(),
        ]);

        return $portal;
    }
}
