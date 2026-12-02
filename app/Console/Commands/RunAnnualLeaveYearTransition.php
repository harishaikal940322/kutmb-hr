<?php

namespace App\Console\Commands;

use App\Services\Leave\AnnualLeaveYearTransitionService;
use DomainException;
use Illuminate\Console\Command;

class RunAnnualLeaveYearTransition extends Command
{
    protected $signature = 'leave:year-transition';
    protected $description = 'Process the current annual leave year transition and recover deferred employees (development only)';

    public function handle(AnnualLeaveYearTransitionService $service): int
    {
        try {
            $summary = $service->run();
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        $this->table(['Tahun penerima', 'Berjaya', 'Sudah selesai', 'Ditangguh', 'Gagal'], [[
            $summary['year'], $summary['completed'], $summary['already_completed'], $summary['deferred'], $summary['failed'],
        ]]);
        return $summary['deferred'] || $summary['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
