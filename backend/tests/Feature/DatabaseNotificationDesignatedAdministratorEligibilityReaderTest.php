<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationDesignatedAdministratorEligibilityReader;
use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class DatabaseNotificationDesignatedAdministratorEligibilityReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_exact_designation_does_not_fall_back_to_an_owner_or_other_administrator(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );

        self::assertNull($reader->designatedAdministrator(
            'organization', CanonicalIdentifier::generate()->value, 'support.communication',
            'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'provider', CanonicalIdentifier::generate()->value, 'support.communication',
            'current_authorized', null,
        ));
    }

    public function test_unknown_context_invalid_purpose_and_missing_event_time_are_ineligible(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );
        $scope = CanonicalIdentifier::generate()->value;

        self::assertNull($reader->designatedAdministrator(
            'main', $scope, 'support.communication', 'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'invalid purpose', 'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'support.communication', 'event', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'support.communication', 'unregistered_basis',
            CarbonImmutable::now('UTC'),
        ));
    }
}
