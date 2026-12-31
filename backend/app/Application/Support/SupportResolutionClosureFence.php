<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;

/** Reads persisted Support review and investigation records that prohibit automatic closure. */
final readonly class SupportResolutionClosureFence
{
    public function blocksAutomaticClosure(CanonicalIdentifier $ticket): bool
    {
        if (DB::table('support_complaint_reviews')->where('ticket_id', $ticket->value)
            ->lockForUpdate()->first(['id']) !== null) {
            return true;
        }

        $links = DB::table('support_operational_ticket_links')->where('ticket_id', $ticket->value)
            ->lockForUpdate()->get(['operational_record_type', 'operational_record_id']);
        foreach ($links as $link) {
            if ($link->operational_record_type === 'major_incident'
                && DB::table('support_major_incidents')->where('id', $link->operational_record_id)
                    ->whereIn('state', ['reported', 'investigating', 'mitigated'])
                    ->lockForUpdate()->first(['id']) !== null) {
                return true;
            }
            if ($link->operational_record_type === 'support_problem'
                && DB::table('support_problems')->where('id', $link->operational_record_id)
                    ->whereIn('state', ['identified', 'investigating', 'known_error'])
                    ->lockForUpdate()->first(['id']) !== null) {
                return true;
            }
        }

        return false;
    }
}
