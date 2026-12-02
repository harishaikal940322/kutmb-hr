<?php

namespace App\Services\Leave;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Shared entry guard for the scheduler and authenticated HR recovery. */
class YearTransitionAuthority
{
    public static function assertDevelopment(): void
    {
        if (! app()->environment(['local', 'testing'])
            || DB::connection()->getDriverName() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'kutmb_hr_dev') {
            throw new DomainException('Pemprosesan tahun hanya untuk pangkalan data development yang disahkan.');
        }
    }

    public static function assertActor(int $actorId, string $source): void
    {
        self::assertDevelopment();
        $actor = User::query()->find($actorId);
        if ($actor === null || $actor->status !== 'ACTIVE' || $actor->username === null
            || ! $actor->can('leave.year-end.post') || ! $actor->can('leave.entitlement.credit')) {
            throw new DomainException('Pegawai HR aktif dengan kedua-dua kebenaran posting diperlukan.');
        }
        if ($source === 'manual_year_transition') {
            if ((int) Auth::id() !== $actorId || ! $actor->can('leave.year-end.preview')) {
                throw new DomainException('Pemulihan manual memerlukan sesi HR yang sah.');
            }
        } elseif ($source === 'annual_year_transition') {
            if (! app()->runningInConsole() || ! config('leave_automation.enabled')
                || ! in_array($actorId, config('leave_automation.actor_ids', []), true)) {
                throw new DomainException('Identiti scheduler tidak dibenarkan.');
            }
        } else {
            throw new DomainException('Sumber pemprosesan tidak sah.');
        }
    }

    public static function assertTransaction(int $actorId, string $source): void
    {
        self::assertActor($actorId, $source);
        if (DB::transactionLevel() < 1) {
            throw new DomainException('Pemprosesan memerlukan transaksi peralihan tahun.');
        }
    }
}
