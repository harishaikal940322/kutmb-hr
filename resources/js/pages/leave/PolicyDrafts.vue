<script setup lang="ts">
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';
import { Head, useForm } from '@inertiajs/vue3';
import VersionCancellationForm from './VersionCancellationForm.vue';
import EntitlementCancellationForm from './EntitlementCancellationForm.vue';
import EntitlementDraftEditForm from './EntitlementDraftEditForm.vue';
import EntitlementDraftForm from './EntitlementDraftForm.vue';
import EntitlementRuleConfirmation from './EntitlementRuleConfirmation.vue';
import PolicyEditForm from './PolicyEditForm.vue';
import ScheduleSimulationForm from './ScheduleSimulationForm.vue';
import CorrectionDeadlinePolicy, { type CorrectionPolicyPage } from './CorrectionDeadlinePolicy.vue';
import PendingReminderPolicy, { type ReminderPolicyPage } from './PendingReminderPolicy.vue';
type Version = {
    id: number;
    label: string;
    effective_from: string;
    effective_to: string | null;
    working_weekdays: number[] | null;
    work_start: string | null;
    session_boundary: string | null;
    work_end: string | null;
    entitlement_confirmed_at: string | null;
    entitlement_confirmed_by: number | null;
    entitlement_confirmation_reference: string | null;
    confirmed_at: string | null;
    confirmed_by: number | null;
    schedule_simulated_at: string | null;
    schedule_simulated_by: number | null;
    overlapping_ids: number[];
    cancelled_at: string | null;
    cancelled_by: number | null;
};
type History = {
    id: number;
    policy_version_id: number;
    previous_state: Omit<
        Version,
        | 'id'
        | 'confirmed_at'
        | 'confirmed_by'
        | 'schedule_simulated_at'
        | 'schedule_simulated_by'
        | 'overlapping_ids'
        | 'cancelled_at'
        | 'cancelled_by'
    >;
    created_at: string;
};
type Category = { id: number; code: string; name: string };
type EntitlementDraft = {
    id: number;
    policy_version_id: number;
    category_name: string;
    category_id: number;
    band_description: string;
    annual_half_day_units: number | null;
    min_service_years: number | null; max_service_years: number | null;
    min_inclusive: boolean | number | null; max_inclusive: boolean | number | null;
    cancelled_at: string | null;
    cancelled_by: number | null;
};
const props = defineProps<{
    canConfirmRates: boolean;
    correctionPolicies: CorrectionPolicyPage;
    pendingReminderPolicies: ReminderPolicyPage;
    pendingReminderEnabled: boolean;
    correctionToday: string;
    latestCorrectionEffective: string | null;
    access: AnnualAccess;
    versions: Version[];
    history: History[];
    categories: Category[];
    entitlementDrafts: EntitlementDraft[];
    entitlementHistory: {
        id: number;
        entitlement_draft_id: number;
        previous_category_name: string;
        previous_band_description: string;
        previous_annual_half_day_units: number | null;
        previous_service_band: string | null;
        created_at: string;
    }[];
}>();
function bandLabel(rule: EntitlementDraft): string {
    if (rule.min_service_years == null || rule.min_inclusive == null) return 'Sempadan belum ditetapkan';
    return (rule.min_inclusive ? '≥ ' : '> ') + rule.min_service_years + ' tahun' + (rule.max_service_years == null ? '' : ' · ' + (rule.max_inclusive ? '≤ ' : '< ') + rule.max_service_years + ' tahun');
}
function confirmationDisabledReason(version: Version): string | null {
    if (version.entitlement_confirmed_at || version.entitlement_confirmed_by) return 'Versi kadar telah disahkan.';
    if (version.cancelled_at || version.cancelled_by) return 'Versi dibatalkan.';
    if (!version.effective_to) return 'Tetapkan tarikh tamat versi.';
    const active = props.entitlementDrafts.filter(rule => rule.policy_version_id === version.id && !rule.cancelled_at && !rule.cancelled_by);
    if (!active.length) return 'Tambah sekurang-kurangnya satu band.';
    if (active.some(rule => rule.min_service_years == null || rule.min_inclusive == null || !rule.annual_half_day_units || (rule.max_service_years != null && rule.max_inclusive == null))) return 'Lengkapkan sempadan dan kadar semua band aktif.';
    return null;
}
const weekdays = [
    'Isnin',
    'Selasa',
    'Rabu',
    'Khamis',
    'Jumaat',
    'Sabtu',
    'Ahad',
];
const form = useForm({
    label: '',
    effective_from: '',
    effective_to: '',
    working_weekdays: [] as number[],
    work_start: '',
    session_boundary: '',
    work_end: '',
});
function submit() {
    form.transform((data) => ({
        ...data,
        working_weekdays: data.working_weekdays.length
            ? data.working_weekdays
            : null,
    })).post('/leave/policy-drafts', {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>
<template>
    <Head title="Draf Dasar Cuti" />
    <div class="@container/leave-module mx-auto w-full max-w-[100rem]">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:gap-5 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" active="policy" />
            <main class="min-w-0 mx-auto w-full max-w-5xl space-y-8 px-4 py-8 sm:px-6">
        <header>
            <h1 class="text-3xl font-semibold">Draf Dasar Cuti</h1>
            <p class="mt-2 text-sm text-muted-foreground">
                Data sintetik untuk pembangunan. Medan kosong belum ditetapkan;
                draf tidak mengaktifkan kadar. Versi kadar yang disahkan digunakan untuk cadangan kelayakan.
            </p>
            <p class="mt-2 rounded-lg border border-border bg-muted/30 p-3 text-sm text-muted-foreground">
                Kadar kategori yang disahkan juga menjadi input kepada pengiraan kes di Pelarasan Kenaikan Pangkat. HR mengesahkan kadar Tabung jawatan baharu secara berasingan sebelum pegawai yang berkuasa menyediakan top-up. Sistem hanya menyediakan satu kes promosi tahun semasa dengan satu pertukaran kategori, kadar yang sepadan dan rekod AL penuh yang telah dikreditkan; kes lain kekal untuk semakan HR.
            </p>
        </header>
        <CorrectionDeadlinePolicy :policies="correctionPolicies" :today="correctionToday" :latest-effective="latestCorrectionEffective" :can-configure="canConfirmRates" />
        <PendingReminderPolicy :policies="pendingReminderPolicies" :today="correctionToday" :enabled="pendingReminderEnabled" :can-configure="canConfirmRates" />
        <section class="space-y-4" aria-labelledby="new-policy">
            <h2 id="new-policy" class="text-xl font-semibold">
                Versi draf baharu
            </h2>
            <form
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                @submit.prevent="submit"
            >
                <label class="grid gap-1 text-sm"
                    >Nama versi<input
                        v-model="form.label"
                        required
                        maxlength="255"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.label
                    }}</span></label
                >
                <label class="grid gap-1 text-sm"
                    >Mula berkuat kuasa<input
                        v-model="form.effective_from"
                        required
                        type="date"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.effective_from
                    }}</span></label
                >
                <label class="grid gap-1 text-sm"
                    >Tamat berkuat kuasa (pilihan)<input
                        v-model="form.effective_to"
                        type="date"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.effective_to
                    }}</span></label
                >
                <fieldset class="space-y-2 text-sm sm:col-span-2">
                    <legend>Hari bekerja (kosong = belum ditetapkan)</legend>
                    <div class="flex flex-wrap gap-4">
                        <label
                            v-for="(day, index) in weekdays"
                            :key="day"
                            class="flex items-center gap-1"
                            ><input
                                v-model="form.working_weekdays"
                                type="checkbox"
                                :value="index + 1"
                            />
                            {{ day }}</label
                        >
                    </div>
                    <span class="text-destructive">{{
                        form.errors.working_weekdays
                    }}</span>
                </fieldset>
                <label class="grid gap-1 text-sm"
                    >Mula bekerja<input
                        v-model="form.work_start"
                        type="time"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.work_start
                    }}</span></label
                >
                <label class="grid gap-1 text-sm"
                    >Sempadan sesi pagi/petang<input
                        v-model="form.session_boundary"
                        type="time"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.session_boundary
                    }}</span></label
                >
                <label class="grid gap-1 text-sm"
                    >Tamat bekerja<input
                        v-model="form.work_end"
                        type="time"
                        class="min-h-10 rounded-md border bg-background px-3"
                    /><span class="text-destructive">{{
                        form.errors.work_end
                    }}</span></label
                >
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="min-h-10 rounded-md bg-primary px-4 text-primary-foreground disabled:opacity-50"
                >
                    Tambah draf
                </button>
            </form>
        </section>
        <section class="space-y-4" aria-labelledby="policy-list">
            <h2 id="policy-list" class="text-xl font-semibold">Versi dasar</h2>
            <p v-if="!versions.length" class="text-sm text-muted-foreground">
                Tiada versi.
            </p>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="version in versions"
                    :key="version.id"
                    class="space-y-1 p-4"
                >
                    <p class="font-semibold">{{ version.label }}</p>
                    <p
                        v-if="version.cancelled_at || version.cancelled_by"
                        class="text-sm text-muted-foreground"
                    >
                        Versi draf dibatalkan dan tidak termasuk dalam semakan
                        pertindihan.
                    </p>
                    <VersionCancellationForm
                        v-if="
                            !version.entitlement_confirmed_at &&
                            !version.entitlement_confirmed_by &&
                            !version.confirmed_at &&
                            !version.confirmed_by &&
                            !version.schedule_simulated_at &&
                            !version.schedule_simulated_by
                        "
                        kind="policy"
                        :version-id="version.id"
                        :is-cancelled="
                            Boolean(
                                version.cancelled_at || version.cancelled_by,
                            )
                        "
                    />
                    <p
                        v-if="version.overlapping_ids.length"
                        class="text-sm text-destructive"
                    >
                        Tempoh bertindih dengan
                        {{ version.overlapping_ids.length }} versi lain. Semak
                        sebelum sebarang pengesahan.
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ version.effective_from }} —
                        {{ version.effective_to ?? 'terbuka' }} ·
                        {{
                            version.confirmed_at || version.confirmed_by
                                ? 'Disahkan / terkunci'
                                : 'Draf'
                        }}
                    </p>
                    <p
                        v-if="
                            version.schedule_simulated_at ||
                            version.schedule_simulated_by
                        "
                        class="text-sm"
                    >
                        Jadual disahkan untuk simulasi sahaja. Pengesahan kadar kelayakan dibuat secara berasingan.
                    </p>
                    <ScheduleSimulationForm
                        v-if="
                            !version.confirmed_at &&
                            !version.confirmed_by &&
                            !version.schedule_simulated_at &&
                            !version.schedule_simulated_by &&
                            !version.cancelled_at &&
                            !version.cancelled_by
                        "
                        :version-id="version.id"
                    />
                    <p class="text-sm">
                        Hari:
                        {{
                            version.working_weekdays
                                ?.map((day) => weekdays[day - 1])
                                .join(', ') || 'Belum ditetapkan'
                        }}
                    </p>
                    <p class="text-sm">
                        Masa: {{ version.work_start ?? '—' }} /
                        {{ version.session_boundary ?? '—' }} /
                        {{ version.work_end ?? '—' }}
                    </p>
                    <details
                        v-if="
                            history.some(
                                (item) => item.policy_version_id === version.id,
                            )
                        "
                        class="text-sm text-muted-foreground"
                    >
                        <summary class="cursor-pointer">
                            Sejarah perubahan
                        </summary>
                        <ul class="mt-2 space-y-2">
                            <li
                                v-for="change in history.filter(
                                    (item) =>
                                        item.policy_version_id === version.id,
                                )"
                                :key="change.id"
                            >
                                {{ change.created_at }} ·
                                {{ change.previous_state.label }} ·
                                {{ change.previous_state.effective_from }} —
                                {{
                                    change.previous_state.effective_to ??
                                    'terbuka'
                                }}
                                · Hari:
                                {{
                                    change.previous_state.working_weekdays
                                        ?.map((day) => weekdays[day - 1])
                                        .join(', ') || 'Belum ditetapkan'
                                }}
                                · Masa:
                                {{ change.previous_state.work_start ?? '—' }} /
                                {{
                                    change.previous_state.session_boundary ??
                                    '—'
                                }}
                                / {{ change.previous_state.work_end ?? '—' }}
                            </li>
                        </ul>
                    </details>
                    <div class="mt-3 text-sm">
                        <p class="font-medium">
                            Band kadar kelayakan
                        </p>
                        <ul class="mt-1 space-y-1">
                            <li
                                v-for="rule in entitlementDrafts.filter(
                                    (item) =>
                                        item.policy_version_id === version.id,
                                )"
                                :key="rule.id"
                            >
                                {{ rule.category_name }} ·
                                {{ rule.band_description }} ·
                                {{
                                    rule.annual_half_day_units ??
                                    'Belum ditetapkan'
                                }}
                                unit separuh hari
                                <span class="block text-xs text-muted-foreground">{{ bandLabel(rule) }}<template v-if="version.entitlement_confirmed_at"> · Disahkan</template></span>
                                <details
                                    v-if="
                                        entitlementHistory.some(
                                            (entry) =>
                                                entry.entitlement_draft_id ===
                                                rule.id,
                                        )
                                    "
                                    class="text-muted-foreground"
                                >
                                    <summary class="cursor-pointer">
                                        Sejarah cadangan
                                    </summary>
                                    <ul>
                                        <li
                                            v-for="entry in entitlementHistory.filter(
                                                (item) =>
                                                    item.entitlement_draft_id ===
                                                    rule.id,
                                            )"
                                            :key="entry.id"
                                        >
                                            {{ entry.created_at }} ·
                                            {{ entry.previous_category_name }} ·
                                            {{
                                                entry.previous_band_description
                                            }}
                                            ·
                                            {{
                                                entry.previous_annual_half_day_units ??
                                                'Belum ditetapkan'
                                            }}
                                            unit separuh hari
                                            <span v-if="entry.previous_service_band" class="block text-xs break-all">Sempadan terdahulu: {{ entry.previous_service_band }}</span>
                                        </li>
                                    </ul>
                                </details>
                                <p
                                    v-if="
                                        rule.cancelled_at || rule.cancelled_by
                                    "
                                    class="text-muted-foreground"
                                >
                                    Cadangan dibatalkan; label masih ditempah
                                    untuk rekod ini.
                                </p>
                                <EntitlementCancellationForm
                                    v-if="
                                        !version.entitlement_confirmed_at &&
                            !version.entitlement_confirmed_by &&
                            !version.confirmed_at &&
                                        !version.confirmed_by &&
                                        !version.schedule_simulated_at &&
                                        !version.schedule_simulated_by &&
                                        !version.cancelled_at &&
                                        !version.cancelled_by
                                    "
                                    :version-id="version.id"
                                    :rule-id="rule.id"
                                    :is-cancelled="
                                        Boolean(
                                            rule.cancelled_at ||
                                            rule.cancelled_by,
                                        )
                                    "
                                />
                                <EntitlementDraftEditForm
                                    v-if="
                                        !version.entitlement_confirmed_at &&
                            !version.entitlement_confirmed_by &&
                            !version.confirmed_at &&
                                        !version.confirmed_by &&
                                        !version.schedule_simulated_at &&
                                        !version.schedule_simulated_by &&
                                        !version.cancelled_at &&
                                        !version.cancelled_by &&
                                        !rule.cancelled_at &&
                                        !rule.cancelled_by
                                    "
                                    :version-id="version.id"
                                    :rule="rule"
                                    :categories="categories"
                                />
                            </li>
                        </ul>
                    </div>
                    <EntitlementDraftForm
                        v-if="
                            !version.entitlement_confirmed_at &&
                            !version.entitlement_confirmed_by &&
                            !version.confirmed_at &&
                            !version.confirmed_by &&
                            !version.schedule_simulated_at &&
                            !version.schedule_simulated_by &&
                            !version.cancelled_at &&
                            !version.cancelled_by
                        "
                        :version-id="version.id"
                        :categories="categories"
                    />
                    <p v-if="version.entitlement_confirmed_at" class="mt-3 rounded-md border border-border bg-muted/30 p-3 text-xs"><strong>Kadar disahkan:</strong> {{ version.entitlement_confirmation_reference }} · {{ version.entitlement_confirmed_at }}</p>
                    <EntitlementRuleConfirmation v-if="canConfirmRates" :key="'confirm-' + version.id" :version-id="version.id" :disabled-reason="confirmationDisabledReason(version)" />
                    <PolicyEditForm
                        v-if="
                            !version.entitlement_confirmed_at &&
                            !version.entitlement_confirmed_by &&
                            !version.confirmed_at &&
                            !version.confirmed_by &&
                            !version.schedule_simulated_at &&
                            !version.schedule_simulated_by &&
                            !version.cancelled_at &&
                            !version.cancelled_by
                        "
                        :version="version"
                    />
                </li>
            </ul>
        </section>
            </main>
        </div>
    </div>
</template>
