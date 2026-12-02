<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Services\Leave\AnnualEntitlementCreditService;
use App\Services\Leave\YearTransitionAuthority;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunNewHireEntitlementCredits extends Command
{
    protected $signature = 'leave:new-hire-credit';
    protected $description = 'Credit due HR-confirmed new-hire prorata awards (development only)';

    public function handle(AnnualEntitlementCreditService $credits): int
    {
        try {
            YearTransitionAuthority::assertDevelopment();
        } catch (DomainException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $year = (int) substr($today, 0, 4);
        if (! config('leave_automation.enabled') || (int) config('leave_automation.first_year') < 2027
            || $year < (int) config('leave_automation.first_year')) {
            $this->info('Automasi belum diaktifkan untuk tahun semasa.');
            return self::SUCCESS;
        }
        $actors = [];
        foreach (config('leave_automation.actor_ids', []) as $id) {
            try {
                YearTransitionAuthority::assertActor($id, 'annual_year_transition');
                $actors[] = $id;
            } catch (DomainException) {
                continue;
            }
        }
        if ($actors === []) {
            $this->error('Tiada identiti scheduler HR yang dibenarkan.');
            return self::FAILURE;
        }

        $counts = ['completed' => 0, 'replayed' => 0, 'deferred' => 0, 'failed' => 0];
        DB::table('leave_annual_entitlement_confirmations as confirmation')
            ->join('employees as employee', 'employee.id', '=', 'confirmation.employee_id')
            ->where('confirmation.leave_year', $year)->whereNotNull('confirmation.prorata_annual_units')
            ->where('confirmation.eligibility_effective_on', '<=', $today)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('leave_ledger_entries as ledger')
                ->whereColumn('ledger.annual_account_id', 'confirmation.annual_account_id')
                ->where('ledger.kind', 'annual_entitlement_credit'))
            ->select(['confirmation.id', 'confirmation.employee_id', 'employee.user_id'])
            ->chunkById(100, function ($rows) use ($credits, $actors, &$counts, $year): void {
                foreach ($rows as $row) {
                    $actor = collect($actors)->first(fn (int $id): bool => $id !== (int) $row->user_id);
                    try {
                        if ($actor === null) {
                            throw new DomainException('Tiada pegawai HR bebas daripada akaun sasaran.');
                        }
                        $result = $credits->creditNewHire($actor, (int) $row->id, true);
                        $counts[$result['replayed'] ? 'replayed' : 'completed']++;
                    } catch (DomainException $e) {
                        $counts['deferred']++;
                        $this->recordFailure((int) $row->id, $actor, $year, 'DEFERRED', $e->getMessage());
                    } catch (Throwable $e) {
                        $counts['failed']++;
                        report($e);
                        $this->recordFailure((int) $row->id, $actor, $year, 'FAILED', 'Ralat transaksi; semak log aplikasi.');
                    }
                }
            }, 'confirmation.id', 'id');
        $this->table(array_keys($counts), [array_values($counts)]);
        return $counts['failed'] || $counts['deferred'] ? self::FAILURE : self::SUCCESS;
    }

    private function recordFailure(int $id, ?int $actor, int $year, string $outcome, string $reason): void
    {
        try {
            $target = 'new_hire_entitlement:'.$id;
            $latest = AuditEvent::query()->where('action_code', 'hr.leave.new_hire_credit_attempt')
                ->where('target_ref', $target)->latest('id')->first();
            if ($latest !== null && $latest->outcome === $outcome && ($latest->metadata['reason_code'] ?? null) === $reason) {
                return;
            }
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'hr.leave.new_hire_credit_attempt',
                'target_ref' => $target, 'outcome' => $outcome,
                'metadata' => ['source' => 'new_hire_scheduler', 'reason_code' => $reason, 'year' => $year],
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
