<?php

namespace App\Services\Leave;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** CT-DEC-005: effective dated, explicitly confirmed category rules; read-only suggestion. */
class AnnualEntitlementRateResolver
{
    public function resolve(string $serviceStart, ?string $confirmationDate, ?string $serviceEnd, ?string $categoryCode, string $asOf): array
    {
        $result = [
            'status' => 'REVIEW', 'as_of' => $asOf, 'completed_years' => null,
            'annual_half_day_units' => null, 'probation_half_day_units' => null,
            'band' => null, 'policy_version_id' => null, 'rule_id' => null,
            'policy_label' => null, 'message' => '',
        ];
        if ($serviceStart > $asOf || ($serviceEnd !== null && $serviceEnd < $asOf)) {
            return [...$result, 'status' => 'NOT_IN_SERVICE', 'message' => 'Tiada perkhidmatan aktif pada tarikh rujukan.'];
        }

        $zone = new DateTimeZone('Asia/Kuala_Lumpur');
        $start = new DateTimeImmutable($serviceStart, $zone);
        $date = new DateTimeImmutable($asOf, $zone);
        $result['completed_years'] = $start->diff($date)->y;
        if ($confirmationDate === null || $confirmationDate > $asOf) {
            return [...$result, 'status' => 'PROBATION', 'probation_half_day_units' => 12,
                'message' => 'Kredit probation 6 hari ialah transaksi berasingan; bukan kadar tahunan.'];
        }
        if ($categoryCode === null) {
            return [...$result, 'message' => 'Penempatan kategori pada tarikh rujukan belum lengkap.'];
        }
        if (! app()->environment(['local', 'testing'])) {
            return [...$result, 'message' => 'Pengiraan kelayakan belum tersedia dalam persekitaran ini.'];
        }

        $versions = DB::table('leave_policy_versions')->whereNotNull('entitlement_confirmed_at')
            ->whereNotNull('entitlement_confirmed_by')->whereNull('cancelled_at')->whereNull('cancelled_by')
            ->where('effective_from', '<=', $asOf)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $asOf))->limit(2)->get();
        if ($versions->count() !== 1) {
            return [...$result, 'message' => 'Tepat satu versi kadar kelayakan yang disahkan diperlukan pada tarikh rujukan.'];
        }
        $version = $versions->first();
        $rules = DB::table('leave_entitlement_rule_drafts as rule')
            ->join('employment_categories as category', 'category.id', '=', 'rule.category_id')
            ->where('rule.policy_version_id', $version->id)->where('category.code', $categoryCode)
            ->whereNull('rule.cancelled_at')->whereNull('rule.cancelled_by')->get(['rule.*']);
        $matches = [];
        try {
            foreach ($rules as $rule) {
                $match = EntitlementServiceBand::matches($rule, $start, $asOf);
                if ($match === null) {
                    return [...$result, 'message' => 'Sempadan ulang tahun 29 Februari memerlukan keputusan HR.'];
                }
                if ($match) {
                    $matches[] = $rule;
                }
            }
        } catch (DomainException $e) {
            return [...$result, 'message' => $e->getMessage()];
        }
        if (count($matches) !== 1) {
            return [...$result, 'message' => 'Tiada band tunggal yang sepadan. Semak konfigurasi atau rujukan Surat Tawaran dengan HR.'];
        }
        $rule = $matches[0];

        return [...$result, 'status' => 'SUGGESTED', 'annual_half_day_units' => (int) $rule->annual_half_day_units,
            'band' => $rule->band_description, 'policy_version_id' => (int) $version->id,
            'rule_id' => (int) $rule->id, 'policy_label' => $version->label,
            'message' => 'Kadar daripada versi kelayakan yang disahkan. HR masih perlu mengesahkan kelayakan individu, prorata dan had Tabung; tiada posting automatik daripada cadangan ini.'];
    }
}
