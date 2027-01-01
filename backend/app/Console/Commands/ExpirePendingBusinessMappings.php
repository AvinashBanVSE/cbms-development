<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\BusinessRelationships\PendingBusinessMappingExpiry;
use Illuminate\Console\Command;

/** Invokes one bounded pending-mapping expiry batch for an authorized scheduler or operator. */
final class ExpirePendingBusinessMappings extends Command
{
    protected $signature = 'business-mappings:expire {--batch=100 : Maximum pending mappings to expire in this run (1-250)}';

    protected $description = 'Expire due pending business mappings in one bounded batch';

    public function handle(PendingBusinessMappingExpiry $expiry): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if (! is_int($batch) || $batch < 1 || $batch > 250) {
            $this->error('The mapping expiry batch must be an integer from 1 through 250.');

            return self::FAILURE;
        }

        $expired = $expiry->expireDue($batch);
        $this->info("Expired {$expired} pending business mapping(s).");

        return self::SUCCESS;
    }
}
