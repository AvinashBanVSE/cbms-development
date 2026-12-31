<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Bounded scheduler entry point for due resolutions; every mutation rechecks under the ticket lock. */
final readonly class SupportResolutionAutoClosureRunner
{
    public function __construct(
        private SupportResolutionAutoCloser $closer,
    ) {}

    /** Close eligible due tickets and return the number closed during this run. */
    public function run(
        CarbonImmutable $now,
        CanonicalIdentifier $schedulerActor,
        string $reason,
        int $batchSize = 100,
    ): int {
        if ($batchSize < 1 || $batchSize > 1000 || $reason === '' || trim($reason) !== $reason
            || mb_strlen($reason) > 500 || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support automatic closure run is unavailable.');
        }

        $now = $now->utc();
        $resolutionCutoff = $now->subDays(7);
        $afterId = '';
        $closed = 0;
        do {
            $ids = DB::table('support_tickets as ticket')
                ->where('ticket.state', SupportTicketState::Resolved->value)
                ->where('ticket.id', '>', $afterId)
                ->whereExists(function ($query) use ($resolutionCutoff): void {
                    $query->selectRaw('1')->from('support_ticket_history as resolution')
                        ->whereColumn('resolution.ticket_id', 'ticket.id')
                        ->where('resolution.from_state', SupportTicketState::InProgress->value)
                        ->where('resolution.to_state', SupportTicketState::Resolved->value)
                        ->where('resolution.recorded_at', '<=', $resolutionCutoff);
                })
                ->orderBy('ticket.id')->limit($batchSize)->pluck('ticket.id')->all();

            foreach ($ids as $id) {
                if (! is_string($id)) {
                    throw new InvalidArgumentException('Support automatic closure candidate is unavailable.');
                }
                $afterId = $id;
                $ticket = CanonicalIdentifier::fromString($id);
                if ($this->closer->closeIfDue(
                    $ticket, $now, $schedulerActor, $reason,
                ) !== null) {
                    $closed++;
                }
            }
        } while (count($ids) === $batchSize);

        return $closed;
    }
}
