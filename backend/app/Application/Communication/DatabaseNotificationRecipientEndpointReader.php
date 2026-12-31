<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Reads only the account's current verified email identity; preference and consent remain separate. */
final readonly class DatabaseNotificationRecipientEndpointReader implements NotificationRecipientEndpointReader
{
    public function verifiedEmailFor(NotificationRecipientCandidate $candidate): ?NotificationRecipientEndpoint
    {
        try {
            $account = CanonicalIdentifier::fromString($candidate->reference);
        } catch (InvalidArgumentException) {
            return null;
        }

        $rows = DB::table('user_masters')->where('id', $account->value)
            ->where('email_verified', true)->get(['email']);
        if ($rows->count() !== 1 || ! is_string($rows->first()->email ?? null)
            || ! EmailEndpointValidator::accepts($rows->first()->email)) {
            return null;
        }

        $destination = $rows->first()->email;
        $key = (string) config('app.key', '');
        if ($key === '') {
            return null;
        }
        $fingerprint = hash_hmac(
            'sha256',
            "notification-email-endpoint:v1\0".$account->value."\0".strtolower($destination),
            $key,
        );

        return new NotificationRecipientEndpoint(
            $account->value,
            'email',
            'email-endpoint.'.$fingerprint,
            $destination,
        );
    }
}
