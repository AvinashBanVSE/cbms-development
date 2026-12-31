<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationProviderRouteDispatchAdmission;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseNotificationProviderRouteDispatchAdmissionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_route_admission_rejects_a_missing_persisted_route(): void
    {
        DB::transaction(function (): void {
            try {
                (new DatabaseNotificationProviderRouteDispatchAdmission(new ProviderAdapterRegistry))
                    ->assertCurrent($this->snapshot());
                self::fail('A missing provider route was admitted for dispatch.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider route admission is unavailable.', $exception->getMessage());
            }
        });
    }

    /**
     * @return array{
     *     channel:string,purpose:string,route_reference:string,route_version:int,route_context_kind:string,
     *     route_context_id:string,connection_reference:string,connection_version:int,credential_reference:string,
     *     credential_generation:int,sender_identity_reference:string,adapter_identity:string,adapter_version:int
     * }
     */
    private function snapshot(): array
    {
        return [
            'channel' => 'email', 'purpose' => 'account.security',
            'route_reference' => CanonicalIdentifier::generate()->value, 'route_version' => 1,
            'route_context_kind' => 'main', 'route_context_id' => CanonicalIdentifier::generate()->value,
            'connection_reference' => CanonicalIdentifier::generate()->value, 'connection_version' => 1,
            'credential_reference' => 'credential.test', 'credential_generation' => 1,
            'sender_identity_reference' => 'sender.test', 'adapter_identity' => 'test.adapter', 'adapter_version' => 1,
        ];
    }
}
