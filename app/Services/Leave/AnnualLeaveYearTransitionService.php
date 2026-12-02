<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** TB-Q03: each employee is an independent atomic transition, never a global rollover. */
class AnnualLeaveYearTransitionService
{
    public function __construct(
        private readonly AnnualLeaveYearCloseService $close,
        private readonly AnnualEntitlementCreditService $credit,
        private readonly TabungCapacity $capacity,
    ) {}

    public function assertEnabled(): void
    {
        if (! app()->environment(['local', 'testing']) || ! app()->runningInConsole()
            || ! config('leave_automation.enabled') || DB::connection()->getDriverName() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'kutmb_hr_dev') {
            throw new DomainException('Automasi hanya untuk pangkalan data development yang disahkan dan diaktifkan.');
        }
        if ((int) config('leave_automation.first_year') < 2027) {
            throw new DomainException('Tetapkan tahun mula automasi (2027 atau selepasnya).');
        }
        if ($this->actorIds() === []) {
            throw new DomainException('Konfigurasikan ID pegawai HR aktif dengan kedua-dua kebenaran posting.');
        }
    }

    private function actorIds(): array
    {
        return array_values(array_filter(config('leave_automation.actor_ids', []), function (int $id): bool {
            $actor = User::query()->find($id);
            return $actor !== null && $actor->status === 'ACTIVE' && $actor->username !== null
                && $actor->can('leave.year-end.post') && $actor->can('leave.entitlement.credit');
        }));
    }

    public function run(): array
    {
        $this->assertEnabled();
        $year = (int) now('Asia/Kuala_Lumpur')->year;
        $boundary = sprintf('%04d-01-01', $year);
        $summary = ['year' => $year, 'completed' => 0, 'already_completed' => 0, 'deferred' => 0, 'failed' => 0];
        if ($year < (int) config('leave_automation.first_year')) {
            return $summary;
        }
        DB::table('employees')->where('service_start', '<=', $boundary)
            ->where(fn ($query) => $query->whereNull('service_end')->orWhere('service_end', '>=', $boundary))
            ->select('id')->chunkById(100, function ($employees) use ($year, &$summary): void {
                foreach ($employees as $employee) {
                    try {
                        $status = $this->transition((int) $employee->id, $year);
                        $summary[$status]++;
                    } catch (DomainException $exception) {
                        $summary['deferred']++;
                        $this->recordFailure((int) $employee->id, $year, 'DEFERRED', $exception->getMessage());
                    } catch (Throwable $exception) {
                        $summary['failed']++;
                        report($exception);
                        $this->recordFailure((int) $employee->id, $year, 'FAILED', 'Ralat transaksi; semak log aplikasi.');
                    }
                }
            });

        return $summary;
    }

    private function transition(int $employeeId, int $year): string
    {
        return DB::transaction(function () use ($employeeId, $year): string {
            $boundary = sprintf('%04d-01-01', $year);
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            if ($employee === null || $employee->service_start > $boundary
                || ($employee->service_end !== null && $employee->service_end < $boundary)
                || $year !== (int) now('Asia/Kuala_Lumpur')->year) {
                throw new DomainException('Tempoh perkhidmatan atau tahun berubah.');
            }
            $accounts = DB::table('leave_annual_accounts')->where('employee_id', $employeeId)
                ->whereIn('leave_year', [$year - 1, $year])->orderBy('id')->lockForUpdate()->get()->keyBy('leave_year');
            $previous = $accounts->get($year - 1);
            $next = $accounts->get($year);
            $tabung = DB::table('leave_tabung_accounts')->where('employee_id', $employeeId)->lockForUpdate()->first();
            $opening = $employee->service_start === $boundary;
            if ($next === null || $tabung === null || (! $opening && $previous === null)) {
                throw new DomainException('Akaun AL atau Tabung belum lengkap.');
            }
            if ($opening && $previous !== null) {
                throw new DomainException('Pekerja baharu mempunyai akaun tahun terdahulu; semakan HR diperlukan.');
            }
            $confirmation = DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id', $next->id)->lockForUpdate()->first();
            $cap = $this->capacity->confirmedCapAt($employeeId, $year, $boundary);
            if ($confirmation === null || $cap === null || (int) $confirmation->employee_id !== $employeeId
                || (int) $confirmation->leave_year !== $year || (int) $confirmation->confirmed_half_day_units < 1) {
                throw new DomainException('Kelayakan AL atau kadar penuh Tabung pada 1 Januari belum disahkan.');
            }
            $credit = DB::table('leave_ledger_entries')->where('annual_account_id', $next->id)
                ->where('kind', 'annual_entitlement_credit')->get();
            if ($credit->count() > 1 || ($credit->count() === 1 && ((int) $credit->first()->signed_half_day_units !== (int) $confirmation->confirmed_half_day_units
                || $credit->first()->operation_key !== 'annual-credit:'.$next->id.':'.$year))) {
                throw new DomainException('Rekod kredit sedia ada tidak sepadan dengan pengesahan.');
            }
            $closed = $previous === null ? null : DB::table('leave_annual_year_closes')->where('annual_account_id', $previous->id)->first();
            if ($closed !== null && ((int) $closed->employee_id !== $employeeId || (int) $closed->next_annual_account_id !== (int) $next->id
                || (int) $closed->tabung_account_id !== (int) $tabung->id || (int) $closed->leave_year !== $year - 1)) {
                throw new DomainException('Rekod penutupan sedia ada tidak konsisten.');
            }
            if ($credit->isNotEmpty() && DB::table('leave_annual_commitments')->where('annual_account_id', $next->id)->where('status', 'COMMITTED')->exists()) {
                throw new DomainException('Kredit sedia ada mempunyai komitmen belum diselesaikan.');
            }
            if ($credit->isNotEmpty() && ($opening || $closed !== null)) {
                $this->record($employeeId, $year, null, 'SUCCESS', 'ALREADY_COMPLETED');
                return 'already_completed';
            }
            $actorId = collect($this->actorIds())->first(fn (int $id): bool => $id !== (int) $employee->user_id);
            if ($actorId === null) {
                throw new DomainException('Tiada pegawai automasi yang bebas daripada pekerja sasaran.');
            }
            // Do not backdate a new close through later receiving-year Tabung activity.
            // A late case with intervening postings requires HR reconciliation, not guessed history.
            if (! $opening && $closed === null && now('Asia/Kuala_Lumpur')->toDateString() !== $boundary
                && DB::table('leave_ledger_entries')->where('tabung_account_id', $tabung->id)
                    ->where('created_at', '>=', $boundary.' 00:00:00')->exists()) {
                throw new DomainException('Aktiviti Tabung selepas 1 Januari memerlukan rekonsiliasi HR sebelum penutupan lewat.');
            }
            if (! $opening && $closed === null) {
                $snapshot = $this->close->automaticSnapshot($employeeId, $year - 1, $cap);
                $this->close->close($actorId, $employeeId, $year - 1, $cap, $snapshot, 'Automasi TB-Q03 tahun '.$year, true);
            }
            if ($credit->isEmpty()) {
                $this->credit->creditForYearTransition($actorId, (int) $confirmation->id);
            }
            $this->record($employeeId, $year, $actorId, 'SUCCESS', 'COMPLETED');
            return 'completed';
        }, 3);
    }

    private function recordFailure(int $employeeId, int $year, string $outcome, string $reason): void
    {
        try {
            $this->record($employeeId, $year, null, $outcome, $reason);
        } catch (Throwable $exception) {
            // Failure reporting must not abort subsequent employees.
            report($exception);
        }
    }

    private function record(int $employeeId, int $year, ?int $actorId, string $outcome, string $reason): void
    {
        $target = 'leave_year_transition:'.$year.':'.$employeeId;
        $reason = mb_strcut($reason, 0, 100, 'UTF-8');
        $latest = AuditEvent::query()->where('action_code', 'hr.leave.year_transition')->where('target_ref', $target)->latest('id')->first();
        if ($latest !== null && $latest->outcome === $outcome
            && ($latest->metadata['reason_code'] ?? null) === $reason) {
            return;
        }
        if ($latest !== null && $latest->outcome === 'SUCCESS' && $outcome === 'SUCCESS') {
            return;
        }
        AuditEvent::query()->create([
            'occurred_at' => now(), 'actor_id' => $actorId, 'action_code' => 'hr.leave.year_transition',
            'target_ref' => $target, 'outcome' => $outcome,
            'metadata' => ['source' => 'annual_year_transition', 'reason_code' => $reason, 'correlation_id' => $target],
        ]);
    }
}
