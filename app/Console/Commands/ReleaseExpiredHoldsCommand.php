<?php

namespace App\Console\Commands;

use App\Services\TableMatrixService;
use Illuminate\Console\Command;

class ReleaseExpiredHoldsCommand extends Command
{
    protected $signature = 'reservations:release-expired-holds';

    protected $description = 'Release 15-minute reservation slot holds that have expired.';

    public function handle(TableMatrixService $matrixService): int
    {
        $released = $matrixService->releaseExpiredHolds();

        $this->info("Released {$released} expired reservation hold(s).");

        return self::SUCCESS;
    }
}
