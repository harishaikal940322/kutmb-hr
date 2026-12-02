<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeaveAdjustmentBatchService
{
    public function __construct(private readonly LeaveAdjustmentService $individual) {}

    private function authorize(int $actor, string $permission): void
    {
        $user = User::query()->whereKey($actor)->lockForUpdate()->first();
        if (! app()->environment(['local', 'testing']) || $user === null || $user->status !== 'ACTIVE'
            || $user->username === null || ! $user->can($permission)) {
            throw new DomainException('Kebenaran pelarasan diperlukan.');
        }
    }

    private function input(array $data): array
    {
        $ids = array_values(array_unique(array_map('intval', $data['employees'] ?? [])));
        sort($ids, SORT_NUMERIC);
        return [
            'mode' => $data['mode'], 'employees' => $data['mode'] === 'ALL' ? [] : $ids,
            'leave_year' => (int) $data['leave_year'], 'bucket' => $data['bucket'],
            'source_year' => $data['bucket'] === 'TABUNG' ? (int) $data['source_year'] : null,
            'units' => (int) $data['units'], 'reason' => trim($data['reason']),
            'evidence_reference' => trim($data['evidence_reference']),
        ];
    }

    private function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function review(int $actor, array $input): array
    {
        if ($input['leave_year'] !== (int) now('Asia/Kuala_Lumpur')->year || $input['units'] === 0
            || $input['reason'] === '' || $input['evidence_reference'] === ''
            || ($input['mode'] === 'SELECTED' && ! $input['employees'])
            || ($input['bucket'] === 'TABUNG' && ($input['source_year'] < 1900 || $input['source_year'] > $input['leave_year']))) {
            throw new DomainException('Pilih pekerja, tahun semasa, amaun, sebab dan rujukan yang sah.');
        }
        $employees = DB::table('employees')->when($input['mode'] === 'SELECTED',
            fn ($query) => $query->whereIn('id', $input['employees']))->orderBy('id')->lockForUpdate()
            ->get(['id', 'employee_no', 'display_name']);
        if ($input['mode'] === 'SELECTED' && $employees->count() !== count($input['employees'])) {
            throw new DomainException('Pekerja terpilih tidak lagi wujud.');
        }
        $eligible = []; $excluded = [];
        foreach ($employees as $employee) {
            $identity = ['employee_id' => (int) $employee->id, 'employee_no' => $employee->employee_no, 'display_name' => $employee->display_name];
            try {
                $eligible[] = $identity + $this->individual->inspectBatchTarget($actor, (int) $employee->id, $input);
            } catch (DomainException $exception) {
                $excluded[] = $identity + ['error' => $exception->getMessage()];
            }
        }
        return ['eligible' => $eligible, 'excluded' => $excluded,
            'token' => $this->hash([$actor, $input, $eligible, $excluded]),
            'can_submit' => count($eligible) > 0 && ($input['mode'] === 'ALL' || ! $excluded)];
    }

    public function preview(int $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data): array {
            $this->authorize($actor, 'leave.adjustment.prepare');
            return $this->review($actor, $this->input($data));
        }, 3);
    }

    public function prepare(int $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $this->authorize($actor, 'leave.adjustment.prepare');
            $input = $this->input($data);
            $hash = $this->hash([$actor, $input, $data['preview_token']]);
            $existing = DB::table('leave_adjustment_batches')->where('submission_key', $data['key'])->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw new DomainException('Kunci batch telah digunakan untuk input lain.');
                }
                return (int) $existing->id;
            }
            $preview = $this->review($actor, $input);
            if (! $preview['can_submit'] || ! hash_equals($preview['token'], $data['preview_token'])) {
                throw new DomainException('Senarai atau baki berubah. Sediakan pratonton baharu.');
            }
            $id = DB::table('leave_adjustment_batches')->insertGetId([
                'mode' => $input['mode'], 'leave_year' => $input['leave_year'], 'bucket' => $input['bucket'],
                'source_year' => $input['source_year'], 'signed_units' => $input['units'], 'reason' => $input['reason'],
                'evidence_reference' => $input['evidence_reference'], 'prepared_by' => $actor,
                'submission_key' => $data['key'], 'payload_hash' => $hash, 'status' => 'PENDING',
                'excluded' => json_encode($preview['excluded'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($preview['eligible'] as $target) {
                $child = $this->individual->prepare($actor, $input + ['employee' => $target['employee_id'], 'key' => (string) Str::uuid()]);
                DB::table('leave_balance_adjustments')->where('id', $child)->update(['batch_id' => $id]);
            }
            $this->audit($actor, $id, 'prepared', $data['key']);
            return $id;
        }, 3);
    }

    public function decide(int $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $this->authorize($actor, 'leave.adjustment.decide');
            $batch = DB::table('leave_adjustment_batches')->where('id', $id)->lockForUpdate()->first();
            if ($batch === null || (int) $batch->prepared_by === $actor || trim($data['reason']) === '') {
                throw new DomainException('Pelulus bebas dan sebab keputusan diperlukan.');
            }
            $reason = trim($data['reason']);
            if ($batch->status !== 'PENDING') {
                if ((int) $batch->decided_by === $actor && $batch->decision_key === $data['key']
                    && $batch->status === $data['decision'] && $batch->decision_reason === $reason) {
                    return;
                }
                throw new DomainException('Batch sudah diputuskan.');
            }
            if (DB::table('leave_adjustment_batches')->where('decision_key', $data['key'])->exists()) {
                throw new DomainException('Kunci keputusan batch telah digunakan.');
            }
            $children = DB::table('leave_balance_adjustments')->where('batch_id', $id)->orderBy('employee_id')->get();
            if ($children->isEmpty()) {
                throw new DomainException('Batch tidak mempunyai penerima.');
            }
            foreach ($children as $child) {
                if ($child->status !== 'PENDING') {
                    throw new DomainException('Status individu tidak sepadan dengan batch.');
                }
                if ($data['decision'] === 'APPROVED') {
                    if ((int) $batch->leave_year !== (int) now('Asia/Kuala_Lumpur')->year) {
                        throw new DomainException('Tahun berubah. Tolak dan sediakan semula.');
                    }
                    $target = $this->individual->inspectBatchTarget((int) $batch->prepared_by, (int) $child->employee_id, [
                        'bucket' => $child->bucket, 'units' => $child->signed_units, 'source_year' => $child->source_year,
                    ]);
                    if ($target['before'] !== (int) $child->prepared_balance || $target['pending'] !== (int) $child->prepared_pending
                        || $target['annual_account_id'] !== (int) $child->annual_account_id || $target['tabung_account_id'] !== (int) $child->tabung_account_id) {
                        throw new DomainException('Baki, tempahan atau akaun berubah. Tolak dan sediakan semula.');
                    }
                }
                $this->individual->decide($actor, (int) $child->id, [
                    'decision' => $data['decision'], 'reason' => $reason, 'key' => (string) Str::uuid(),
                ], $id);
            }
            DB::table('leave_adjustment_batches')->where('id', $id)->update([
                'status' => $data['decision'], 'decided_by' => $actor, 'decision_reason' => $reason,
                'decision_key' => $data['key'], 'decided_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($actor, $id, strtolower($data['decision']), $data['key']);
        }, 3);
    }

    private function audit(int $actor, int $id, string $action, string $key): void
    {
        AuditEvent::query()->create([
            'occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'hr.leave.adjustment_batch.'.$action,
            'target_ref' => 'leave_adjustment_batch:'.$id, 'outcome' => 'SUCCESS',
            'metadata' => ['source' => 'leave_adjustment_batch', 'correlation_id' => $key],
        ]);
    }
}
