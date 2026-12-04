<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use OverflowException;
use RuntimeException;
use stdClass;

/** Local-only internal transaction primitives; route callers must enforce leave permissions and workflow state. */
class LeaveBalanceTransactionService
{
    public function __construct(
        private readonly LedgerPostedTotals $totals,
        private readonly BalanceProjection $projection,
        private readonly ConfirmedVersionLookup $versions,
        private readonly WorkingSessionCounter $sessionCounter,
    ) {}

    /** @param list<array{date:string,session:string}> $requestedSlots
     * @param  null|array{request_id:int,applicant_user_id:int,submission_key:string,payload_hash:string}  $onBehalfSubmission
     * @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int}
     */
    public function reserve(int $actorId, string $requestKey, int $revision, int $annualAccountId, int $tabungAccountId, array $requestedSlots, string $operationKey, ?array $onBehalfSubmission = null, ?int $calendarCaseId = null): array
    {
        $this->assertLocal();
        $this->validateKeys($requestKey, $operationKey);
        if ($revision < 1 || $annualAccountId < 1 || $tabungAccountId < 1) {
            throw new DomainException('A positive revision and account IDs are required.');
        }
        $slots = $this->normalizeSlots($requestedSlots);
        $requestedUnits = count($slots);

        /** @var array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} $result */
        $result = DB::transaction(function () use ($actorId, $requestKey, $revision, $annualAccountId, $tabungAccountId, $requestedUnits, $slots, $operationKey, $onBehalfSubmission, $calendarCaseId): array {
            $this->lockRequestImpactGuards();
            $annualCandidate = DB::table('leave_annual_accounts')->where('id', $annualAccountId)->first(['employee_id']);
            if ($annualCandidate === null) {
                throw new DomainException('Annual and Tabung accounts must exist and belong to the same employee.');
            }
            $employee = DB::table('employees')->where('id', $annualCandidate->employee_id)->lockForUpdate()->first();
            if ($employee!==null && ExitPositiveSettlementService::hasLivePayment((int)$employee->id)) throw new DomainException('Penyelesaian positif menghalang tempahan baharu.');
            $slotYears = array_values(array_unique(array_map(fn (array $slot): int => (int) substr($slot['date'], 0, 4), $slots)));
            sort($slotYears, SORT_NUMERIC);
            $annualAccounts = DB::table('leave_annual_accounts')->where('employee_id', $annualCandidate->employee_id)
                ->whereIn('leave_year', $slotYears)->orderBy('id')->lockForUpdate()->get()->keyBy('leave_year');
            $annual = $annualAccounts->firstWhere('id', $annualAccountId);
            $tabung = DB::table('leave_tabung_accounts')->where('id', $tabungAccountId)->lockForUpdate()->first();
            if ($annual === null || $tabung === null || (int) $annual->employee_id !== (int) $tabung->employee_id
                || $employee === null || (int) $employee->id !== (int) $annual->employee_id) {
                throw new DomainException('Annual and Tabung accounts must exist and belong to the same employee.');
            }
            $this->assertActiveActor($actorId);
            $historicalCalendarEl = null;
            if ($calendarCaseId !== null) {
                if ($onBehalfSubmission !== null) {
                    throw new DomainException('Calendar reconciliation cannot use assisted-submission consent.');
                }
                $case = $this->assertCalendarCase($calendarCaseId, $actorId, $employee);
                if ($case->request_key !== $requestKey || (int) $case->old_revision_number + 1 !== $revision
                    || (int) $case->annual_account_id !== $annualAccountId || (int) $case->tabung_account_id !== $tabungAccountId
                    || $case->new_slots_hash !== hash('sha256', json_encode($slots, JSON_THROW_ON_ERROR))
                    || ! DB::table('leave_reservations')->where('id', $case->old_reservation_id)->where('status', 'RELEASED')->exists()) {
                    throw new DomainException('Calendar reconciliation reservation does not match its authorized case.');
                }
                if ($case->leave_type === 'EL') {
                    CalendarPendingElEvidence::assertElapsed($slots);
                    if ((int)$annual->leave_year<(int)now('Asia/Kuala_Lumpur')->format('Y')) {
                        if(DB::transactionLevel()<2)throw new DomainException('Penggantian EL sejarah memerlukan transaksi pengaktifan.');
                        $oldReservation=DB::table('leave_reservations')->where('id',$case->old_reservation_id)->lockForUpdate()->first();
                        if($oldReservation===null||(int)$oldReservation->annual_account_id!==$annualAccountId
                            ||(int)$oldReservation->tabung_account_id!==$tabungAccountId)throw new DomainException('Sumber tahun asal berubah.');
                        $oldSlots=DB::table('leave_active_slots')->where('reservation_id',$oldReservation->id)->orderBy('leave_date')->orderBy('session_code')
                            ->get(['leave_date','session_code'])->map(fn($v)=>['date'=>$v->leave_date,'session'=>$v->session_code])->all();
                        CalendarPendingElEvidence::assertHistoricalSource($oldReservation,$oldSlots,$slots);
                        $historicalCalendarEl=$oldReservation;
                    }
                }
            } elseif ((int) $employee->user_id === $actorId) {
                if ($onBehalfSubmission !== null) {
                    throw new DomainException('An employee self-submission cannot include an HR-assisted consent record.');
                }
            } else {
                $this->assertAuthorizedHrRecorder($actorId);
                if ($onBehalfSubmission === null || (int) $onBehalfSubmission['applicant_user_id'] !== (int) $employee->user_id) {
                    throw new DomainException('Only the linked applicant or an explicitly authorized HR recorder with recorded staff confirmation can reserve leave.');
                }
                $request = DB::table('leave_requests')->where('id', $onBehalfSubmission['request_id'])
                    ->where('request_key', $requestKey)->where('requester_user_id', $onBehalfSubmission['applicant_user_id'])->first();
                $consent = DB::table('leave_request_on_behalf_submissions')->where('request_id', $onBehalfSubmission['request_id'])
                    ->where('applicant_user_id', $onBehalfSubmission['applicant_user_id'])->where('hr_actor_user_id', $actorId)
                    ->where('operation_key', $onBehalfSubmission['submission_key'])->first();
                if ($request === null || $consent === null || ! hash_equals($request->payload_hash, $onBehalfSubmission['payload_hash'])
                    || ! hash_equals($consent->payload_hash, $onBehalfSubmission['payload_hash'])) {
                    throw new DomainException('A matching immutable applicant consent record is required before creating the balance reservation.');
                }
            }
            $currentYear = (int) now('Asia/Kuala_Lumpur')->format('Y');
            $crossYear = count($slotYears) > 1;
            if ($annualAccounts->count() !== count($slotYears) || (int) $annual->leave_year !== $slotYears[0]
                || ($crossYear && ($slotYears !== [$currentYear, $currentYear + 1] || ! Schema::hasTable('leave_reservation_slot_allocations')))) {
                throw new DomainException('A cross-year request needs separate current and next-year annual accounts.');
            }
            if ((int) $annual->leave_year > $currentYear + 1) {
                throw new DomainException('Only the current or immediately following year is supported by the documented future-year policy.');
            }
            $registeredEntitlement = DB::table('leave_annual_entitlement_confirmations')
                ->where('annual_account_id', $annualAccountId)
                ->where('employee_id', $employee->id)
                ->where('leave_year', $annual->leave_year)
                ->lockForUpdate()
                ->first(['confirmed_half_day_units']);
            if ((int) $annual->leave_year > $currentYear && $registeredEntitlement === null) {
                throw new DomainException('A future-year Annual Leave entitlement must be registered and HR-confirmed before submission.');
            }

            $payload = [
                'actor_id' => $actorId,
                'annual_account_id' => $annualAccountId,
                'employee_id' => (int) $employee->id,
                ...($onBehalfSubmission === null ? [] : ['on_behalf_submission' => [
                    'applicant_user_id' => $onBehalfSubmission['applicant_user_id'],
                    'payload_hash' => $onBehalfSubmission['payload_hash'],
                    'request_id' => $onBehalfSubmission['request_id'],
                    'submission_key' => $onBehalfSubmission['submission_key'],
                ]]),
                ...($calendarCaseId === null ? [] : ['calendar_case_id' => $calendarCaseId]),
                'request_key' => $requestKey,
                'requested_slots' => $slots,
                'revision' => $revision,
                'tabung_account_id' => $tabungAccountId,
                'leave_year' => (int) $annual->leave_year,
            ];
            $operation = $this->startOperation($operationKey, 'RESERVE', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return $this->reservationResult((int) $operation['event']->reservation_id);
            }
            if (DB::table('leave_reservations')->where('request_key', $requestKey)->where('revision', $revision)->exists()) {
                throw new DomainException('This request revision already has a balance reservation.');
            }
            $this->assertNoActiveSlotConflicts((int) $employee->id, $slots);

            $historyMarkerId = $this->recordUsageSnapshots((int) $employee->id, $actorId, $requestKey, $revision, $slots);
            if ($crossYear) {
                // CT-DEC-034: reserve each working session from its calendar-year account.
                // Shortage/Tabung/negative carry branches stay fail-closed, not guessed.
                $annualUnits = $requestedUnits;
                $tabungUnits = 0;
                $tabungSourceYear = null;
                foreach ($slotYears as $slotYear) {
                    $account = $annualAccounts->get($slotYear);
                    $confirmed = DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id', $account->id)->lockForUpdate()->first();
                    if ($confirmed === null) {
                        throw new DomainException('Both calendar years require registered and confirmed entitlement.');
                    }
                    $creditEntry = DB::table('leave_ledger_entries')->where('annual_account_id', $account->id)
                        ->where('kind', 'annual_entitlement_credit')->first(['signed_half_day_units']);
                    $postedForYear = $this->totals->forAccounts($account->id, $tabungAccountId)['annual_half_day_units'];
                    if ($slotYear === $currentYear) {
                        if ($creditEntry === null || (int) $creditEntry->signed_half_day_units !== (int) $confirmed->confirmed_half_day_units) {
                            throw new DomainException('Current-year entitlement must be officially credited.');
                        }
                    } else {
                        if ($creditEntry !== null || DB::table('leave_ledger_entries')->where('annual_account_id', $account->id)->exists()) {
                            throw new DomainException('Next-year opening ledger must remain unposted until official credit.');
                        }
                        $postedForYear = (int) $confirmed->confirmed_half_day_units - app(CalendarCommitmentEvidence::class)->committedUnits((int) $account->id);
                    }
                    $needed = count(array_filter($slots, fn (array $slot): bool => (int) substr($slot['date'], 0, 4) === $slotYear));
                    if ($postedForYear - $this->sumFor('annual_units', 'annual_account_id', (int) $account->id) < $needed) {
                        throw new DomainException('Cross-year AL requires sufficient annual balance in each year. Tabung and deficit transitions await HR reconciliation rules.');
                    }
                }
                $allocationRows = [];
                foreach ($slots as $slot) {
                    $slotYear = (int) substr($slot['date'], 0, 4);
                    $allocationRows[] = [
                        'leave_year' => $slotYear, 'leave_date' => $slot['date'], 'session_code' => $slot['session'],
                        'allocation_bucket' => 'ANNUAL', 'annual_account_id' => $annualAccounts->get($slotYear)->id,
                        'tabung_account_id' => null, 'source_year' => null, 'units' => 1, 'created_at' => now(),
                    ];
                }
            } else {
                $posted = $this->totals->forAccounts($annualAccountId, $tabungAccountId);
                if ($registeredEntitlement !== null && (int) $annual->leave_year >= $currentYear) {
                    $creditEntry = DB::table('leave_ledger_entries')->where('annual_account_id', $annualAccountId)
                        ->where('kind', 'annual_entitlement_credit')->first(['signed_half_day_units']);
                    if ($creditEntry === null) {
                        if ((int) $annual->leave_year === $currentYear) {
                            throw new DomainException('The current-year confirmed entitlement must be officially credited before use.');
                        }
                        $confirmedUnits = (int) $registeredEntitlement->confirmed_half_day_units;
                        if ($posted['annual_half_day_units'] > PHP_INT_MAX - $confirmedUnits) {
                            throw new OverflowException('The confirmed future-year entitlement exceeds the supported integer range.');
                        }
                        $commitments = app(CalendarCommitmentEvidence::class)->committedUnits($annualAccountId);
                        $posted['annual_half_day_units'] += $confirmedUnits - $commitments;
                    } elseif ((int) $creditEntry->signed_half_day_units !== (int) $registeredEntitlement->confirmed_half_day_units) {
                        throw new DomainException('The posted annual credit does not match its registered future-year entitlement.');
                    }
                }
                $pendingAnnual = $this->sumFor('annual_units', 'annual_account_id', $annualAccountId);
                $pendingTabung = $this->sumFor('tabung_units', 'tabung_account_id', $tabungAccountId);
                $before = $this->projection->project($posted['annual_half_day_units'], $posted['tabung_half_day_units'], $pendingAnnual, $pendingTabung, 0);
                $after = $this->projection->project($posted['annual_half_day_units'], $posted['tabung_half_day_units'], $pendingAnnual, $pendingTabung, $requestedUnits);
                $annualUnits = $before['projected_annual'] - $after['projected_annual'];
                $tabungUnits = $before['projected_tabung'] - $after['projected_tabung'];
                if ((int) $annual->leave_year > $currentYear && ($tabungUnits > 0 || $after['projected_annual'] < 0)) {
                    throw new DomainException('Pre-credit reservations requiring future Tabung or a negative balance await the year-transition transaction contract.');
                }
                $tabungAllocation = $tabungUnits > 0 ? $this->totals->allocateTabungFifo($tabungAccountId, $tabungUnits) : [];
                $tabungSourceYear = array_key_first($tabungAllocation);
                $tabungSlotYears = [];
                foreach ($tabungAllocation as $sourceYear => $units) {
                    $tabungSlotYears = array_merge($tabungSlotYears, array_fill(0, $units, $sourceYear));
                }
                $annualPositiveUnits = min(max($before['annual_available'], 0), $requestedUnits);
                $allocationRows = [];
                foreach ($slots as $index => $slot) {
                    $isTabung = $index >= $annualPositiveUnits && $index < $annualPositiveUnits + $tabungUnits;
                    $allocationRows[] = [
                        'leave_year' => (int) $annual->leave_year,
                        'leave_date' => $slot['date'],
                        'session_code' => $slot['session'],
                        'allocation_bucket' => $isTabung ? 'TABUNG' : 'ANNUAL',
                        'annual_account_id' => $isTabung ? null : $annualAccountId,
                        'tabung_account_id' => $isTabung ? $tabungAccountId : null,
                        'source_year' => $isTabung ? $tabungSlotYears[$index - $annualPositiveUnits] : null,
                        'units' => 1,
                        'created_at' => now(),
                    ];
                }

            }

            if($historicalCalendarEl!==null&&($annualUnits!==$requestedUnits||$tabungUnits!==0)){
                throw new DomainException('EL tahun lama mesti mengekalkan sumber AL asal tanpa kekurangan.');
            }
            $reservationId = DB::table('leave_reservations')->insertGetId([
                'employee_id' => $employee->id,
                'history_marker_id' => $historyMarkerId,
                'request_key' => $requestKey,
                'revision' => $revision,
                'leave_year' => $annual->leave_year,
                'annual_account_id' => $annualAccountId,
                'tabung_account_id' => $tabungAccountId,
                'requested_units' => $requestedUnits,
                'annual_units' => $annualUnits,
                'tabung_units' => $tabungUnits,
                'tabung_source_year' => $tabungSourceYear,
                'status' => 'ACTIVE',
                'active_request_key' => $requestKey,
                'created_by' => $actorId,
                'created_at' => now(),
            ]);
            if (Schema::hasTable('leave_reservation_slot_allocations')) {
                DB::table('leave_reservation_slot_allocations')->insert(array_map(
                    fn (array $row): array => ['reservation_id' => $reservationId, ...$row],
                    $allocationRows,
                ));
            }
            $this->recordActiveSlots($reservationId, (int) $employee->id, $slots);
            $this->recordEvent($reservationId, $operation['id'], 'RESERVED', $actorId);
            if($historicalCalendarEl!==null && DB::table('leave_annual_year_closes')->where('annual_account_id',$annualAccountId)->exists()){
                $releaseKey='calendar:'.$calendarCaseId.':release';
                $release=DB::table('leave_reservation_events as evt')->join('leave_balance_operations as op','op.id','=','evt.balance_operation_id')
                    ->where('evt.reservation_id',$historicalCalendarEl->id)->where('evt.event_code','RELEASED')
                    ->where('op.operation_key',$releaseKey)->where('op.operation_type','RELEASE')->where('op.actor_id',$actorId)
                    ->first(['op.id']);
                if($release===null)throw new DomainException('Bukti pelepasan pengganti EL tahun lama tidak ditemui.');
                app(AnnualLateReconciliationService::class)->reconcile($actorId,(int)$employee->id,$annualAccountId,$tabungAccountId,
                    (int)$historicalCalendarEl->annual_units-$requestedUnits,(int)$release->id,$releaseKey,'RELEASE',(int)$historicalCalendarEl->id);
            }
            $this->audit('hr.leave.balance_reserved', $reservationId, $operationKey);

            return $this->reservationResult($reservationId);
        }, 3);

        return $result;
    }

    /** @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} */
    public function commitUsage(int $actorId, int $reservationId, int $finalAssignmentId, string $operationKey): array
    {
        $this->assertLocal();
        $this->validateKeys((string) $reservationId, $operationKey);

        /** @var array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} $result */
        $result = DB::transaction(function () use ($actorId, $reservationId, $finalAssignmentId, $operationKey): array {
            $candidate = DB::table('leave_reservations')->where('id', $reservationId)->first();
            if ($candidate === null) {
                throw new DomainException('The reservation does not exist.');
            }
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            if ($employee === null) {
                throw new DomainException('A consistent employee reservation is required.');
            }
            $lockedAccounts = $this->lockReservationAccounts($candidate, $employee);
            $annual = $lockedAccounts['annual_accounts']->get((int) $candidate->annual_account_id);
            $tabung = $lockedAccounts['tabung'];
            $reservation = DB::table('leave_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if ($reservation === null
                || (int) $annual->employee_id !== (int) $employee->id || (int) $tabung->employee_id !== (int) $employee->id
                || (int) $annual->leave_year !== (int) $reservation->leave_year) {
                throw new DomainException('The reservation account scope is inconsistent.');
            }
            $allocations = Schema::hasTable('leave_reservation_slot_allocations')
                ? DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservationId)->orderBy('leave_year')->orderBy('leave_date')->orderBy('session_code')->lockForUpdate()->get()
                : collect();
            $annualUnitsByAccount = $this->assertSlotAllocationConsistency($reservation, $employee, $tabung, $lockedAccounts['annual_accounts'], $allocations);
            $this->assertFinalApprover($actorId, $employee, $finalAssignmentId);
            $payload = ['actor_id' => $actorId, 'assignment_id' => $finalAssignmentId, 'reservation_id' => $reservationId];
            $operation = $this->startOperation($operationKey, 'COMMIT', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return $this->reservationResult((int) $operation['event']->reservation_id);
            }
            if ($reservation->status !== 'ACTIVE') {
                throw new DomainException('Only an active pending reservation can be committed.');
            }
            $currentYear = (int) now('Asia/Kuala_Lumpur')->format('Y');
            $hasCommitment = false;
            foreach ($annualUnitsByAccount as $accountId => $units) {
                $account = $lockedAccounts['annual_accounts']->get((int) $accountId);
                $accountYear = (int) $account->leave_year;
                $confirmation = DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id', $accountId)->lockForUpdate()->first();
                $credit = DB::table('leave_ledger_entries')->where('annual_account_id', $accountId)->where('kind', 'annual_entitlement_credit')->first();
                if ($accountYear === $currentYear + 1 && $credit === null) {
                    $committed = app(CalendarCommitmentEvidence::class)->committedUnits((int) $accountId);
                    $pending = $this->sumFor('annual_units', 'annual_account_id', (int) $accountId);
                    if ($confirmation === null || (int) $reservation->tabung_units !== 0 || $hasCommitment
                        || $committed + $pending > (int) $confirmation->confirmed_half_day_units
                        || DB::table('leave_ledger_entries')->where('annual_account_id', $accountId)->exists()) {
                        throw new DomainException('A confirmed next-year annual-only reservation within entitlement is required.');
                    }
                    DB::table('leave_annual_commitments')->insert([
                        'reservation_id' => $reservationId, 'annual_account_id' => $accountId,
                        'approval_operation_id' => $operation['id'], 'approved_by' => $actorId,
                        'units' => $units, 'status' => 'COMMITTED',
                    ]);
                    $hasCommitment = true;
                    continue;
                }
                if ($accountYear > $currentYear || ($confirmation !== null && ($credit === null
                    || (int) $credit->signed_half_day_units !== (int) $confirmation->confirmed_half_day_units))) {
                    throw new DomainException('The annual entitlement has not been officially credited.');
                }

                $entryReservation = (object) ['annual_account_id' => $accountId, 'annual_units' => $units];
                $entryKey = $allocations->isEmpty() ? $operationKey : $operationKey.':year-'.$accountYear;
                $this->appendUsageEntry($entryReservation, $operation['id'], $actorId, $entryKey, 'annual_account_id', 'annual_units', null);
            }
            $this->appendTabungUsage($reservation, $allocations, $operation['id'], $actorId, $operationKey, 'approved_leave_use');
            $this->resolveReservation($reservationId, 'COMMITTED');
            $this->recordEvent($reservationId, $operation['id'], 'COMMITTED', $actorId);
            $this->audit($hasCommitment ? 'hr.leave.future_year_committed' : 'hr.leave.balance_committed', $reservationId, $operationKey);

            return $this->reservationResult($reservationId);
        }, 3);

        return $result;
    }

    /** The caller must first authorize the final rejection of a retrospective EL request. */
    /** @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} */
    public function debitRetrospectiveElRejection(int $actorId, int $reservationId, int $finalAssignmentId, string $operationKey): array
    {
        $this->assertLocal();
        $this->validateKeys((string) $reservationId, $operationKey);

        /** @var array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} $result */
        $result = DB::transaction(function () use ($actorId, $reservationId, $finalAssignmentId, $operationKey): array {
            $candidate = DB::table('leave_reservations')->where('id', $reservationId)->first();
            if ($candidate === null) {
                throw new DomainException('The reservation does not exist.');
            }
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            if ($employee === null) {
                throw new DomainException('A consistent employee reservation is required.');
            }
            $lockedAccounts = $this->lockReservationAccounts($candidate, $employee);
            $annual = $lockedAccounts['annual_accounts']->get((int) $candidate->annual_account_id);
            $tabung = $lockedAccounts['tabung'];
            $reservation = DB::table('leave_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if ((int) $annual->employee_id !== (int) $employee->id || (int) $tabung->employee_id !== (int) $employee->id
                || (int) $annual->leave_year !== (int) $reservation->leave_year) {
                throw new DomainException('The reservation account scope is inconsistent.');
            }
            $allocations = DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservationId)->lockForUpdate()->get();
            $this->assertSlotAllocationConsistency($reservation, $employee, $tabung, $lockedAccounts['annual_accounts'], $allocations);
            $this->assertFinalApprover($actorId, $employee, $finalAssignmentId);
            $payload = ['actor_id' => $actorId, 'assignment_id' => $finalAssignmentId, 'reservation_id' => $reservationId];
            $operation = $this->startOperation($operationKey, 'EL_REJECTION_DEBIT', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return $this->reservationResult((int) $operation['event']->reservation_id);
            }
            if ($reservation->status !== 'ACTIVE') {
                throw new DomainException('Only an active pending reservation can settle a retrospective EL rejection.');
            }

            $posted = $this->totals->forAccounts((int) $annual->id, (int) $tabung->id);
            if (($reservation->annual_units > 0 && $posted['annual_half_day_units'] < $reservation->annual_units)
                || ($reservation->tabung_units > 0 && $posted['tabung_half_day_units'] < $reservation->tabung_units)) {
                throw new DomainException('Baki bagi penolakan EL tidak mencukupi. Kes ini memerlukan semakan HR.');
            }

            $this->appendUsageEntry($reservation, $operation['id'], $actorId, $operationKey, 'annual_account_id', 'annual_units', null, 'rejected_el_absence_use');
            $this->appendTabungUsage($reservation, $allocations, $operation['id'], $actorId, $operationKey, 'rejected_el_absence_use');
            $this->resolveReservation($reservationId, 'COMMITTED');
            $this->recordEvent($reservationId, $operation['id'], 'EL_REJECTED', $actorId);
            $this->audit('hr.leave.retrospective_el_rejection_debited', $reservationId, $operationKey);

            return $this->reservationResult($reservationId);
        }, 3);

        return $result;
    }

    /** @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} */
    public function release(int $actorId, int $reservationId, string $reason, string $operationKey, ?int $finalAssignmentId = null, bool $deferAttendance = false, ?int $calendarCaseId = null): array
    {
        $this->assertLocal();
        $this->validateKeys((string) $reservationId, $operationKey);
        if (! in_array($reason, ['FINAL_REJECTION', 'WITHDRAWAL', 'CORRECTION_RETURN', 'CALENDAR_RECONCILIATION'], true)) {
            throw new DomainException('Only final rejection, employee withdrawal, or authorized correction return releases a pending reservation.');
        }

        /** @var array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} $result */
        $result = DB::transaction(function () use ($actorId, $reservationId, $reason, $operationKey, $finalAssignmentId, $deferAttendance, $calendarCaseId): array {
            $candidate = DB::table('leave_reservations')->where('id', $reservationId)->first();
            if ($candidate === null) {
                throw new DomainException('The reservation does not exist.');
            }
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            if ($employee === null) {
                throw new DomainException('A consistent employee reservation is required.');
            }
            $lockedAccounts = $this->lockReservationAccounts($candidate, $employee);
            $annual = $lockedAccounts['annual_accounts']->get((int) $candidate->annual_account_id);
            $tabung = $lockedAccounts['tabung'];
            $reservation = DB::table('leave_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if ($reservation === null
                || (int) $annual->employee_id !== (int) $employee->id || (int) $tabung->employee_id !== (int) $employee->id) {
                throw new DomainException('The reservation account scope is inconsistent.');
            }
            $allocations = Schema::hasTable('leave_reservation_slot_allocations')
                ? DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservationId)->orderBy('leave_year')->orderBy('leave_date')->orderBy('session_code')->lockForUpdate()->get()
                : collect();
            $annualUnitsByAccount = $this->assertSlotAllocationConsistency($reservation, $employee, $tabung, $lockedAccounts['annual_accounts'], $allocations);
            $this->assertActiveActor($actorId);
            $historicalCalendarEl = false;
            if ($reason === 'CALENDAR_RECONCILIATION') {
                if ($calendarCaseId === null || $finalAssignmentId !== null || $deferAttendance) {
                    throw new DomainException('A dedicated calendar reconciliation case is required.');
                }
                $case = $this->assertCalendarCase($calendarCaseId, $actorId, $employee);
                $currentYear=(int)now('Asia/Kuala_Lumpur')->format('Y');
                $historicalCalendarEl=$case->leave_type==='EL'&&(int)$reservation->leave_year<$currentYear;
                if ((int) $case->old_reservation_id !== $reservationId
                    || (!$historicalCalendarEl && ! in_array((int) $reservation->leave_year, [$currentYear, $currentYear+1], true))
                    || ($case->leave_type === 'EL'
                        ? ((int) $reservation->leave_year > $currentYear
                            || (!$historicalCalendarEl && DB::table('leave_annual_year_closes')->where('annual_account_id', $reservation->annual_account_id)->exists())
                            || DB::table('leave_active_slots')->where('reservation_id', $reservationId)
                                ->where('leave_date', '>', now('Asia/Kuala_Lumpur')->toDateString())->exists())
                        : DB::table('leave_active_slots')->where('reservation_id', $reservationId)
                            ->where('leave_date', '<=', now('Asia/Kuala_Lumpur')->toDateString())->exists())) {
                    throw new DomainException('Reservation tidak memenuhi skop rekonsiliasi AL masa hadapan atau EL berlalu yang disahkan.');
                }
                if ($case->leave_type === 'EL') {
                    $oldSlots=DB::table('leave_active_slots')->where('reservation_id',$reservationId)
                        ->orderBy('leave_date')->orderBy('session_code')->get(['leave_date','session_code'])
                        ->map(fn($slot)=>['date'=>$slot->leave_date,'session'=>$slot->session_code])->all();
                    CalendarPendingElEvidence::assertElapsed($oldSlots);
                    if($historicalCalendarEl){
                        if(DB::transactionLevel()<2||(int)$case->annual_account_id!==(int)$reservation->annual_account_id
                            ||(int)$case->tabung_account_id!==(int)$reservation->tabung_account_id)throw new DomainException('Penggantian EL sejarah memerlukan transaksi dan sumber asal.');
                        $proof=DB::table('leave_calendar_pending_el_evidence')->where('case_id',$calendarCaseId)->first();
                        $findings=json_decode($proof->findings,true,flags:JSON_THROW_ON_ERROR);
                        $removed=[];
                        foreach($findings as $finding){
                            if($finding['finding']!=='NOT_USED')throw new DomainException('EL tahun lama tidak menyokong penambahan sesi.');
                            $removed[]=$finding['key'];
                        }
                        $requestId=(int)$case->request_id;
                        $newSlots=array_values(array_filter($oldSlots,fn($v)=>!in_array($requestId.':'.$v['date'].':'.$v['session'],$removed,true)));
                        if(count($oldSlots)-count($newSlots)!==count($removed)||count($newSlots)!==(int)$case->new_units
                            ||!hash_equals($case->new_slots_hash,hash('sha256',json_encode($newSlots,JSON_THROW_ON_ERROR)))){
                            throw new DomainException('Bukti pengurangan sesi EL sejarah tidak sepadan.');
                        }
                        CalendarPendingElEvidence::assertHistoricalSource($reservation,$oldSlots,$newSlots);
                    }
                }
            } elseif ($calendarCaseId !== null) {
                throw new DomainException('Calendar case cannot authorize another release reason.');
            } elseif ($reason === 'WITHDRAWAL') {
                if ((int) $employee->user_id !== $actorId) {
                    throw new DomainException('Only the linked employee can withdraw their own pending request.');
                }
            } elseif ($reason === 'CORRECTION_RETURN') {
                $this->assertAssignedReviewer($actorId, $employee, $finalAssignmentId);
            } else {
                $this->assertFinalApprover($actorId, $employee, $finalAssignmentId);
            }
            $payload = [
                'actor_id' => $actorId,
                'assignment_id' => $finalAssignmentId,
                'reason' => $reason,
                ...($calendarCaseId === null ? [] : ['calendar_case_id' => $calendarCaseId]),
                'reservation_id' => $reservationId,
            ];
            $operation = $this->startOperation($operationKey, 'RELEASE', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return $this->reservationResult((int) $operation['event']->reservation_id);
            }
            if ($reservation->status !== 'ACTIVE') {
                throw new DomainException('Only an active pending reservation can be released.');
            }

            $started = DB::table('leave_active_slots')->where('reservation_id', $reservationId)
                ->where('leave_date', '<=', now('Asia/Kuala_Lumpur')->toDateString())->exists();
            if ($deferAttendance && ($reason !== 'FINAL_REJECTION' || ! $started)) {
                throw new DomainException('Attendance reconciliation requires a started, finally rejected AL reservation.');
            }
            if ($reason === 'FINAL_REJECTION' && $started && ! $deferAttendance) {
                $deferAttendance = DB::table('leave_request_revisions as revision')
                    ->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
                    ->where('revision.reservation_id', $reservationId)->where('request.leave_type', 'AL')->exists();
            }
            $this->resolveReservation($reservationId, 'RELEASED');
            $this->recordEvent($reservationId, $operation['id'], 'RELEASED', $actorId);
            // A rejected late AL is not evidence of non-use. Keep its exact source claims
            // for HR; historical claims remain protected until evidence confirms non-use.
            foreach ($annualUnitsByAccount as $accountId => $units) {
                $account = $lockedAccounts['annual_accounts']->get((int) $accountId);
                if ($deferAttendance) {
                    DB::table('leave_late_release_claims')->insert([
                        'reservation_id' => $reservationId, 'release_operation_id' => $operation['id'],
                        'annual_account_id' => $accountId, 'tabung_account_id' => $tabung->id,
                        'source_year' => $account->leave_year, 'units' => $units, 'created_at' => now(),
                    ]);
                } elseif (!$historicalCalendarEl && (int) $account->leave_year < (int) now('Asia/Kuala_Lumpur')->format('Y')
                    && DB::table('leave_annual_year_closes')->where('annual_account_id', $accountId)->exists()) {
                    app(AnnualLateReconciliationService::class)->reconcile($actorId, (int) $employee->id, (int) $accountId,
                        (int) $tabung->id, $units, $operation['id'], $operationKey, 'RELEASE', $reservationId);
                }
            }
            $this->audit('hr.leave.balance_released', $reservationId, $operationKey);

            return $this->reservationResult($reservationId);
        }, 3);

        return $result;
    }

    /**
     * Reverse an approved AL reservation only after an immutable General Manager confirmation exists.
     * CT-DEC-016 and Owner TB-Q01/02: restore original source cohorts and
     * dispose newly caused excess using FIFO free units under the confirmed cap.
     *
     * @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int}
     */
    public function cancelApprovedAnnualLeave(int $actorId, int $reservationId, int $cancellationActionId, int $assignmentId, string $operationKey): array
    {
        $this->assertLocal();
        $this->validateKeys((string) $reservationId, $operationKey);
        if ($cancellationActionId < 1 || $assignmentId < 1) {
            throw new DomainException('A confirmed cancellation action and current General Manager assignment are required.');
        }

        return DB::transaction(function () use ($actorId, $reservationId, $cancellationActionId, $assignmentId, $operationKey): array {
            foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) {
                    throw new RuntimeException('Leave calendar, schedule, and assignment guards must be available for cancellation.');
                }
            }
            $candidate = DB::table('leave_reservations')->where('id', $reservationId)->first();
            if ($candidate === null) {
                throw new DomainException('The reservation does not exist.');
            }
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            if ($employee === null) {
                throw new DomainException('A consistent employee reservation is required.');
            }
            $lockedAccounts = $this->lockReservationAccounts($candidate, $employee);
            $annual = $lockedAccounts['annual_accounts']->get((int) $candidate->annual_account_id);
            $tabung = $lockedAccounts['tabung'];
            $reservation = DB::table('leave_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            $action = DB::table('leave_request_cancellation_actions')->where('id', $cancellationActionId)->lockForUpdate()->first();
            $requestRevision = DB::table('leave_request_revisions as revision')
                ->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
                ->where('revision.reservation_id', $reservationId)
                ->where('revision.id', $action?->revision_id)
                ->lockForUpdate()
                ->first([
                    'request.id as request_id', 'request.leave_type', 'request.status', 'request.current_revision',
                    'request.requester_user_id', 'revision.revision',
                ]);
            if ($reservation === null
                || (int) $annual->leave_year !== (int) $reservation->leave_year
                || $action === null || $action->action_code !== 'CONFIRMED' || (int) $action->actor_id !== $actorId
                || (int) $action->assignment_id !== $assignmentId || $requestRevision === null
                || $requestRevision->leave_type !== 'AL' || $requestRevision->status !== 'WAITING_CANCELLATION'
                || (int) $requestRevision->current_revision !== (int) $requestRevision->revision) {
                throw new DomainException('A current confirmed Annual Leave cancellation is required for this reservation.');
            }
            $allocations = Schema::hasTable('leave_reservation_slot_allocations')
                ? DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservationId)->orderBy('leave_year')->orderBy('leave_date')->orderBy('session_code')->lockForUpdate()->get()
                : collect();
            $annualUnitsByAccount = $this->assertSlotAllocationConsistency($reservation, $employee, $tabung, $lockedAccounts['annual_accounts'], $allocations);
            $this->assertGeneralManagerAssignment($actorId, $assignmentId, $employee);
            $latestCycle = (int) DB::table('leave_request_cancellation_actions')->where('request_id', $requestRevision->request_id)->max('cycle');
            $hasRequestAction = DB::table('leave_request_cancellation_actions')->where('request_id', $requestRevision->request_id)
                ->where('revision_id', $action->revision_id)->where('cycle', $action->cycle)->where('action_code', 'REQUESTED')->exists();
            if ((int) $action->cycle !== $latestCycle || ! $hasRequestAction) {
                throw new DomainException('The General Manager confirmation must match the current employee cancellation request.');
            }

            $payload = [
                'actor_id' => $actorId,
                'assignment_id' => $assignmentId,
                'cancellation_action_id' => $cancellationActionId,
                'reservation_id' => $reservationId,
            ];
            $operation = $this->startOperation($operationKey, 'CANCEL_APPROVED_AL', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return $this->reservationResult((int) $operation['event']->reservation_id);
            }
            if ($reservation->status !== 'COMMITTED') {
                throw new DomainException('Only a committed approved Annual Leave reservation can be cancelled.');
            }
            $calendar = $this->verifiedCalendarCancellationEvidence($reservation, $requestRevision, $allocations);
            $refundSources = $this->tabungUnitsBySource($reservation, $allocations);
            $tabungRefundUnits = (int) $reservation->tabung_units - array_sum($calendar['tabung']);
            $remainingUnits = (int) $reservation->requested_units - array_sum($calendar['annual']) - array_sum($calendar['tabung']) - array_sum($calendar['unposted_annual']);
            if ($remainingUnits < 1) {
                throw new DomainException('This cancellation has no source units to restore.');
            }
            $tabungExcess = 0;
            if ($tabungRefundUnits > 0) {
                $currentYear = (int) now('Asia/Kuala_Lumpur')->format('Y');
                $cap = (new TabungCapacity)->confirmedCapFor((int) $employee->id, $currentYear);
                if ($cap === null || (int) $reservation->leave_year !== $currentYear
                    || $reservation->tabung_source_year === null) {
                    throw new DomainException('Sahkan kadar penuh Tabung tahun semasa; pemulangan tahun lain memerlukan rekonsiliasi.');
                }
                $posted = $this->totals->forAccounts((int) $annual->id, (int) $tabung->id)['tabung_half_day_units'];
                if ($posted < 0 || $posted > $cap || $tabungRefundUnits > PHP_INT_MAX - $posted) {
                    throw new DomainException('Baki Tabung sedia ada memerlukan semakan sebelum pemulangan.');
                }
                $tabungExcess = max(0, $posted + $tabungRefundUnits - $cap);

            }

            $committedEvent = DB::table('leave_reservation_events')->where('reservation_id', $reservationId)
                ->where('event_code', 'COMMITTED')->lockForUpdate()->first();
            if ($committedEvent === null) {
                throw new RuntimeException('The approved reservation has no committed balance event.');
            }
            $commitment = DB::table('leave_annual_commitments')->where('reservation_id', $reservationId)->lockForUpdate()->first();
            $postedUnitsByAccount = $annualUnitsByAccount;
            if ($commitment !== null && $commitment->status === 'COMMITTED') {
                $accountId = (int) $commitment->annual_account_id;
                if (! isset($postedUnitsByAccount[$accountId]) || $postedUnitsByAccount[$accountId] !== (int) $commitment->units
                    || (int) $commitment->approval_operation_id !== (int) $committedEvent->balance_operation_id
                    || DB::table('leave_ledger_entries')->where('annual_account_id', $accountId)->where('kind', 'annual_entitlement_credit')->exists()) {
                    throw new DomainException('The unposted commitment is inconsistent.');
                }
                DB::table('leave_annual_commitments')->where('id', $commitment->id)->update([
                    'status' => 'CANCELLED', 'cancel_operation_id' => $operation['id'], 'resolved_at' => now(),
                ]);
                unset($postedUnitsByAccount[$accountId]);
            } elseif ($commitment !== null && isset($calendar['unposted_annual'][(int) $commitment->annual_account_id])) {
                $accountId = (int) $commitment->annual_account_id;
                $effective = (int) $commitment->units - $calendar['unposted_annual'][$accountId];
                if (($postedUnitsByAccount[$accountId] ?? 0) !== (int) $commitment->units
                    || (int) $commitment->approval_operation_id !== (int) $committedEvent->balance_operation_id) {
                    throw new DomainException('Komitmen asal tidak sepadan dengan kelulusan.');
                }
                if ($commitment->status === 'SETTLED' && $effective > 0) {
                    $postedUnitsByAccount[$accountId] = $effective;
                    if (! DB::table('leave_ledger_entries')->where('id', $commitment->settled_ledger_entry_id)
                        ->where('annual_account_id', $accountId)->where('balance_operation_id', $committedEvent->balance_operation_id)
                        ->where('signed_half_day_units', -$effective)->exists()) {
                        throw new DomainException('Debit komitmen efektif tidak sepadan.');
                    }
                } elseif ($commitment->status === 'CANCELLED' && $effective === 0) {
                    unset($postedUnitsByAccount[$accountId]);
                } else {
                    throw new DomainException('Status komitmen dikurangkan tidak sepadan.');
                }
            }
            $usageEntries = DB::table('leave_ledger_entries')->where('balance_operation_id', $committedEvent->balance_operation_id)
                ->where('kind', 'approved_leave_use')->lockForUpdate()->get();
            $annualUsage = $usageEntries->whereNotNull('annual_account_id');
            $tabungUsage = $usageEntries->whereNotNull('tabung_account_id');
            $usageEntriesByAnnualAccount = $annualUsage->keyBy('annual_account_id');
            if ($usageEntries->count() !== count($postedUnitsByAccount) + count($refundSources)
                || $annualUsage->count() !== count($postedUnitsByAccount)
                || $usageEntriesByAnnualAccount->count() !== count($postedUnitsByAccount)
                || $tabungUsage->count() !== count($refundSources) || $tabungUsage->keyBy('source_year')->count() !== count($refundSources)) {
                throw new DomainException('The original annual usage entries do not match the per-date source allocation.');
            }
            foreach ($postedUnitsByAccount as $accountId => $units) {
                $usage = $usageEntriesByAnnualAccount->get($accountId);
                if ($usage === null || (int) $usage->annual_account_id !== (int) $accountId
                    || $usage->tabung_account_id !== null || (int) $usage->signed_half_day_units !== -$units
                    || $usage->source_year !== null || $usage->reverses_entry_id !== null
                    || ! $this->matchesCalendarReversal($usage, $calendar['debits'], $calendar['annual'][$accountId] ?? 0)) {
                    throw new DomainException('An original Annual Leave usage entry is inconsistent or already reversed.');
                }
                $units -= $calendar['annual'][$accountId] ?? 0;
                if ($units === 0) {
                    continue;
                }
                $accountYear = (int) $lockedAccounts['annual_accounts']->get($accountId)->leave_year;
                DB::table('leave_ledger_entries')->insert([
                    'annual_account_id' => $accountId, 'balance_operation_id' => $operation['id'],
                    'signed_half_day_units' => $units, 'kind' => 'approved_leave_cancellation', 'source_year' => null,
                    'operation_key' => $allocations->isEmpty() ? $operationKey.':annual' : $operationKey.':annual:'.$accountYear,
                    'reverses_entry_id' => $usage->id, 'actor_id' => $actorId,
                ]);
            }

            foreach ($refundSources as $sourceYear => $units) {
                $usage = $tabungUsage->keyBy('source_year')->get($sourceYear);
                if ($usage === null || $usage->annual_account_id !== null || (int) $usage->tabung_account_id !== (int) $tabung->id
                    || (int) $usage->signed_half_day_units !== -$units || $usage->reverses_entry_id !== null
                    || ! $this->matchesCalendarReversal($usage, $calendar['debits'], $calendar['tabung'][$sourceYear] ?? 0)) {
                    throw new DomainException('An original Tabung usage entry is inconsistent or already reversed.');
                }
                $units -= $calendar['tabung'][$sourceYear] ?? 0;
                if ($units === 0) {
                    continue;
                }
                DB::table('leave_ledger_entries')->insert([
                    'tabung_account_id' => $tabung->id, 'balance_operation_id' => $operation['id'],
                    'signed_half_day_units' => $units, 'kind' => 'approved_leave_cancellation',
                    'source_year' => $sourceYear, 'operation_key' => $operationKey.':tabung:'.$sourceYear,
                    'reverses_entry_id' => $usage->id, 'actor_id' => $actorId,
                ]);
            }
            if ($tabungExcess > 0) {
                foreach ($this->totals->allocateTabungFifo((int) $tabung->id, $tabungExcess) as $sourceYear => $units) {
                    DB::table('leave_ledger_entries')->insert([
                        'tabung_account_id' => $tabung->id, 'balance_operation_id' => $operation['id'],
                        'signed_half_day_units' => -$units, 'kind' => 'tabung_cancellation_excess_disposal',
                        'source_year' => $sourceYear, 'operation_key' => $operationKey.':excess:'.$sourceYear,
                        'actor_id' => $actorId,
                    ]);
                }
                $this->audit('hr.leave.tabung_excess_disposed', $reservationId, $operationKey);
            }

            $updated = DB::table('leave_reservations')->where('id', $reservationId)->where('status', 'COMMITTED')
                ->update(['status' => 'CANCELLED', 'resolved_at' => now()]);
            if ($updated !== 1) {
                throw new RuntimeException('The committed reservation did not transition to cancelled exactly once.');
            }
            $slotUpdates = DB::table('leave_active_slots')->where('reservation_id', $reservationId)->where('status', 'COMMITTED')
                ->update(['status' => 'RELEASED', 'active_slot_key' => null, 'resolved_at' => now()]);
            if ($slotUpdates !== $remainingUnits) {
                throw new RuntimeException('The committed slot claims did not release atomically.');
            }
            $this->recordEvent($reservationId, $operation['id'], 'CANCELLED', $actorId);
            $this->audit('hr.leave.balance_cancelled', $reservationId, $operationKey);

            return $this->reservationResult($reservationId);
        }, 3);
    }


    /**
     * Verify the immutable calendar evidence before cancelling a remaining future AL
     * reservation. Original allocation/debit totals are never rewritten.
     */
    /** Internal read-only proof check. Callers authorize and lock the employee/request/accounts first. */
    public function verifiedCalendarCancellationEvidence(object $reservation, object $revision, Collection $allocations, ?int $currentPartialId = null, bool $afterEnd = false, bool $forUsage = false, bool $lock = true): array
    {
        $this->assertLocal();
        if ($lock && DB::transactionLevel() < 1) throw new DomainException('Semakan sumber memerlukan transaksi.');
        if (!$lock && !$forUsage) throw new DomainException('Semakan pembatalan memerlukan lock transaksi.');
        $result = ['annual' => [], 'tabung' => [], 'debits' => [], 'allocation_ids' => [], 'unposted_annual' => []];
        $cases = DB::table('leave_calendar_approved_refunds')->where('reservation_id', $reservation->id)->orderBy('id')->when($lock, fn($q)=>$q->lockForUpdate())->get();
        $commitment = DB::table('leave_annual_commitments')->where('reservation_id', $reservation->id)->when($lock, fn($q)=>$q->lockForUpdate())->first();
        $commitmentProof = ['units'=>0,'allocation_ids'=>[],'slot_ids'=>[]];
        if ($commitment !== null) {
            $proof = $commitmentProof = app(CalendarCommitmentEvidence::class)->inspect($commitment);
            if ($proof['units'] > 0) {
                if ($allocations->count() !== (int) $reservation->requested_units
                    || (int) $reservation->tabung_units !== 0
                    || DB::table('leave_request_partial_cancellations')->where('request_id', $revision->request_id)
                        ->whereIn('status', ['REQUESTED', 'HR_VERIFIED', 'CONFIRMED'])
                        ->when($currentPartialId !== null, fn ($q) => $q->where('id', '<>', $currentPartialId))->exists()) {
                    throw new DomainException('Bukti komitmen dan kes pembatalan bersaing memerlukan rekonsiliasi HR.');
                }
                $slots = DB::table('leave_active_slots')->where('reservation_id', $reservation->id)->when($lock, fn($q)=>$q->lockForUpdate())->get();
                $byDate = $slots->keyBy(fn ($slot) => $slot->leave_date.':'.$slot->session_code);
                if ($slots->count() !== $allocations->count()) throw new DomainException('Pemetaan sesi komitmen tidak lengkap.');
                foreach ($allocations as $allocation) {
                    $slot = $byDate->get($allocation->leave_date.':'.$allocation->session_code);
                    $removed = in_array((int) $allocation->id, $proof['allocation_ids'], true);
                    if ($slot === null || (int) $slot->employee_id !== (int) $reservation->employee_id
                        || ($removed ? ($slot->status !== 'RELEASED' || ! in_array((int) $slot->id, $proof['slot_ids'], true)) : ($cases->isEmpty() && $slot->status !== 'COMMITTED'))) {
                        throw new DomainException('Sesi efektif komitmen tidak sepadan.');
                    }
                }
                $result['unposted_annual'][(int) $commitment->annual_account_id] = $proof['units'];
                $result['allocation_ids'] = $proof['allocation_ids'];
                if ($cases->isEmpty()) { sort($result['allocation_ids'],SORT_NUMERIC); return $result; }
            }
        }
        if ($cases->isEmpty()) {
            return $result;
        }
        $year = (int) now('Asia/Kuala_Lumpur')->format('Y');
        $mixed = $commitment !== null && (int)$reservation->tabung_units === 0
            && $allocations->every(fn($a)=>(int)$a->leave_year===$year
                || ((int)$a->leave_year===$year+1 && (int)$a->annual_account_id===(int)$commitment->annual_account_id));
        $historicalMixed = $afterEnd && $commitment !== null && $commitmentProof['units'] > 0
            && in_array($commitment->status, ['SETTLED','CANCELLED'], true)
            && (int)$reservation->tabung_units === 0
            && $allocations->every(fn($a)=>$a->allocation_bucket==='ANNUAL'
                && in_array((int)$a->leave_year, [(int)$reservation->leave_year, (int)$reservation->leave_year+1], true)
                && (int)$a->leave_year <= $year);
        if ((!$forUsage && !$historicalMixed && ((int) $reservation->leave_year !== $year
            || (!$mixed && $allocations->contains(fn ($a) => (int) $a->leave_year !== $year))
            || DB::table('leave_annual_year_closes')->where('annual_account_id', $reservation->annual_account_id)->exists()
            || ($commitment !== null && !$mixed)))
            || $allocations->count() !== (int) $reservation->requested_units
            || DB::table('leave_request_partial_cancellations')->where('request_id', $revision->request_id)
                ->whereIn('status', ['REQUESTED', 'HR_VERIFIED', 'CONFIRMED'])
                ->when($currentPartialId !== null, fn ($query) => $query->where('id', '<>', $currentPartialId))->exists()) {
            throw new DomainException('Pembatalan selepas refund kalendar memerlukan rekonsiliasi HR bagi sumber atau kes ini.');
        }
        $proof = DB::table('leave_calendar_approved_refund_slots as f')
            ->join('leave_calendar_approved_refunds as c', 'c.id', '=', 'f.refund_id')
            ->join('leave_ledger_entries as e', 'e.id', '=', 'f.refund_entry_id')
            ->where('c.reservation_id', $reservation->id)->orderBy('f.id')
            ->get(['f.slot_id', 'f.allocation_id', 'f.refund_id', 'f.refund_entry_id', 'e.reverses_entry_id',
                'e.annual_account_id', 'e.tabung_account_id', 'e.source_year', 'e.kind', 'e.signed_half_day_units',
                'e.balance_operation_id']);
        $slots = DB::table('leave_active_slots')->where('reservation_id', $reservation->id)->when($lock, fn($q)=>$q->lockForUpdate())->get();
        $revisionId = DB::table('leave_request_revisions')->where('reservation_id', $reservation->id)
            ->where('request_id', $revision->request_id)->where('revision', $revision->revision)->value('id');
        if ($revisionId === null || $slots->count() !== $allocations->count()
            || $proof->keyBy('slot_id')->count() !== $proof->count()
            || $proof->keyBy('allocation_id')->count() !== $proof->count()) {
            throw new DomainException('Bukti sesi refund kalendar tidak lengkap.');
        }
        $casesById = $cases->keyBy('id');
        $proofByAllocation = $proof->keyBy('allocation_id');
        $slotsByDate = $slots->keyBy(fn ($slot) => $slot->leave_date.':'.$slot->session_code);
        $caseAmounts = [];
        foreach ($allocations as $allocation) {
            $slot = $slotsByDate->get($allocation->leave_date.':'.$allocation->session_code);
            $f = $proofByAllocation->get($allocation->id);
            if (in_array((int)$allocation->id,$commitmentProof['allocation_ids'],true)) {
                if($f!==null||$slot===null||$slot->status!=='RELEASED'||!in_array((int)$slot->id,$commitmentProof['slot_ids'],true))throw new DomainException('Sesi komitmen tidak boleh mempunyai refund debit.');
                continue;
            }
            if (!$forUsage && ($mixed || $historicalMixed) && $f!==null && (int)$allocation->annual_account_id===(int)$commitment->annual_account_id)throw new DomainException('Refund sesi komitmen yang telah diposting selepas pengurangan memerlukan bukti tambahan.');
            if ($slot === null || (int) $slot->employee_id !== (int) $reservation->employee_id
                || ($f === null && $slot->status !== 'COMMITTED')
                || ($f !== null && ($slot->status !== 'RELEASED' || (int) $f->slot_id !== (int) $slot->id))) {
                throw new DomainException('Sesi efektif tidak sepadan dengan bukti refund.');
            }
            if ($f === null) {
                continue;
            }
            $case = $casesById->get($f->refund_id);
            if ($case === null || (int) $case->request_id !== (int) $revision->request_id || (int) $case->revision_id !== (int) $revisionId
                || (int) $case->balance_operation_id !== (int) $f->balance_operation_id
                || $f->kind !== 'approved_leave_calendar_refund' || $f->reverses_entry_id === null
                || (int) $f->signed_half_day_units < 1
                || $f->annual_account_id != $allocation->annual_account_id || $f->tabung_account_id != $allocation->tabung_account_id
                || $f->source_year != $allocation->source_year) {
                throw new DomainException('Sumber refund kalendar tidak sepadan dengan debit asal.');
            }
            $result['allocation_ids'][] = (int) $allocation->id;
            $bucket = $allocation->allocation_bucket === 'ANNUAL' ? 'annual' : 'tabung';
            $source = (int) ($bucket === 'annual' ? $allocation->annual_account_id : $allocation->source_year);
            $result[$bucket][$source] = ($result[$bucket][$source] ?? 0) + 1;
            $caseAmounts[$case->id][$bucket] = ($caseAmounts[$case->id][$bucket] ?? 0) + 1;
            $result['debits'][(int) $f->reverses_entry_id][(int) $f->refund_entry_id] =
                ($result['debits'][(int) $f->reverses_entry_id][(int) $f->refund_entry_id] ?? 0) + 1;
        }
        foreach ($cases as $case) {
            if ((int) $case->annual_units !== ($caseAmounts[$case->id]['annual'] ?? 0)
                || (int) $case->tabung_units !== ($caseAmounts[$case->id]['tabung'] ?? 0)
                || (int) $case->annual_units + (int) $case->tabung_units < 1) {
                throw new DomainException('Jumlah refund kalendar tidak sepadan dengan bukti sesi.');
            }
        }
        if ($proof->count() !== array_sum($result['annual']) + array_sum($result['tabung'])) {
            throw new DomainException('Bukti refund kalendar mempunyai sesi yang tidak dikenali.');
        }
        sort($result['allocation_ids'],SORT_NUMERIC);
        foreach (['annual','tabung','debits','unposted_annual'] as $key) ksort($result[$key],SORT_NUMERIC);
        foreach ($result['debits'] as &$entries) ksort($entries,SORT_NUMERIC);
        unset($entries);
        return $result;
    }

    private function matchesCalendarReversal(object $usage, array $debits, int $expectedUnits): bool
    {
        $expected = $debits[(int) $usage->id] ?? [];
        $entries = DB::table('leave_ledger_entries')->where('reverses_entry_id', $usage->id)->lockForUpdate()->get();
        if (array_sum($expected) !== $expectedUnits || $entries->count() !== count($expected)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry->kind !== 'approved_leave_calendar_refund'
                || (int) $entry->signed_half_day_units !== ($expected[(int) $entry->id] ?? 0)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int,refunded_units:int}
     */
    public function refundPartiallyCancelledAnnualLeave(int $actorId, int $reservationId, int $partialCancellationId, int $assignmentId, string $operationKey): array
    {
        $this->assertLocal();
        $this->validateKeys((string) $reservationId, $operationKey);
        if ($partialCancellationId < 1 || $assignmentId < 1) {
            throw new DomainException('A verified partial cancellation and current General Manager assignment are required.');
        }

        return DB::transaction(function () use ($actorId, $reservationId, $partialCancellationId, $assignmentId, $operationKey): array {
            foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) {
                    throw new RuntimeException('Leave calendar, schedule, and assignment guards must be available for partial cancellation.');
                }
            }
            $candidate = DB::table('leave_reservations')->where('id', $reservationId)->first();
            if ($candidate === null) {
                throw new DomainException('The reservation does not exist.');
            }
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            if ($employee === null) {
                throw new DomainException('A consistent employee reservation is required.');
            }
            $lockedAccounts = $this->lockReservationAccounts($candidate, $employee);
            $annual = $lockedAccounts['annual_accounts']->get((int) $candidate->annual_account_id);
            $tabung = $lockedAccounts['tabung'];
            $reservation = DB::table('leave_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            $partialCancellation = DB::table('leave_request_partial_cancellations')->where('id', $partialCancellationId)->lockForUpdate()->first();
            $requestRevision = DB::table('leave_request_revisions as revision')
                ->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
                ->where('revision.reservation_id', $reservationId)
                ->where('revision.id', $partialCancellation?->revision_id)
                ->lockForUpdate()
                ->first([
                    'request.id as request_id', 'request.leave_type', 'request.status', 'request.current_revision',
                    'request.requester_user_id', 'revision.revision',
                ]);
            if ($reservation === null || (int) $annual->leave_year !== (int) $reservation->leave_year
                || $partialCancellation === null || $partialCancellation->status !== 'CONFIRMED'
                || (int) $partialCancellation->general_manager_user_id !== $actorId
                || (int) $partialCancellation->general_manager_assignment_id !== $assignmentId
                || $requestRevision === null || $requestRevision->leave_type !== 'AL' || $requestRevision->status !== 'APPROVED'
                || (int) $requestRevision->current_revision !== (int) $requestRevision->revision
                || ($partialCancellation->case_kind === 'ORDINARY' && (int) $partialCancellation->requested_by !== (int) $requestRevision->requester_user_id)
                || ($partialCancellation->case_kind === 'AFTER_END' && ($partialCancellation->evidence_reference === null
                    || (int) $partialCancellation->requested_by === (int) $requestRevision->requester_user_id
                    || (int) $partialCancellation->requested_by === (int) $partialCancellation->hr_verified_by
                    || (int) $partialCancellation->requested_by === $actorId || (int) $partialCancellation->hr_verified_by === $actorId))
                || $reservation->status !== 'COMMITTED'
                || (int) $partialCancellation->unused_half_day_units < 1) {
                throw new DomainException('A current, verified partial cancellation confirmed by the General Manager is required.');
            }
            $allocations = Schema::hasTable('leave_reservation_slot_allocations')
                ? DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservationId)->orderBy('leave_year')->orderBy('leave_date')->orderBy('session_code')->lockForUpdate()->get()
                : collect();
            $annualUnitsByAccount = $this->assertSlotAllocationConsistency($reservation, $employee, $tabung, $lockedAccounts['annual_accounts'], $allocations);
            $this->assertGeneralManagerAssignment($actorId, $assignmentId, $employee);

            $unusedUnits = (int) $partialCancellation->unused_half_day_units;
            $payload = [
                'actor_id' => $actorId,
                'assignment_id' => $assignmentId,
                'partial_cancellation_id' => $partialCancellationId,
                'reservation_id' => $reservationId,
                'unused_half_day_units' => $unusedUnits,
            ];
            $operation = $this->startOperation($operationKey, 'PARTIAL_CANCEL_AL', $payload, (int) $employee->id, $actorId);
            if ($operation['replay']) {
                return [...$this->reservationResult((int) $operation['event']->reservation_id), 'refunded_units' => $unusedUnits];
            }
            $calendar = $this->verifiedCalendarCancellationEvidence($reservation, $requestRevision, $allocations, $partialCancellationId, $partialCancellation->case_kind === 'AFTER_END');
            if ($partialCancellation->case_kind === 'AFTER_END'
                && DB::table('leave_annual_commitments')->where('reservation_id',$reservationId)->where('status','COMMITTED')->exists()) {
                throw new DomainException('Selesaikan kredit tahunan sebelum pelarasan khas komitmen.');
            }
            $unusedUnitsByAccount = [];
            $unusedTabungBySource = [];
            $originalTabungBySource = $this->tabungUnitsBySource($reservation, $allocations);
            $returnSession = $partialCancellation->actual_return_session;
            $isUnused = fn ($slot): bool => $slot->leave_date > $partialCancellation->actual_return_date
                || ($slot->leave_date === $partialCancellation->actual_return_date
                    && ($returnSession === 'AM' || ($returnSession === 'PM' && $slot->session_code === 'PM')));
            if ($allocations->isEmpty()) {
                if ((int) $reservation->tabung_units !== 0) {
                    throw new DomainException('Mixed legacy reservations require an exact source map.');
                }
                $unusedUnitsByAccount[(int) $reservation->annual_account_id] = $unusedUnits;
            } else {
                foreach ($allocations as $allocation) {
                    if (! $isUnused($allocation) || in_array((int) $allocation->id, $calendar['allocation_ids'], true)) {
                        continue;
                    }
                    if ($allocation->allocation_bucket === 'ANNUAL') {
                        $accountId = (int) $allocation->annual_account_id;
                        $unusedUnitsByAccount[$accountId] = ($unusedUnitsByAccount[$accountId] ?? 0) + 1;
                    } else {
                        $sourceYear = (int) $allocation->source_year;
                        $unusedTabungBySource[$sourceYear] = ($unusedTabungBySource[$sourceYear] ?? 0) + 1;
                    }
                }
                if (array_sum($unusedUnitsByAccount) + array_sum($unusedTabungBySource) !== $unusedUnits) {
                    throw new DomainException('Verified unused sessions do not match the original source map.');
                }
            }
            $currentYear = (int) now('Asia/Kuala_Lumpur')->format('Y');
            // Original-year accounts remain authoritative. Closed-year refunds are reconciled
            // in this same operation; unposted commitments are handled without ledger credit.
            $historicalRefunds = [];
            $postedUnitsByAccount = $annualUnitsByAccount;
            $tabungExcess = 0;
            if ($unusedTabungBySource !== []) {
                $cap = (new TabungCapacity)->confirmedCapFor((int) $employee->id, $currentYear);
                $posted = $this->totals->forAccounts((int) $annual->id, (int) $tabung->id)['tabung_half_day_units'];
                if ($cap === null || $posted < 0 || $posted > $cap) {
                    throw new DomainException('Sahkan had dan baki Tabung semasa sebelum pemulangan.');
                }
                $tabungExcess = max(0, $posted + array_sum($unusedTabungBySource) - $cap);
            }
            $slotQuery = DB::table('leave_active_slots')->where('reservation_id', $reservationId)->where('status', 'COMMITTED');
            $refundSlots = $slotQuery->get()->filter($isUnused);
            if ($refundSlots->count() !== $unusedUnits) {
                throw new DomainException('Sesi telah dipulangkan atau tidak sepadan dengan rekod kelulusan.');
            }

            $committedEvent = DB::table('leave_reservation_events')->where('reservation_id', $reservationId)
                ->where('event_code', 'COMMITTED')->lockForUpdate()->first();
            if ($committedEvent === null) {
                throw new RuntimeException('The approved reservation has no committed balance event.');
            }
            $usageEntries = DB::table('leave_ledger_entries')->where('balance_operation_id', $committedEvent->balance_operation_id)
                ->where('kind', 'approved_leave_use')->lockForUpdate()->get();
            $commitment = DB::table('leave_annual_commitments')->where('reservation_id', $reservationId)->lockForUpdate()->first();
            if ($commitment !== null) {
                $accountId = (int) $commitment->annual_account_id;
                if (($annualUnitsByAccount[$accountId] ?? 0) !== (int) $commitment->units
                    || (int) $commitment->approval_operation_id !== (int) $committedEvent->balance_operation_id) {
                    throw new DomainException('Komitmen tidak sepadan dengan sumber sesi asal.');
                }
                $effectiveCommitment = (int) $commitment->units - ($calendar['unposted_annual'][$accountId] ?? 0);
                if ($commitment->status === 'COMMITTED') {
                    $refund = $unusedUnitsByAccount[$accountId] ?? 0;
                    if ($usageEntries->contains(fn ($entry): bool => (int) $entry->annual_account_id === $accountId)
                        || DB::table('leave_ledger_entries')->where('annual_account_id', $accountId)->where('kind', 'annual_entitlement_credit')->exists()) {
                        throw new DomainException('Komitmen belum dipos mempunyai rekod debit atau kredit yang tidak konsisten.');
                    }
                    if ($effectiveCommitment < 1 || ($refund !== 0 && $refund !== $effectiveCommitment)) {
                        throw new DomainException('Sebahagian komitmen belum dipos masih digunakan. Kredit tahun tersebut dan selesaikan komitmen dahulu, kemudian sahkan semula.');
                    }
                    if ($refund > 0) {
                        DB::table('leave_annual_commitments')->where('id', $commitment->id)->update([
                            'status' => 'CANCELLED', 'cancel_operation_id' => $operation['id'], 'resolved_at' => now(),
                        ]);
                        $this->audit('hr.leave.future_commitment_cancelled', $reservationId, $operationKey);
                    }
                    unset($postedUnitsByAccount[$accountId], $unusedUnitsByAccount[$accountId]);
                } elseif ($commitment->status === 'SETTLED') {
                    $postedUnitsByAccount[$accountId] = $effectiveCommitment;
                    if ($effectiveCommitment < 1 || ! $usageEntries->contains(fn ($entry): bool => (int) $entry->id === (int) $commitment->settled_ledger_entry_id
                        && (int) $entry->annual_account_id === $accountId && (int) $entry->signed_half_day_units === -$effectiveCommitment)) {
                        throw new DomainException('Debit komitmen yang telah diselesaikan tidak ditemui.');
                    }
                } elseif ($commitment->status === 'CANCELLED' && $effectiveCommitment === 0
                    && isset($calendar['unposted_annual'][$accountId]) && ($unusedUnitsByAccount[$accountId] ?? 0) === 0) {
                    unset($postedUnitsByAccount[$accountId], $unusedUnitsByAccount[$accountId]);
                } else {
                    throw new DomainException('Komitmen telah dibatalkan sebelum ini.');
                }
            }
            $usageEntriesByAnnualAccount = $usageEntries->whereNotNull('annual_account_id')->keyBy('annual_account_id');
            $tabungUsage = $usageEntries->whereNotNull('tabung_account_id')->keyBy('source_year');
            if ($usageEntries->count() !== count($postedUnitsByAccount) + count($originalTabungBySource)
                || $usageEntriesByAnnualAccount->count() !== count($postedUnitsByAccount) || $tabungUsage->count() !== count($originalTabungBySource)) {
                throw new DomainException('The original annual usage entries do not match the per-date source allocation.');
            }
            foreach ($postedUnitsByAccount as $accountId => $originalUnits) {
                $usage = $usageEntriesByAnnualAccount->get($accountId);
                if ($usage === null || $usage->tabung_account_id !== null || (int) $usage->signed_half_day_units !== -$originalUnits
                    || $usage->source_year !== null || $usage->reverses_entry_id !== null) {
                    throw new DomainException('An original Annual Leave usage entry does not match its source allocation.');
                }
                if ($calendar['allocation_ids'] !== [] && ! $this->matchesCalendarReversal($usage, $calendar['debits'], $calendar['annual'][$accountId] ?? 0)) {
                    throw new DomainException('Reversal AL terdahulu tidak sepadan dengan bukti kalendar.');
                }
                $refundUnits = $unusedUnitsByAccount[$accountId] ?? 0;
                if ($refundUnits < 1) {
                    continue;
                }
                $alreadyReversed = $this->integerTotal((string) DB::table('leave_ledger_entries')->where('reverses_entry_id', $usage->id)
                    ->selectRaw('CAST(COALESCE(SUM(signed_half_day_units), 0) AS CHAR) AS units')->value('units'));
                if ($alreadyReversed < 0 || $alreadyReversed + $refundUnits > abs((int) $usage->signed_half_day_units)) {
                    throw new DomainException('The partial refund would exceed the original Annual Leave usage.');
                }
                $accountYear = (int) $lockedAccounts['annual_accounts']->get($accountId)->leave_year;
                if ($accountYear > $currentYear) {
                    throw new DomainException('Debit AL tahun hadapan tidak boleh dipulangkan sebagai AL semasa.');
                }
                if ($accountYear < $currentYear) {
                    $closed = DB::table('leave_annual_year_closes')->where('annual_account_id', $accountId)->first();
                    $posted = $this->totals->forAccounts((int) $accountId, (int) $tabung->id);
                    $pending = $this->totals->pendingAnnualUnits((int) $accountId);
                    if ($closed === null || (int) $closed->employee_id !== (int) $employee->id
                        || (int) $closed->tabung_account_id !== (int) $tabung->id || $posted['annual_half_day_units'] < $pending) {
                        throw new DomainException('Tahun asal belum ditutup atau mempunyai defisit. Rujuk proses rekonsiliasi HR.');
                    }
                    $historicalRefunds[$accountId] = ['year' => $accountYear, 'units' => $refundUnits,
                        'annual_before' => $posted['annual_half_day_units'], 'pending' => $pending];
                }
                DB::table('leave_ledger_entries')->insert([
                    'annual_account_id' => $accountId,
                    'balance_operation_id' => $operation['id'],
                    'signed_half_day_units' => $refundUnits,
                    'kind' => 'approved_leave_partial_cancellation',
                    'source_year' => null,
                    'operation_key' => $allocations->isEmpty() ? $operationKey.':annual' : $operationKey.':annual:'.$accountYear,
                    'reverses_entry_id' => $usage->id,
                    'actor_id' => $actorId,
                ]);
            }
            foreach ($originalTabungBySource as $sourceYear => $originalUnits) {
                $usage = $tabungUsage->get($sourceYear);
                if ($usage === null || (int) $usage->tabung_account_id !== (int) $tabung->id
                    || $usage->annual_account_id !== null || (int) $usage->signed_half_day_units !== -$originalUnits || $usage->reverses_entry_id !== null) {
                    throw new DomainException('The original Tabung usage does not match its source map.');
                }
                if ($calendar['allocation_ids'] !== [] && ! $this->matchesCalendarReversal($usage, $calendar['debits'], $calendar['tabung'][$sourceYear] ?? 0)) {
                    throw new DomainException('Reversal Tabung terdahulu tidak sepadan dengan bukti kalendar.');
                }
                $refundUnits = $unusedTabungBySource[$sourceYear] ?? 0;
                if ($refundUnits === 0) {
                    continue;
                }
                $reversed = (int) DB::table('leave_ledger_entries')->where('reverses_entry_id', $usage->id)->sum('signed_half_day_units');
                if ($reversed < 0 || $reversed + $refundUnits > $originalUnits) {
                    throw new DomainException('Partial refund exceeds original Tabung usage.');
                }
                DB::table('leave_ledger_entries')->insert([
                    'tabung_account_id' => $tabung->id, 'balance_operation_id' => $operation['id'],
                    'signed_half_day_units' => $refundUnits, 'kind' => 'approved_leave_partial_cancellation',
                    'source_year' => $sourceYear, 'operation_key' => $operationKey.':tabung:'.$sourceYear,
                    'reverses_entry_id' => $usage->id, 'actor_id' => $actorId,
                ]);
            }
            if ($tabungExcess > 0) {
                foreach ($this->totals->allocateTabungFifo((int) $tabung->id, $tabungExcess) as $sourceYear => $units) {
                    DB::table('leave_ledger_entries')->insert([
                        'tabung_account_id' => $tabung->id, 'balance_operation_id' => $operation['id'],
                        'signed_half_day_units' => -$units, 'kind' => 'tabung_cancellation_excess_disposal',
                        'source_year' => $sourceYear, 'operation_key' => $operationKey.':excess:'.$sourceYear, 'actor_id' => $actorId,
                    ]);
                }
                $this->audit('hr.leave.tabung_excess_disposed', $reservationId, $operationKey);
            }
            // TB-Q04/Q05: only the newly returned historical AL is eligible, never old burned amounts.
            // Reconcile after Tabung source returns/disposals, using actual current capacity.
            if ($historicalRefunds !== []) {
                $rate = (new TabungCapacity)->confirmedRateFor((int) $employee->id, $currentYear);
                if ($rate === null) {
                    throw new DomainException('Sahkan kadar penuh Tabung berkuat kuasa sebelum rekonsiliasi.');
                }
                $cap = (int) $rate->annual_rate_units;
                uasort($historicalRefunds, fn (array $left, array $right): int => $left['year'] <=> $right['year']);
                foreach ($historicalRefunds as $accountId => $history) {
                    $posted = $this->totals->forAccounts((int) $accountId, (int) $tabung->id);
                    $before = $posted['tabung_half_day_units'];
                    $eligible = $history['units'];
                    if ($before < 0 || $before > $cap
                        || $posted['annual_half_day_units'] !== $history['annual_before'] + $eligible
                        || $this->totals->pendingAnnualUnits((int) $accountId) !== $history['pending']) {
                        throw new DomainException('Baki untuk rekonsiliasi tidak konsisten.');
                    }
                    $transfer = min($eligible, $cap - $before);
                    $burn = $eligible - $transfer;
                    $sourceYear = $history['year'];
                    if ($transfer > 0) {
                        DB::table('leave_ledger_entries')->insert([
                            'annual_account_id' => $accountId, 'balance_operation_id' => $operation['id'],
                            'signed_half_day_units' => -$transfer, 'kind' => 'annual_reconcile_transfer_out',
                            'source_year' => null, 'operation_key' => $operationKey.':ro:'.$sourceYear, 'actor_id' => $actorId,
                        ]);
                        DB::table('leave_ledger_entries')->insert([
                            'tabung_account_id' => $tabung->id, 'balance_operation_id' => $operation['id'],
                            'signed_half_day_units' => $transfer, 'kind' => 'annual_reconcile_transfer_in',
                            'source_year' => $sourceYear, 'operation_key' => $operationKey.':ri:'.$sourceYear, 'actor_id' => $actorId,
                        ]);
                    }
                    if ($burn > 0) {
                        DB::table('leave_ledger_entries')->insert([
                            'annual_account_id' => $accountId, 'balance_operation_id' => $operation['id'],
                            'signed_half_day_units' => -$burn, 'kind' => 'annual_reconcile_burn',
                            'source_year' => null, 'operation_key' => $operationKey.':rb:'.$sourceYear, 'actor_id' => $actorId,
                        ]);
                    }
                    DB::table('leave_partial_refund_reconciliations')->insert([
                        'partial_cancellation_id' => $partialCancellationId, 'balance_operation_id' => $operation['id'],
                        'annual_account_id' => $accountId, 'tabung_account_id' => $tabung->id,
                        'source_year' => $sourceYear, 'cap_units' => $cap, 'cap_effective_from' => $rate->effective_from,
                        'annual_before' => $history['annual_before'], 'annual_pending' => $history['pending'],
                        'tabung_before' => $before, 'eligible_units' => $eligible, 'transfer_units' => $transfer,
                        'burn_units' => $burn, 'actor_id' => $actorId, 'created_at' => now(),
                    ]);
                    $this->audit('hr.leave.partial_refund_reconciled', $reservationId, $operationKey);
                }
            }
            $releasedSlots = DB::table('leave_active_slots')->where('reservation_id', $reservationId)->where('status', 'COMMITTED')
                ->whereIn('id', $refundSlots->pluck('id'))
                ->update(['status' => 'RELEASED', 'active_slot_key' => null, 'resolved_at' => now()]);
            if ($releasedSlots !== $unusedUnits) {
                throw new RuntimeException('The confirmed unused sessions and released slot claims do not match.');
            }
            $this->recordEvent($reservationId, $operation['id'], 'PARTIAL_REFUND', $actorId);
            $this->audit($partialCancellation->case_kind === 'AFTER_END' ? 'hr.leave.special_adjustment_refunded' : 'hr.leave.partial_cancellation_refunded', $reservationId, $operationKey);

            return [...$this->reservationResult($reservationId), 'refunded_units' => $unusedUnits];
        }, 3);
    }

    /** @param array<string, mixed> $payload
     * @return array{id:int,event:?stdClass,replay:bool}
     */
    private function startOperation(string $key, string $type, array $payload, int $employeeId, int $actorId): array
    {
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $inserted = DB::table('leave_balance_operations')->insertOrIgnore([
            'employee_id' => $employeeId,
            'actor_id' => $actorId,
            'operation_key' => $key,
            'operation_type' => $type,
            'payload_hash' => $hash,
            'created_at' => now(),
        ]);
        $operation = DB::table('leave_balance_operations')->where('operation_key', $key)->lockForUpdate()->first();
        if ($operation === null || (int) $operation->employee_id !== $employeeId || (int) $operation->actor_id !== $actorId
            || $operation->operation_type !== $type || ! hash_equals($operation->payload_hash, $hash)) {
            throw new DomainException('The idempotency key was already used for a different balance operation.');
        }

        if ($inserted === 0) {
            $event = DB::table('leave_reservation_events')->where('balance_operation_id', $operation->id)->first();
            if ($event === null) {
                throw new RuntimeException('A completed balance operation has no reservation event.');
            }

            return ['id' => (int) $operation->id, 'event' => $event, 'replay' => true];
        }

        return ['id' => (int) $operation->id, 'event' => null, 'replay' => false];
    }

    /**
     * @param  array<array-key, mixed>  $requestedSlots
     * @return list<array{date:string,session:string}>
     */
    private function normalizeSlots(array $requestedSlots): array
    {
        if (! array_is_list($requestedSlots) || $requestedSlots === []) {
            throw new DomainException('At least one requested half-day session is required.');
        }
        $normalized = [];
        $seen = [];
        foreach ($requestedSlots as $slot) {
            if (! is_array($slot) || ! isset($slot['date'], $slot['session']) || ! is_string($slot['date']) || ! is_string($slot['session'])) {
                throw new DomainException('Each requested session must contain a date and session code.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $slot['date'], new DateTimeZone('Asia/Kuala_Lumpur'));
            if ($date === false || $date->format('Y-m-d') !== $slot['date'] || ! in_array($slot['session'], ['AM', 'PM'], true)) {
                throw new DomainException('A valid calendar date and AM/PM session are required.');
            }
            $key = $slot['date'].':'.$slot['session'];
            if (isset($seen[$key])) {
                throw new DomainException('A requested half-day session cannot be duplicated.');
            }
            $seen[$key] = true;
            $normalized[] = ['date' => $slot['date'], 'session' => $slot['session']];
        }
        usort($normalized, fn (array $left, array $right): int => [$left['date'], $left['session']] <=> [$right['date'], $right['session']]);

        return $normalized;
    }

    private function lockRequestImpactGuards(): void
    {
        foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard'] as $table) {
            if (! Schema::hasTable($table) || DB::table($table)->where('id', 1)->lockForUpdate()->first() === null) {
                throw new RuntimeException('Leave calendar and schedule impact guards must be available before reservation.');
            }
        }
        if (! Schema::hasTable('leave_calendar_usage_snapshots') || ! Schema::hasTable('leave_employee_history_markers')) {
            throw new RuntimeException('Leave impact snapshot and employee history tables must be available before reservation.');
        }
    }

    /** @param list<array{date:string,session:string}> $slots */
    private function assertNoActiveSlotConflicts(int $employeeId, array $slots): void
    {
        foreach ($slots as $slot) {
            if (DB::table('leave_active_slots')->where('employee_id', $employeeId)
                ->where('leave_date', $slot['date'])->where('session_code', $slot['session'])
                ->where('active_slot_key', 1)->exists()) {
                throw new DomainException('The requested session overlaps active or approved leave.');
            }
        }
    }

    /** @param list<array{date:string,session:string}> $slots */
    private function recordActiveSlots(int $reservationId, int $employeeId, array $slots): void
    {
        $now = now();
        DB::table('leave_active_slots')->insert(array_map(fn (array $slot): array => [
            'reservation_id' => $reservationId,
            'employee_id' => $employeeId,
            'leave_date' => $slot['date'],
            'session_code' => $slot['session'],
            'active_slot_key' => 1,
            'status' => 'ACTIVE',
            'created_at' => $now,
        ], $slots));
    }

    /** @param list<array{date:string,session:string}> $slots */
    private function recordUsageSnapshots(int $employeeId, int $actorId, string $requestKey, int $revision, array $slots): int
    {
        $markerId = DB::table('leave_employee_history_markers')->insertGetId([
            'employee_id' => $employeeId,
            'request_key' => $requestKey,
            'revision' => $revision,
            'actor_id' => $actorId,
            'created_at' => now(),
        ]);
        $byDate = [];
        foreach ($slots as $slot) {
            $byDate[$slot['date']][] = $slot;
        }
        foreach ($byDate as $date => $dateSlots) {
            $schedule = $this->versions->workingScheduleFor($date);
            $calendar = $this->versions->calendarFor($date);
            $eligibleUnits = $this->sessionCounter->countUnits($dateSlots, $schedule->working_weekdays, $calendar['holidays']);
            if ($eligibleUnits !== count($dateSlots)) {
                throw new DomainException('Requested sessions must fall on configured working days outside the confirmed holiday calendar.');
            }
            DB::table('leave_calendar_usage_snapshots')->insert([
                'history_marker_id' => $markerId,
                'employee_id' => $employeeId,
                'leave_date' => $date,
                'leave_units' => count($dateSlots),
                'calendar_version_id' => $calendar['version']->id,
                'policy_version_id' => $schedule->id,
                'created_at' => now(),
            ]);
        }

        return $markerId;
    }

    /** Per-slot allocation is authoritative; the header stores the oldest source for compatibility. */
    private function tabungUnitsBySource(stdClass $reservation, Collection $allocations): array
    {
        if ($allocations->isEmpty()) {
            if ((int) $reservation->tabung_units === 0) {
                return [];
            }
            if ($reservation->tabung_source_year === null) {
                throw new DomainException('Missing legacy Tabung source.');
            }
            return [(int) $reservation->tabung_source_year => (int) $reservation->tabung_units];
        }
        $result = [];
        foreach ($allocations as $allocation) {
            if ($allocation->allocation_bucket === 'TABUNG') {
                $year = (int) $allocation->source_year;
                $result[$year] = ($result[$year] ?? 0) + (int) $allocation->units;
            }
        }
        ksort($result, SORT_NUMERIC);

        return $result;
    }

    private function appendTabungUsage(stdClass $reservation, Collection $allocations, int $operationId, int $actorId, string $operationKey, string $kind): void
    {
        $sources = $this->tabungUnitsBySource($reservation, $allocations);
        $holds = $this->totals->pendingTabungBySource((int) $reservation->tabung_account_id);
        foreach ($sources as $year => $units) {
            $balance = (int) DB::table('leave_ledger_entries')->where('tabung_account_id', $reservation->tabung_account_id)
                ->where('source_year', $year)->sum('signed_half_day_units');
            if ($balance < ($holds[$year] ?? 0) || ($holds[$year] ?? 0) < $units) {
                throw new DomainException('Tabung source reservation is no longer covered.');
            }
            $entry = (object) ['tabung_account_id' => $reservation->tabung_account_id, 'tabung_units' => $units];
            $key = count($sources) === 1 ? $operationKey : $operationKey.':'.$year;
            $this->appendUsageEntry($entry, $operationId, $actorId, $key, 'tabung_account_id', 'tabung_units', $year, $kind);
        }
    }

    private function appendUsageEntry(stdClass $reservation, int $operationId, int $actorId, string $operationKey, string $accountColumn, string $unitsColumn, ?int $sourceYear, string $kind = 'approved_leave_use'): void
    {
        $units = (int) $reservation->{$unitsColumn};
        if ($units === 0) {
            return;
        }
        $suffix = $accountColumn === 'annual_account_id' ? 'annual' : 'tabung';
        DB::table('leave_ledger_entries')->insert([
            $accountColumn => $reservation->{$accountColumn},
            'balance_operation_id' => $operationId,
            'signed_half_day_units' => -$units,
            'kind' => $kind,
            'source_year' => $sourceYear,
            'operation_key' => $operationKey.':'.$suffix,
            'actor_id' => $actorId,
        ]);
    }

    private function assertFinalApprover(int $actorId, stdClass $employee, ?int $assignmentId): void
    {
        $this->assertActiveActor($actorId);
        if ($assignmentId === null || (int) $employee->user_id === $actorId) {
            throw new DomainException('A distinct, assigned final approver is required.');
        }
        $today = now()->toDateString();
        $assignment = DB::table('approval_assignments')->where('id', $assignmentId)->where('user_id', $actorId)
            ->whereIn('office_code', ['PB', 'SECRETARY_ALK'])->where('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->lockForUpdate()->first();
        if ($assignment === null) {
            throw new DomainException('A current final-approval office assignment is required.');
        }
    }

    private function assertGeneralManagerAssignment(int $actorId, int $assignmentId, stdClass $employee): void
    {
        $this->assertActiveActor($actorId);
        if ((int) $employee->user_id === $actorId) {
            throw new DomainException('A General Manager cannot confirm cancellation of their own leave request.');
        }
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $activeGeneralManagers = DB::table('approval_assignments')->where('office_code', 'PB')
            ->where('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->lockForUpdate()->get(['id', 'user_id']);
        $assignment = $activeGeneralManagers->firstWhere('id', $assignmentId);
        if ($activeGeneralManagers->count() !== 1 || $assignment === null || (int) $assignment->user_id !== $actorId) {
            throw new DomainException('Exactly one current General Manager assignment is required to confirm cancellation.');
        }
    }

    private function assertAssignedReviewer(int $actorId, stdClass $employee, ?int $assignmentId): void
    {
        $this->assertActiveActor($actorId);
        if ($assignmentId === null || (int) $employee->user_id === $actorId) {
            throw new DomainException('A distinct, assigned reviewer is required to return leave for correction.');
        }
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $assignment = DB::table('approval_assignments')->where('id', $assignmentId)->where('user_id', $actorId)
            ->whereIn('office_code', ['PU', 'PB', 'SECRETARY_ALK'])->where('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->lockForUpdate()->first();
        if ($assignment === null) {
            throw new DomainException('The current assigned reviewer is required to return leave for correction.');
        }
    }

    private function assertCalendarCase(int $caseId, int $actorId, stdClass $employee): stdClass
    {
        $user = \App\Models\User::query()->find($actorId);
        if ($user === null || ! $user->can('leave.calendar.manage') || ! $user->can('leave.reports.view')
            || (int) $employee->user_id === $actorId) {
            throw new DomainException('Authorized HR calendar reconciliation of another employee is required.');
        }
        $case = DB::table('leave_calendar_pending_cases as c')
            ->join('leave_requests as r', 'r.id', '=', 'c.request_id')
            ->join('leave_request_revisions as old', 'old.id', '=', 'c.old_revision_id')
            ->join('leave_calendar_supersessions as s', 's.replacement_version_id', '=', 'c.calendar_version_id')
            ->join('leave_annual_accounts as new_annual', 'new_annual.id', '=', 'c.annual_account_id')
            ->join('leave_tabung_accounts as source_tabung', 'source_tabung.id', '=', 'c.tabung_account_id')
            ->whereColumn('new_annual.employee_id', 'r.employee_id')->whereColumn('source_tabung.employee_id', 'r.employee_id')
            ->where('c.id', $caseId)->where('c.actor_id', $actorId)->where('s.activated_by', $actorId)
            ->where('r.employee_id', $employee->id)->whereColumn('old.revision', 'r.current_revision')
            ->whereColumn('old.request_id', 'r.id')->whereColumn('old.reservation_id', 'c.old_reservation_id')
            ->whereIn('r.leave_type', ['AL','EL'])->where('r.current_step_order', '>=', 1)->where('r.attendance_review_required', false)
            ->whereIn('r.status', ['WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL'])
            ->first(['c.*', 'r.request_key', 'r.current_step_order', 'r.status as request_status', 'r.leave_type', 'old.revision as old_revision_number']);
        if ($case === null) {
            throw new DomainException('Calendar reconciliation case is no longer valid for the current pending revision.');
        }
        if ($case->leave_type === 'EL' && (! $user->can('leave.attendance.review') || (int) $case->new_units < 1
            || ! DB::table('leave_calendar_pending_el_evidence')->where('case_id', $caseId)
                ->where('actor_id', $actorId)->where('new_slots_hash', $case->new_slots_hash)->exists())) {
            throw new DomainException('Bukti HR khusus untuk penggantian tempahan EL diperlukan.');
        }
        CalendarPendingReconciliation::supportHistory((int) $case->old_revision_id, (int) $case->current_step_order, $case->request_status);

        return $case;
    }

    private function assertActiveActor(int $actorId): void
    {
        $actor = DB::table('users')->where('id', $actorId)->first(['status', 'username']);
        if ($actor === null || $actor->status !== 'ACTIVE' || $actor->username === null) {
            throw new DomainException('An active account is required for leave balance operations.');
        }
    }

    private function assertAuthorizedHrRecorder(int $actorId): void
    {
        if (! DB::table('permissions')->where('name', 'leave.request.record-on-behalf')->where('guard_name', 'web')->exists()) {
            throw new DomainException('The local-only HR-assisted submission permission is not configured.');
        }
        $lockedActor = DB::table('users')->where('id', $actorId)->lockForUpdate()->first(['status', 'username']);
        $actor = User::query()->find($actorId);
        if ($lockedActor === null || $lockedActor->status !== 'ACTIVE' || $lockedActor->username === null
            || $actor === null || $actor->status !== 'ACTIVE' || $actor->username === null
            || ! $actor->hasPermissionTo('leave.request.record-on-behalf', 'web')) {
            throw new DomainException('An active account with explicit HR-assisted submission authority is required.');
        }
    }

    private function resolveReservation(int $reservationId, string $status): void
    {
        $reservation = DB::table('leave_reservations')->where('id', $reservationId)->first(['requested_units']);
        if ($reservation === null) {
            throw new RuntimeException('The balance reservation is missing during its terminal transition.');
        }
        $updated = DB::table('leave_reservations')->where('id', $reservationId)->update([
            'status' => $status,
            'active_request_key' => null,
            'resolved_at' => now(),
        ]);
        if ($updated !== 1) {
            throw new RuntimeException('The balance reservation did not transition exactly once.');
        }
        $slotUpdates = DB::table('leave_active_slots')->where('reservation_id', $reservationId)->where('status', 'ACTIVE')
            ->update([
                'status' => $status,
                'active_slot_key' => $status === 'RELEASED' ? null : 1,
                'resolved_at' => now(),
            ]);
        if ($slotUpdates !== (int) $reservation->requested_units) {
            throw new RuntimeException('The reservation slot claims did not transition atomically.');
        }
    }

    private function recordEvent(int $reservationId, int $operationId, string $eventCode, int $actorId): void
    {
        DB::table('leave_reservation_events')->insert([
            'reservation_id' => $reservationId,
            'balance_operation_id' => $operationId,
            'event_code' => $eventCode,
            'actor_id' => $actorId,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{annual_accounts:Collection<int, stdClass>,tabung:stdClass}
     */
    private function lockReservationAccounts(stdClass $candidate, stdClass $employee): array
    {
        $annualAccountIds = [(int) $candidate->annual_account_id];
        if (Schema::hasTable('leave_reservation_slot_allocations')) {
            $annualAccountIds = array_merge($annualAccountIds, DB::table('leave_reservation_slot_allocations')
                ->where('reservation_id', $candidate->id)->where('allocation_bucket', 'ANNUAL')
                ->pluck('annual_account_id')->map(fn (mixed $id): int => (int) $id)->all());
        }
        $annualAccountIds = array_values(array_unique($annualAccountIds));
        sort($annualAccountIds, SORT_NUMERIC);
        $annualAccounts = DB::table('leave_annual_accounts')->whereIn('id', $annualAccountIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($annualAccounts->count() !== count($annualAccountIds)) {
            throw new DomainException('A reservation references a missing Annual Leave account.');
        }
        foreach ($annualAccounts as $account) {
            if ((int) $account->employee_id !== (int) $employee->id) {
                throw new DomainException('All reservation Annual Leave accounts must belong to the same employee.');
            }
        }
        $tabung = DB::table('leave_tabung_accounts')->where('id', $candidate->tabung_account_id)->lockForUpdate()->first();
        if ($tabung === null || (int) $tabung->employee_id !== (int) $employee->id) {
            throw new DomainException('The reservation Tabung account must belong to the same employee.');
        }

        return ['annual_accounts' => $annualAccounts, 'tabung' => $tabung];
    }

    /**
     * @param  Collection<int, stdClass>  $annualAccounts
     * @param  Collection<int, stdClass>  $allocations
     * @return array<int, int>
     */
    private function assertSlotAllocationConsistency(stdClass $reservation, stdClass $employee, stdClass $tabung, Collection $annualAccounts, Collection $allocations): array
    {
        if ($allocations->isEmpty()) {
            return (int) $reservation->annual_units > 0 ? [(int) $reservation->annual_account_id => (int) $reservation->annual_units] : [];
        }
        if ($allocations->count() !== (int) $reservation->requested_units) {
            throw new DomainException('The per-date source map must cover every reserved slot exactly once.');
        }

        $annualUnitsByAccount = [];
        $annualUnits = 0;
        $tabungUnits = 0;
        $tabungSourceYears = [];
        foreach ($allocations as $allocation) {
            if ((int) $allocation->units !== 1 || (int) $allocation->leave_year !== (int) substr($allocation->leave_date, 0, 4)
                || ! in_array($allocation->session_code, ['AM', 'PM'], true)) {
                throw new DomainException('A per-date source allocation has an invalid date, session or unit count.');
            }
            if ($allocation->allocation_bucket === 'ANNUAL') {
                $account = $annualAccounts->get((int) $allocation->annual_account_id);
                if ($account === null || (int) $account->employee_id !== (int) $employee->id
                    || (int) $account->leave_year !== (int) $allocation->leave_year
                    || $allocation->tabung_account_id !== null || $allocation->source_year !== null) {
                    throw new DomainException('An Annual Leave source allocation does not match its employee and calendar year.');
                }
                $annualUnitsByAccount[(int) $account->id] = ($annualUnitsByAccount[(int) $account->id] ?? 0) + 1;
                $annualUnits++;
            } elseif ($allocation->allocation_bucket === 'TABUNG') {
                if ($allocation->annual_account_id !== null || (int) $allocation->tabung_account_id !== (int) $tabung->id
                    || (int) $tabung->employee_id !== (int) $employee->id || $allocation->source_year === null) {
                    throw new DomainException('A Tabung source allocation does not match its account and provenance.');
                }
                $tabungSourceYears[(int) $allocation->source_year] = true;
                $tabungUnits++;
            } else {
                throw new DomainException('A per-date source allocation has an unsupported bucket.');
            }
        }

        if ($annualUnits !== (int) $reservation->annual_units || $tabungUnits !== (int) $reservation->tabung_units
            || ($tabungUnits === 0 && $reservation->tabung_source_year !== null)
            || ($tabungUnits > 0 && (empty($tabungSourceYears) || min(array_keys($tabungSourceYears)) !== (int) $reservation->tabung_source_year))) {
            throw new DomainException('The per-date source map does not match the reservation balance totals and Tabung source year.');
        }

        return $annualUnitsByAccount;
    }

    /** @return array{reservation_id:int,status:string,leave_year:int,annual_units:int,tabung_units:int} */
    private function reservationResult(int $reservationId): array
    {
        $reservation = DB::table('leave_reservations')->where('id', $reservationId)->first();
        if ($reservation === null) {
            throw new RuntimeException('The balance operation refers to a missing reservation.');
        }

        return [
            'reservation_id' => (int) $reservation->id,
            'status' => $reservation->status,
            'leave_year' => (int) $reservation->leave_year,
            'annual_units' => (int) $reservation->annual_units,
            'tabung_units' => (int) $reservation->tabung_units,
        ];
    }

    private function sumFor(string $sumColumn, string $accountColumn, int $accountId): int
    {
        $expression = match ($sumColumn) {
            'annual_units' => 'CAST(COALESCE(SUM(annual_units), 0) AS CHAR) AS units',
            'tabung_units' => 'CAST(COALESCE(SUM(tabung_units), 0) AS CHAR) AS units',
            default => throw new DomainException('The requested reservation total is unsupported.'),
        };
        $query = DB::table('leave_reservations')->where($accountColumn, $accountId)->where('status', 'ACTIVE');
        if ($sumColumn === 'annual_units' && Schema::hasTable('leave_reservation_slot_allocations')) {
            $query->whereNotExists(function ($subquery): void {
                $subquery->selectRaw('1')->from('leave_reservation_slot_allocations as allocations')
                    ->whereColumn('allocations.reservation_id', 'leave_reservations.id');
            });
        }
        $legacyTotal = $this->integerTotal($query->selectRaw($expression)->value('units'));
        if ($sumColumn !== 'annual_units' || ! Schema::hasTable('leave_reservation_slot_allocations')) {
            return $legacyTotal;
        }

        $allocatedTotal = $this->integerTotal(DB::table('leave_reservation_slot_allocations as allocations')
            ->join('leave_reservations as reservations', 'reservations.id', '=', 'allocations.reservation_id')
            ->where('allocations.allocation_bucket', 'ANNUAL')->where('allocations.annual_account_id', $accountId)
            ->where('reservations.status', 'ACTIVE')->selectRaw('CAST(COALESCE(SUM(allocations.units), 0) AS CHAR) AS units')->value('units'));
        if ($legacyTotal > PHP_INT_MAX - $allocatedTotal) {
            throw new OverflowException('The active Annual Leave reservation total exceeds the supported integer range.');
        }

        return $legacyTotal + $allocatedTotal;
    }

    private function integerTotal(mixed $value): int
    {
        $integer = filter_var((string) $value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new OverflowException('Leave balance totals exceed the supported integer range.');
        }

        return $integer;
    }

    private function audit(string $actionCode, int $reservationId, string $operationKey): void
    {
        $operation = DB::table('leave_balance_operations')->where('operation_key', $operationKey)->first(['actor_id']);
        if ($operation === null) {
            throw new RuntimeException('The balance operation audit actor is missing.');
        }
        AuditEvent::query()->create([
            'occurred_at' => now(),
            'actor_id' => $operation->actor_id,
            'action_code' => $actionCode,
            'target_ref' => 'leave_reservation:'.$reservationId,
            'outcome' => 'SUCCESS',
            'metadata' => ['source' => 'leave_balance_transaction', 'correlation_id' => $operationKey],
        ]);
    }

    private function validateKeys(string $requestKey, string $operationKey): void
    {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,119}\z/D', $requestKey) !== 1
            || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,87}\z/D', $operationKey) !== 1) {
            throw new DomainException('Request and operation keys have an invalid format or length.');
        }
    }

    private function assertLocal(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw ValidationException::withMessages(['leave' => 'Leave balance operations are unavailable outside local development and testing.']);
        }
    }
}
