<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Exact recipient, account context, business/sender purpose and endpoint scope being evaluated. */
final readonly class NotificationConsentScope
{
    public function __construct(
        public string $recipientAccountReference,
        public string $accountContextReference,
        public string $businessContextReference,
        public string $senderIdentityReference,
        public string $purpose,
        public string $channel,
        public string $endpointReference,
        public string $statementVersion,
    ) {
        foreach ([$recipientAccountReference, $accountContextReference, $businessContextReference,
            $senderIdentityReference, $purpose, $channel, $endpointReference, $statementVersion] as $reference) {
            if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
                || preg_match('/[\r\n\x00]/', $reference) === 1) {
                throw new InvalidArgumentException('Notification consent scope is unavailable.');
            }
        }
    }
}
