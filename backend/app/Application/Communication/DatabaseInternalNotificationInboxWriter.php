<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Persists an exact In-app rendering only for a live, claimed In-app delivery. */
final readonly class DatabaseInternalNotificationInboxWriter
{
    public function persist(
        CanonicalIdentifier $delivery,
        CanonicalIdentifier $worker,
        RenderedMessage $message,
        CanonicalIdentifier $actor,
        string $reason,
    ): string {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Internal notification persistence requires its owning transaction.');
        }
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Internal notification persistence reason is unavailable.');
        }
        $this->assertMessage($message);
        $row = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
            ->lockForUpdate()->first();
        if ($row === null
            || DatabaseRow::string($row, 'channel') !== 'in_app'
            || DatabaseRow::string($row, 'purpose') !== $message->purpose
            || DatabaseRow::string($row, 'state') !== NotificationDeliveryState::Processing->value
            || DatabaseRow::nullableString($row, 'claimed_by') !== $worker->value
            || DatabaseRow::nullableString($row, 'claimed_until') === null
            || CarbonImmutable::parse(DatabaseRow::string($row, 'claimed_until'))->lessThanOrEqualTo(CarbonImmutable::now())
            || DatabaseRow::nullableString($row, 'source_occurrence_id') === null
            || DatabaseRow::nullableString($row, 'policy_version_id') === null
            || DatabaseRow::nullableString($row, 'recipient_eligibility_evidence_reference') === null
            || DatabaseRow::nullableString($row, 'recipient_context_kind') === null
            || DatabaseRow::nullableString($row, 'recipient_context_reference') === null) {
            throw new InvalidArgumentException('Claimed In-app notification delivery is unavailable.');
        }

        $identity = ['delivery_id' => $delivery->value];
        $contentDigest = hash('sha256', $message->content);
        $existing = DB::table('communication_notification_inbox_items')->where($identity)->lockForUpdate()->first();
        if ($existing !== null) {
            if (DatabaseRow::string($existing, 'recipient_reference') !== DatabaseRow::string($row, 'recipient_reference')
                || DatabaseRow::string($existing, 'recipient_context_kind') !== DatabaseRow::string($row, 'recipient_context_kind')
                || DatabaseRow::string($existing, 'recipient_context_reference') !== DatabaseRow::string($row, 'recipient_context_reference')
                || DatabaseRow::string($existing, 'recipient_eligibility_evidence_reference')
                    !== DatabaseRow::string($row, 'recipient_eligibility_evidence_reference')
                || DatabaseRow::string($existing, 'purpose') !== $message->purpose
                || DatabaseRow::string($existing, 'template_identity') !== $message->templateIdentity
                || DatabaseRow::integer($existing, 'template_version') !== $message->templateVersion
                || DatabaseRow::string($existing, 'language') !== $message->language
                || DatabaseRow::string($existing, 'content_format') !== $message->contentFormat
                || DatabaseRow::string($existing, 'content_digest') !== $contentDigest) {
                throw new InvalidArgumentException('Internal notification persistence replay conflicts.');
            }

            return DatabaseRow::string($existing, 'id');
        }

        $id = CanonicalIdentifier::generate();
        DB::table('communication_notification_inbox_items')->insert([
            'id' => $id->value,
            'delivery_id' => $delivery->value,
            'source_occurrence_id' => DatabaseRow::string($row, 'source_occurrence_id'),
            'policy_version_id' => DatabaseRow::string($row, 'policy_version_id'),
            'recipient_reference' => DatabaseRow::string($row, 'recipient_reference'),
            'recipient_context_kind' => DatabaseRow::string($row, 'recipient_context_kind'),
            'recipient_context_reference' => DatabaseRow::string($row, 'recipient_context_reference'),
            'recipient_eligibility_evidence_reference' => DatabaseRow::string($row, 'recipient_eligibility_evidence_reference'),
            'purpose' => $message->purpose,
            'template_identity' => $message->templateIdentity,
            'template_version' => $message->templateVersion,
            'language' => $message->language,
            'content_format' => $message->contentFormat,
            'content' => $message->content,
            'content_digest' => $contentDigest,
            'persisted_by' => $actor->value,
            'reason' => $reason,
            'persisted_at' => now('UTC'),
        ]);

        return $id->value;
    }

    private function assertMessage(RenderedMessage $message): void
    {
        foreach ([$message->templateIdentity, $message->language, $message->contentFormat] as $value) {
            if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
                || preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException('Internal notification message is unavailable.');
            }
        }
        if ($message->channel !== 'in_app' || $message->templateVersion < 1
            || $message->purpose === '' || trim($message->purpose) !== $message->purpose
            || mb_strlen($message->purpose) > 100 || $message->content === '') {
            throw new InvalidArgumentException('Internal notification message is unavailable.');
        }
    }
}
