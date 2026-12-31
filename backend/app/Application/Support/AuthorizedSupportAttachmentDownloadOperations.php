<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Enforces attachment lifecycle, exact ticket binding and current authority before retrieval. */
final readonly class AuthorizedSupportAttachmentDownloadOperations
{
    public function __construct(
        private SupportAttachmentLedger $attachments,
        private AuthorityChangeGuard $authority,
        private ObjectStorageRetrievalCoordinator $retrieval,
    ) {}

    public function retrieve(
        CanonicalIdentifier $attachment,
        CanonicalIdentifier $ticket,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageOperationResult {
        $request = $this->authorizedRequest($attachment, $ticket, $actor, $reason);
        $result = $this->retrieval->retrieve($request);
        $currentRequest = $this->authorizedRequest($attachment, $ticket, $actor, $reason);
        if ($currentRequest->reference->key() !== $request->reference->key()
            || $currentRequest->context->value !== $request->context->value) {
            throw new InvalidArgumentException('Support attachment is no longer available for download.');
        }

        return $result;
    }

    /** Returns integrity-checked bytes after the exact Support authority and lifecycle checks. */
    public function retrieveContent(
        CanonicalIdentifier $attachment,
        CanonicalIdentifier $ticket,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageRetrievedContent {
        $expectedDigest = null;
        $request = $this->authorizedRequest($attachment, $ticket, $actor, $reason, $expectedDigest);
        if ($expectedDigest === null) {
            throw new InvalidArgumentException('Support attachment content evidence is unavailable.');
        }
        $content = $this->retrieval->retrieveContent($request, $reason);
        try {
            $currentDigest = null;
            $currentRequest = $this->authorizedRequest($attachment, $ticket, $actor, $reason, $currentDigest);
            if ($currentRequest->reference->key() !== $request->reference->key()
                || $currentRequest->context->value !== $request->context->value
                || ! is_string($currentDigest) || ! hash_equals($expectedDigest, $currentDigest)
                || ! hash_equals($expectedDigest, 'sha256:'.$content->sha256)) {
                throw new InvalidArgumentException('Support attachment content no longer matches its available evidence.');
            }
        } catch (\Throwable $exception) {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
            throw $exception;
        }

        return $content;
    }

    private function authorizedRequest(
        CanonicalIdentifier $attachment,
        CanonicalIdentifier $ticket,
        CanonicalIdentifier $actor,
        string $reason,
        ?string &$expectedDigest = null,
    ): ObjectStorageAccessRequest {
        $binding = DB::transaction(function () use ($attachment, $ticket, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $before = $this->attachments->snapshot($attachment);
            if (($before['ticket_id'] ?? null) !== $ticket->value
                || ($before['state'] ?? null) !== SupportAttachmentState::Available->value) {
                throw new InvalidArgumentException('Support attachment is unavailable for download.');
            }
            $storageReference = $before['storage_reference'] ?? null;
            $contentDigest = $before['content_digest'] ?? null;
            if (! is_string($storageReference) || $storageReference === ''
                || ! is_string($contentDigest) || $contentDigest === '') {
                throw new InvalidArgumentException('Support attachment storage reference is unavailable.');
            }

            $this->authority->verify('support_attachments.download', $actor, $before, [
                ...$before,
                'record_family' => 'support',
                'record_type' => 'support_attachment',
                'ticket_id' => $ticket->value,
                'purpose' => 'support.attachment.download',
            ], $reason);

            return [$storageReference, $contentDigest];
        });
        [$storageReference, $expectedDigest] = $binding;

        return new ObjectStorageAccessRequest(
            ObjectStorageReference::fromKey($storageReference),
            $actor,
            $ticket,
            'support.attachment.download',
        );
    }
}
