<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NotificationAttemptBindingNullConstraintTest extends TestCase
{
    use DatabaseTransactions;

    public function test_routed_attempt_rejects_a_null_sender_identity(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'sender_identity_reference' => null,
        ]);
    }

    public function test_routed_attempt_rejects_a_blank_sender_identity(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'sender_identity_reference' => '   ',
        ]);
    }

    public function test_routed_attempt_rejects_a_null_credential_reference(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'credential_reference' => null,
            'route_context_kind' => 'main',
            'route_context_id' => '9c84d30c-2054-48e1-9f1f-58e76968c94f',
        ]);
    }

    public function test_routed_attempt_rejects_a_blank_credential_reference(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'credential_reference' => "\t",
        ]);
    }

    public function test_routed_attempt_rejects_a_null_route_context_kind(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'credential_reference' => 'credential.test',
            'route_context_kind' => null,
            'route_context_id' => '8dd87820-c026-4bcf-88f7-8752f827c83c',
        ]);
    }

    public function test_routed_attempt_rejects_a_null_route_context_id(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_context_kind' => 'main',
            'route_context_id' => null,
        ]);
    }

    public function test_routed_attempt_rejects_both_route_context_fields_missing(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_context_kind' => null,
            'route_context_id' => null,
        ]);
    }

    public function test_unrouted_attempt_rejects_non_null_sender_identity(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_reference' => null,
            'sender_identity_reference' => 'sender.test',
        ]);
    }

    public function test_unrouted_attempt_rejects_non_null_credential_reference(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_reference' => null,
            'credential_reference' => 'credential.test',
        ]);
    }

    public function test_unrouted_attempt_rejects_non_null_route_context(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_reference' => null,
            'route_context_kind' => 'provider',
            'route_context_id' => 'de3b9575-b291-45a1-9e1b-f8a67bc38be3',
        ]);
    }

    public function test_routed_attempt_rejects_an_unsupported_route_context_kind(): void
    {
        $this->expectException(QueryException::class);

        $this->insertAttempt([
            'route_context_kind' => 'unsupported',
        ]);
    }

    public function test_complete_routed_and_unrouted_attempt_bindings_are_accepted(): void
    {
        $this->insertAttempt([
            'route_reference' => null,
            'route_version' => null,
            'connection_reference' => null,
            'connection_version' => null,
            'credential_generation' => null,
            'credential_reference' => null,
            'sender_identity_reference' => null,
            'route_context_kind' => null,
            'route_context_id' => null,
        ]);

        $this->insertAttempt([
            'credential_reference' => 'credential.test',
            'route_context_kind' => 'provider',
            'route_context_id' => '5a6c2226-0c29-4a91-bbfb-fc00c765d271',
        ]);

        self::assertSame(2, DB::table('communication_notification_delivery_attempts')->count());
    }

    /** @param array<string, mixed> $overrides */
    private function insertAttempt(array $overrides = []): void
    {
        $deliveryId = (string) Str::uuid();
        $now = now();

        DB::table('communication_notification_deliveries')->insert([
            'id' => $deliveryId,
            'recipient_reference' => 'recipient.test',
            'purpose' => 'transactional',
            'channel' => 'email',
            'state' => 'pending',
            'idempotency_key' => 'null-constraint-delivery-'.$deliveryId,
            'revision' => 1,
            'actor_reference' => 'fixture.actor',
            'reason' => 'create isolated constraint fixture',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $attempt = [
            'id' => (string) Str::uuid(),
            'delivery_id' => $deliveryId,
            'sequence' => 1,
            'state' => 'prepared',
            'route_reference' => 'route.test',
            'route_version' => 1,
            'connection_reference' => 'connection.test',
            'connection_version' => 1,
            'credential_generation' => 1,
            'credential_reference' => 'credential.test',
            'sender_identity_reference' => 'sender.test',
            'route_context_kind' => 'main',
            'route_context_id' => '2a2de630-ab4a-4d24-97eb-f89579953eec',
            'idempotency_key' => 'null-constraint-attempt-'.$deliveryId,
            'attempt_reference' => 'attempt-'.$deliveryId,
            'revision' => 1,
            'actor_reference' => 'fixture.actor',
            'reason' => 'create isolated binding fixture',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('communication_notification_delivery_attempts')->insert([...$attempt, ...$overrides]);
    }
}
