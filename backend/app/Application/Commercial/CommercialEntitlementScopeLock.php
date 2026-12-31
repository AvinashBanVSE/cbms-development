<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;

/** Serializes commercial entitlement mutations for one subject and account. */
final class CommercialEntitlementScopeLock
{
    public static function acquire(string $subjectReference, string $commercialAccountReference): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'commercial-purchased-addon-entitlements:'.implode("\0", [
                $subjectReference,
                $commercialAccountReference,
            ]),
        ]);
    }
}
