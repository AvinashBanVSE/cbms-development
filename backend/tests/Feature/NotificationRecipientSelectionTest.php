<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientSelectionTest extends TestCase
{
    public function test_selection_accepts_only_sorted_unique_candidates_for_its_exact_context(): void
    {
        $selection = new NotificationRecipientSelection($this->capability(), 'account.security', 'portal-1', [
            new NotificationRecipientCandidate('account:01', 'main', 'portal-1', 'eligibility:01'),
            new NotificationRecipientCandidate('account:02', 'main', 'portal-1', 'eligibility:02'),
        ]);

        self::assertCount(2, $selection->recipients);
    }

    public function test_selection_rejects_candidates_bound_to_another_context(): void
    {
        $this->expectExceptionMessage('Notification recipient selection is unavailable.');

        new NotificationRecipientSelection($this->capability(), 'account.security', 'portal-1', [
            new NotificationRecipientCandidate('account:01', 'main', 'portal-2', 'eligibility:01'),
        ]);
    }

    public function test_selection_rejects_unsorted_recipient_identity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRecipientSelection($this->capability(), 'account.security', 'portal-1', [
            new NotificationRecipientCandidate('account:02', 'main', 'portal-1', 'eligibility:02'),
            new NotificationRecipientCandidate('account:01', 'main', 'portal-1', 'eligibility:01'),
        ]);
    }

    public function test_selection_rejects_duplicate_recipient_identity(): void
    {
        $this->expectExceptionMessage('Notification recipient selection is unavailable.');

        $recipient = new NotificationRecipientCandidate('account:01', 'main', 'portal-1', 'eligibility:01');
        new NotificationRecipientSelection($this->capability(), 'account.security', 'portal-1', [
            $recipient, $recipient,
        ]);
    }

    public function test_selection_rejects_candidates_bound_to_another_context_kind(): void
    {
        $this->expectExceptionMessage('Notification recipient selection is unavailable.');

        new NotificationRecipientSelection($this->capability(), 'account.security', 'portal-1', [
            new NotificationRecipientCandidate('account:01', 'organization', 'portal-1', 'eligibility:01'),
        ]);
    }

    public function test_selection_purpose_must_match_its_registered_capability(): void
    {
        $this->expectExceptionMessage('Notification recipient selection is unavailable.');

        new NotificationRecipientSelection($this->capability(), 'account.recovery', 'portal-1', []);
    }

    private function capability(): NotificationRecipientCapabilityContract
    {
        return new NotificationRecipientCapabilityContract(
            'security.owner', 'specific_user', 'main', 'account.security',
            'current_authorization', 'owner_contact', 'current_authorized',
        );
    }
}
