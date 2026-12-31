<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationProviderRouteResolver;
use App\Application\Communication\NotificationProviderRouteDispatchAdmission;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\ProviderEmailSubmission;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseNotificationProviderRouteResolverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_route_resolution_fails_closed_when_no_active_exact_scope_route_exists(): void
    {
        $admission = new class implements NotificationProviderRouteDispatchAdmission {
            public function assertCurrent(array $snapshot, ?ProviderEmailSubmission $submission = null): void
            {
                throw new \RuntimeException('Route admission must not run when there are no persisted matching routes.');
            }
        };
        $resolver = new DatabaseNotificationProviderRouteResolver($admission);

        try {
            DB::transaction(fn () => $resolver->resolve(
                ProviderChannel::Email,
                'account.security',
                'customer',
                CanonicalIdentifier::generate(),
            ));
            self::fail('A missing provider route was selected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Eligible provider route is unavailable.', $exception->getMessage());
        }
    }

    public function test_route_resolution_requires_transaction_and_supported_channel(): void
    {
        $admission = new class implements NotificationProviderRouteDispatchAdmission {
            public function assertCurrent(array $snapshot, ?ProviderEmailSubmission $submission = null): void {}
        };
        $resolver = new DatabaseNotificationProviderRouteResolver($admission);
        try {
            $resolver->resolve(ProviderChannel::Email, 'account.security', 'main', CanonicalIdentifier::generate());
            self::fail('Route resolution ran outside its owning transaction.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Notification provider route is unavailable.', $exception->getMessage());
        }

        DB::transaction(function () use ($resolver): void {
            try {
                $resolver->resolve(ProviderChannel::Sms, 'account.security', 'main', CanonicalIdentifier::generate());
                self::fail('An unsupported provider channel was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider route is unavailable.', $exception->getMessage());
            }
        });
    }
}
