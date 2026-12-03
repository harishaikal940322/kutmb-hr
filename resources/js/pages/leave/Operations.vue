<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { CalendarClock, ArrowRight, RefreshCw, ClipboardCheck, Info } from '@lucide/vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';

type Row = Record<string, string | number | null>;
type Page = { data: Row[]; prev_page_url: string | null; next_page_url: string | null; total: number };
type Mode = 'ledger' | 'reports' | 'year-end' | 'record';
const props = defineProps<{
    access: AnnualAccess; mode: Mode; year: number; currentYear: number; today?: string;
    entries?: Page; balance?: { annual_half_day_units: number; tabung_half_day_units: number } | null; employeeName?: string;
    deficitsOnly?: boolean; summary?: Row[]; reviews?: Page; reviewSlots?: Record<string, { id: number; leave_date: string; session_code: string }[]>; accounts?: Page; employees?: { id: number; employee_no: string; display_name: string }[];
    selectedEmployee?: number | null; cap?: number | null; preview?: Record<string, number | string | boolean> | null;
    transitions?: { data: { id: number; employee_no: string; display_name: string; outcome: string; occurred_at: string | null; reason: string | null; source: string | null; can_recover: boolean; recovery_disabled_reason: string | null }[]; current_page: number; per_page: number; total: number };
    transitionCounts?: Record<string, number>; showManualClose?: boolean;
    receivingYear?: number; automationEnabled?: boolean; automationFirstYear?: number; showRecovery?: boolean; canRecover?: boolean; canRecoverAll?: boolean;
    recoveryDisabledReason?: string | null; bulkRecoveryDisabledReason?: string | null;
    recoverySummary?: { year: number; completed: number; already_completed: number; deferred: number; failed: number; excluded: number } | null;
    closeEligibility?: { can_post: boolean; reason: string | null; snapshot: { annual: number; pending: number; tabung: number; transfer: number } | null } | null;
}>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }] } });
const titles = { ledger: 'Baki & transaksi saya', reports: 'Laporan & semakan HR', 'year-end': 'Tutup tahun & kredit tahunan', record: 'Rekod bagi pihak staf' };
const year = ref(props.year);
const deficitsOnly = ref(props.deficitsOnly ?? false);
const employee = ref<number | ''>(props.selectedEmployee ?? '');
const success = ref(false);
const closeForm = useForm({ employee: 0, year: props.year, cap: 0, annual: 0, pending: 0, tabung: 0, transfer: 0, reason: '', acknowledged: false });
const closeNotice = ref('');
const yearEndTab = ref<'status' | 'preview'>(props.selectedEmployee ? 'preview' : 'status');
const recoveryPanel = ref<HTMLElement | null>(null);
const yearEndBusy = computed(() => recoveryForm.processing || closeForm.processing);
const yearOptions = computed(() => Array.from({ length: props.currentYear + 2 - 1900 }, (_, i) => props.currentYear + 1 - i));
const yearEndTabs = [
    { key: 'status', label: 'Status pemprosesan', icon: CalendarClock },
    { key: 'preview', label: 'Preview & pindahan manual', icon: ClipboardCheck },
] as const;
const statusMetrics = computed(() => [
    { label: 'Pekerja', value: props.transitions?.total ?? 0, style: 'text-foreground' },
    { label: 'Selesai', value: props.transitionCounts?.SUCCESS ?? 0, style: 'text-emerald-600 dark:text-emerald-400' },
    { label: 'Belum diproses', value: props.transitionCounts?.NOT_RUN ?? 0, style: 'text-muted-foreground' },
    { label: 'Ditangguhkan', value: props.transitionCounts?.DEFERRED ?? 0, style: 'text-amber-600 dark:text-amber-400' },
    { label: 'Gagal', value: props.transitionCounts?.FAILED ?? 0, style: 'text-destructive' },
]);
const statusStyles: Record<string, string> = {
    SUCCESS: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    DEFERRED: 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
    FAILED: 'bg-destructive/10 text-destructive',
    NOT_RUN: 'bg-muted text-muted-foreground',
};
const recoveryTarget = ref<{ id: number; name: string } | 'all' | null>(null);
const recoveryForm = useForm({ receiving_year: props.receivingYear ?? props.currentYear, scope: 'employee', employee: null as number | null, reason: '', acknowledged: false });
async function openRecovery(target: { id: number; name: string } | 'all') {
    if (!props.canRecover || (target === 'all' ? !props.canRecoverAll : !props.transitions?.data.some(row => row.id === target.id && row.can_recover))) return;
    recoveryForm.reset();
    recoveryForm.clearErrors();
    recoveryTarget.value = target;
    recoveryForm.receiving_year = props.receivingYear ?? props.currentYear;
    recoveryForm.scope = target === 'all' ? 'all' : 'employee';
    recoveryForm.employee = target === 'all' ? null : target.id;
    await nextTick();
    recoveryPanel.value?.scrollIntoView({ block: 'nearest', behavior: 'auto' });
    recoveryPanel.value?.focus();
}
function submitRecovery() {
    if (!props.canRecover || recoveryTarget.value === null || recoveryForm.processing) return;
    recoveryForm.post('/leave/annual/year-end/recover', { preserveScroll: true, onSuccess: () => { recoveryTarget.value = null; recoveryForm.reset(); } });
}
watch(() => props.year, value => {
    year.value = value;
    recoveryTarget.value = null;
    closeForm.reset();
    closeForm.clearErrors();
    closeNotice.value = '';
});
watch(() => props.selectedEmployee, value => {
    employee.value = value ?? '';
    closeForm.reset();
    closeForm.clearErrors();
    closeNotice.value = '';
});
function changeYearEndYear() {
    if (yearEndBusy.value) return;
    recoveryTarget.value = null;
    router.get('/leave/annual/year-end', { year: year.value }, { preserveScroll: true, preserveState: true });
}
function previewEmployee() {
    if (!employee.value || yearEndBusy.value) return;
    router.get('/leave/annual/year-end', { year: props.year, employee: employee.value }, { preserveScroll: true, preserveState: true });
}
const transitionLabels: Record<string, string> = { SUCCESS: 'Selesai', DEFERRED: 'Ditangguhkan', FAILED: 'Gagal', NOT_RUN: 'Belum diproses' };
function transitionPage(page: number) {
    router.get('/leave/annual/year-end', { year: props.year, employee: props.selectedEmployee || undefined, transition_page: page }, { preserveScroll: true, preserveState: true });
}
const selectedReview = ref<number | null>(null);
const reviewNotice = ref('');
const reviewForm = useForm({ finding: 'REFERRED', note: '', evidence_reference: '', operation_key: '', unused_slots: [] as number[] });
function openReview(id: number) {
    selectedReview.value = id;
    reviewForm.reset();
    reviewForm.clearErrors();
    reviewNotice.value = '';
}
function saveReview() {
    if (selectedReview.value === null) return;
    if (reviewForm.finding !== 'PARTIAL_NON_USE_CONFIRMED') reviewForm.unused_slots = [];
    reviewForm.operation_key ||= crypto.randomUUID();
    reviewForm.post('/leave/annual/reports/reviews/' + selectedReview.value + '/outcome', {
        preserveScroll: true,
        onSuccess: () => { selectedReview.value = null; reviewForm.reset(); reviewNotice.value = 'Hasil semakan direkodkan.'; },
    });
}
const findingLabels: Record<string, string> = { ABSENCE_CONFIRMED: 'Ketidakhadiran disahkan', ABSENCE_NOT_CONFIRMED: 'Ketidakhadiran tidak disahkan', REFERRED: 'Dirujuk untuk tindakan lanjut', NO_ABSENCE_CONFIRMED: 'Disahkan semua sesi AL tidak digunakan', PARTIAL_NON_USE_CONFIRMED: 'Disahkan sebahagian sesi AL tidak digunakan' };
const form = useForm({ employee: '', leave_type: 'AL', start: '', end: '', session: 'FULL', reason: '', recording_reason: '', consent_reference: '', confirmed_at: '', consent_acknowledged: false, key: '' });
const input = 'block min-h-11 w-full rounded-lg border border-input bg-background px-3 py-2.5 text-sm outline-none transition focus-visible:ring-2 focus-visible:ring-ring';
const recordInput = 'block min-h-10 w-full min-w-0 rounded-md border border-input bg-background px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring aria-invalid:border-destructive';
const recordField = 'block min-w-0 space-y-1 text-sm font-medium';
const recordError = 'block text-xs text-destructive';
const button = 'inline-flex min-h-10 items-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:opacity-50';
function filter() {
    router.get('/leave/annual/' + props.mode, {
        year: year.value,
        ...(props.mode === 'year-end' ? { employee: employee.value || undefined } : {}),
        ...(props.mode === 'reports' && year.value < props.currentYear && deficitsOnly.value ? { deficits_only: 1 } : {}),
    });
}
function postClose() {
    const snapshot = props.closeEligibility?.snapshot;
    if (!props.closeEligibility?.can_post || !snapshot || !props.selectedEmployee || props.cap == null) return;
    closeForm.employee = props.selectedEmployee;
    closeForm.year = props.year;
    closeForm.cap = props.cap;
    Object.assign(closeForm, snapshot);
    closeForm.post('/leave/annual/year-end', { preserveScroll: true, onSuccess: () => { closeForm.reset(); closeNotice.value = 'Pindahan tutup tahun direkodkan.'; } });
}
function submit() {
    if (form.session !== 'FULL') form.end = form.start;
    form.key ||= crypto.randomUUID();
    success.value = false;
    form.post('/leave/annual/record', { preserveScroll: true, onSuccess: () => { form.reset(); success.value = true; } });
}
function days(value: unknown) {
    return value === null || value === undefined ? 'Belum direkodkan' : (Number(value) / 2).toLocaleString('ms-MY', { maximumFractionDigits: 1 }) + ' hari';
}
const previewFields = [
    ['posted_annual_half_day_units', 'Baki AL (lejar)'], ['pending_annual_hold_half_day_units', 'Tempahan / semakan HR dilindungi'],
    ['free_annual_half_day_units', 'Baki AL bebas'], ['tabung_capacity_half_day_units', 'Kapasiti Tabung'],
    ['transfer_half_day_units', 'Cadangan pindahan'], ['untransferred_half_day_units', 'Lebihan AL untuk burn'],
];
</script>

<template>
    <Head :title="titles[mode]" />
    <div class="@container/leave-module mx-auto flex w-full min-w-0 max-w-[100rem] flex-col bg-background text-foreground">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" :active="mode" />
            <main class="min-w-0 px-1 py-2" :class="mode === 'record' ? 'space-y-3' : 'space-y-5'">
                <header v-if="mode === 'record'">
                    <h1 class="text-2xl font-semibold tracking-tight">{{ titles[mode] }}</h1>
                    <p class="mt-1 text-sm text-muted-foreground">Staf yang dipilih ialah pemohon. Pegawai HR merekodkan permohonan selepas staf memberi persetujuan.</p>
                </header>
                <header v-else>
                    <p class="text-xs font-semibold text-primary uppercase">Data pembangunan</p>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight">{{ titles[mode] }}</h1>
                </header>
                <form v-if="mode !== 'record' && mode !== 'year-end'" class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-4" @submit.prevent="filter">
                    <label class="space-y-1 text-sm font-medium">Tahun<input v-model.number="year" type="number" min="1900" :max="currentYear + 1" required :class="input" /></label>
                    <label v-if="mode === 'reports' && year < currentYear" class="flex min-h-10 items-center gap-2 text-sm"><input v-model="deficitsOnly" type="checkbox" class="accent-primary" />Defisit AL sebenar sahaja</label>
                    <button :class="button" type="submit">Semak</button>
                </form>
                <template v-if="mode === 'ledger'">
                    <p class="text-sm text-muted-foreground">{{ employeeName }} · AL tahun dipilih; Tabung ialah lejar berterusan semua tahun.</p>
                    <div v-if="balance" class="grid gap-3 sm:grid-cols-2"><div class="rounded-xl border border-border bg-card p-4"><p class="text-sm text-muted-foreground">AL (lejar)</p><p class="mt-2 text-2xl font-semibold">{{ days(balance.annual_half_day_units) }}</p></div><div class="rounded-xl border border-border bg-card p-4"><p class="text-sm text-muted-foreground">Tabung (lejar)</p><p class="mt-2 text-2xl font-semibold">{{ days(balance.tabung_half_day_units) }}</p></div></div>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-3 font-semibold">Lejar transaksi</h2><table class="w-full min-w-[520px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Tarikh rekod</th><th class="p-2">Akaun</th><th class="p-2">Jenis</th><th class="p-2">Perubahan</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in entries?.data" :key="row.id"><td class="p-2">{{ row.created_at }}</td><td class="p-2">{{ row.annual_account_id ? 'AL' : 'Tabung ' + (row.source_year ?? '') }}</td><td class="p-2 break-all">{{ row.kind }}</td><td class="p-2">{{ Number(row.signed_half_day_units) > 0 ? '+' : '' }}{{ days(row.signed_half_day_units) }}</td></tr></tbody></table><p v-if="!entries?.data.length" class="p-3 text-sm text-muted-foreground">Tiada transaksi.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="entries?.prev_page_url" :href="entries.prev_page_url">Sebelum</Link><Link v-if="entries?.next_page_url" :href="entries.next_page_url">Seterusnya</Link></nav></section>
                </template>
                <template v-else-if="mode === 'reports'">
                    <section v-if="access.can_recover_corrections" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-card p-4">
                        <div><h2 class="font-semibold">Semakan dokumen EL</h2><p class="text-sm text-muted-foreground">Urus permintaan bukti tambahan dalam skop HR.</p></div>
                        <Link href="/leave/annual/el-evidence" class="rounded-lg border border-input px-3 py-2 text-sm font-medium text-primary">Buka semakan EL</Link>
                    </section>
                    <section class="rounded-xl border border-border bg-card p-4"><h2 class="font-semibold">Ringkasan status permohonan {{ year }}</h2><p class="mt-1 text-xs text-muted-foreground">Bilangan permohonan dan tempoh dimohon, bukan jumlah penggunaan rasmi.</p><div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><article v-for="row in summary" :key="String(row.leave_type) + row.status" class="rounded-lg border border-border p-3"><p class="text-xs break-words text-muted-foreground">{{ row.leave_type }} · {{ row.status }}</p><p class="mt-1 text-xl font-semibold">{{ row.request_count }} permohonan</p><p class="text-sm">{{ days(row.units) }}</p></article></div><p v-if="!summary?.length" class="mt-3 text-sm text-muted-foreground">Tiada permohonan.</p></section>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-3 font-semibold">Kelayakan & baki pekerja</h2><div v-if="props.year < currentYear" class="mb-3 space-y-1 text-sm text-muted-foreground"><p>Defisit tahun terdahulu untuk semakan HR sahaja. Tiada potongan AL tahun semasa, Tabung atau gaji secara automatik.</p><p>Defisit sebenar ialah baki AL negatif sebenar; kekurangan unjuran turut mengambil kira tempahan dan semakan HR yang dilindungi. Kedua-duanya bukan jumlah yang perlu ditambah bersama.</p><p v-if="props.deficitsOnly" class="font-medium">{{ accounts?.total ?? 0 }} pekerja dengan defisit sebenar bagi tahun {{ props.year }}. Filter ini tidak termasuk kekurangan unjuran semata-mata.</p></div><table class="w-full min-w-[620px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Staf</th><th class="p-2">Kelayakan</th><th class="p-2">AL (lejar)</th><th class="p-2">AL pending</th><th class="p-2">Tabung (lejar)</th><th class="p-2">Tabung pending</th><th v-if="props.year < currentYear" class="p-2">Semakan tahun lama</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in accounts?.data" :key="row.id"><td class="p-2">{{ row.display_name }}<span class="block text-xs text-muted-foreground">{{ row.employee_no }}</span></td><td class="p-2">{{ days(row.confirmed_half_day_units) }}</td><td class="p-2">{{ days(row.annual_posted) }}</td><td class="p-2">{{ days(row.annual_pending) }}</td><td class="p-2">{{ days(row.tabung_posted) }}</td><td class="p-2">{{ days(row.tabung_pending) }}</td><td v-if="props.year < currentYear" class="p-2"><template v-if="row.historical_deficit_units !== null"><span>{{ Number(row.historical_closed) === 1 ? 'Tahun ditutup' : 'Belum ditutup' }}</span><span v-if="Number(row.historical_deficit_units) > 0" class="block font-medium text-destructive">Defisit sebenar: {{ days(row.historical_deficit_units) }}</span><span v-if="Number(row.historical_projected_shortfall_units) > 0" class="block text-muted-foreground">Kekurangan unjuran: {{ days(row.historical_projected_shortfall_units) }} · semakan HR</span></template><span v-else class="text-muted-foreground">Tiada akaun AL</span></td></tr></tbody></table><p v-if="!accounts?.data.length" class="p-3 text-sm text-muted-foreground">Tiada rekod untuk filter ini.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="accounts?.prev_page_url" :href="accounts.prev_page_url">Sebelum</Link><Link v-if="accounts?.next_page_url" :href="accounts.next_page_url">Seterusnya</Link></nav></section>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-2 font-semibold">Kes semakan HR</h2><p class="mb-3 text-sm text-muted-foreground">EL retrospektif atau AL lewat ditolak. Ini rekod semakan, bukan keputusan kehadiran atau potongan gaji.</p><table class="w-full min-w-[560px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Staf</th><th class="p-2">Rujukan</th><th class="p-2">Jenis</th><th class="p-2">Dibuka</th><th class="p-2">Hasil / tindakan</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in reviews?.data" :key="row.id"><td class="p-2">{{ row.display_name }}</td><td class="p-2 break-all">{{ row.request_key }}</td><td class="p-2">{{ row.review_code }}<span v-if="Number(row.legacy_missing_claim) === 1" class="block text-xs text-muted-foreground">Legacy: sumber belum disahkan. Rekonsiliasi tertakluk pada bukti sumber asal.</span></td><td class="p-2">{{ row.opened_at }}</td><td class="p-2"><span v-if="row.finding">{{ findingLabels[String(row.finding)] ?? row.finding }}<span v-if="row.finding === 'PARTIAL_NON_USE_CONFIRMED'" class="block text-xs text-muted-foreground">{{ row.partial_non_use_count }} sesi disahkan tidak digunakan; selebihnya kekal dilindungi.</span></span><button v-else-if="row.can_record" type="button" class="text-primary underline" @click="openReview(Number(row.id))">Rekod hasil</button><span v-else>Belum direkodkan</span></td></tr></tbody></table><p v-if="reviewNotice" role="status" class="mt-3 text-sm">{{ reviewNotice }}</p><form v-if="selectedReview !== null" class="mt-4 space-y-3 rounded-lg border border-border p-4" @submit.prevent="saveReview"><h3 class="font-semibold">Hasil semakan #{{ selectedReview }}</h3><p class="text-xs text-muted-foreground">Rekod bukti sintetik sahaja. Pengesahan semua atau sebahagian sesi AL lama tidak digunakan boleh memindahkan baki yang layak ke Tabung atau burn lebihan. Sesi lain kekal untuk semakan HR; tiada perubahan gaji.</p><label class="block text-sm">Dapatan<select v-model="reviewForm.finding" :class="input"><template v-for="(label, code) in findingLabels" :key="code"><option v-if="(code !== 'NO_ABSENCE_CONFIRMED' || reviews?.data.find(row => Number(row.id) === selectedReview)?.review_code === 'LATE_AL_REJECTION') && (code !== 'PARTIAL_NON_USE_CONFIRMED' || !!reviewSlots?.[String(selectedReview)]?.length)" :value="code">{{ label }}</option></template></select></label><fieldset v-if="reviewForm.finding === 'PARTIAL_NON_USE_CONFIRMED'" class="space-y-2 rounded-lg border border-border p-3"><legend class="px-1 text-sm font-semibold">Sesi disahkan tidak digunakan</legend><p class="text-xs text-muted-foreground">Tandakan sesi berdasarkan bukti HR sahaja. Sesi lain kekal dilindungi untuk tindakan lanjut; tiada potongan kehadiran atau gaji automatik.</p><label v-for="slot in reviewSlots?.[String(selectedReview)] ?? []" :key="slot.id" class="flex items-center gap-2 text-sm"><input v-model="reviewForm.unused_slots" type="checkbox" :value="Number(slot.id)" />{{ slot.leave_date }} · {{ slot.session_code }}</label></fieldset><label class="block text-sm">Catatan<textarea v-model="reviewForm.note" :class="input" required maxlength="1000" /></label><label class="block text-sm">Rujukan bukti<input v-model="reviewForm.evidence_reference" :class="input" required maxlength="255" /></label><p v-for="(error, field) in reviewForm.errors" :key="field" class="text-sm text-destructive">{{ error }}</p><div class="flex gap-3"><button :class="button" :disabled="reviewForm.processing">Simpan hasil</button><button type="button" class="text-sm" @click="selectedReview = null">Batal</button></div></form><p v-if="!reviews?.data.length" class="p-3 text-sm text-muted-foreground">Tiada kes semakan.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="reviews?.prev_page_url" :href="reviews.prev_page_url">Sebelum</Link><Link v-if="reviews?.next_page_url" :href="reviews.next_page_url">Seterusnya</Link></nav></section>
                </template>
                <template v-else-if="mode === 'year-end'">
                    <section class="rounded-xl border border-border bg-card p-3 sm:p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <form class="flex flex-wrap items-end gap-2" @submit.prevent="changeYearEndYear">
                                <label class="space-y-1 text-xs font-medium">Tahun penutupan
                                    <select v-model.number="year" :class="recordInput" :disabled="yearEndBusy">
                                        <option v-for="option in yearOptions" :key="option" :value="option">{{ option }}</option>
                                    </select>
                                </label>
                                <button type="submit" :class="button" :disabled="yearEndBusy || year === props.year">Semak tahun</button>
                            </form>
                            <div class="flex items-center gap-2 text-sm">
                                <span class="font-semibold tabular-nums">{{ props.year }}</span><ArrowRight class="size-4 text-muted-foreground" aria-hidden="true" />
                                <span class="rounded-md bg-primary/10 px-2.5 py-1.5 font-semibold text-primary tabular-nums">{{ receivingYear }}</span>
                                <span class="text-xs text-muted-foreground">Tahun penerima</span>
                            </div>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-border pt-3 text-xs text-muted-foreground">
                            <span class="inline-flex items-center gap-1.5"><CalendarClock class="size-4" aria-hidden="true" /> 1 Januari, 00:00 MYT</span>
                            <span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full" :class="automationEnabled ? 'bg-emerald-500' : 'bg-muted-foreground/60'" aria-hidden="true" /> {{ automationEnabled ? 'Automasi dikonfigurasi' : 'Automasi belum diaktifkan' }}<template v-if="automationFirstYear"> · Mula {{ automationFirstYear }}</template></span>
                            <span>Percubaan semula harian apabila scheduler aktif.</span>
                        </div>
                    </section>
                    <nav class="flex flex-wrap gap-1 border-b border-border" aria-label="Bahagian tutup tahun">
                        <button v-for="tab in yearEndTabs" :key="tab.key" type="button" class="inline-flex items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50" :class="yearEndTab === tab.key ? 'border-primary text-primary' : 'border-transparent text-muted-foreground hover:text-foreground'" :aria-pressed="yearEndTab === tab.key" :disabled="yearEndBusy" @click="yearEndTab = tab.key"><component :is="tab.icon" class="size-4" aria-hidden="true" />{{ tab.label }}</button>
                    </nav>
                    <template v-if="yearEndTab === 'status' && transitions">
                        <div class="grid grid-cols-2 gap-2 @min-[650px]/leave-module:grid-cols-5">
                            <article v-for="metric in statusMetrics" :key="metric.label" class="min-w-0 rounded-lg border border-border bg-card px-3 py-2.5">
                                <p class="text-xs text-muted-foreground">{{ metric.label }}</p><p class="mt-1 text-xl font-semibold tabular-nums" :class="metric.style">{{ metric.value }}</p>
                            </article>
                        </div>
                        <section class="overflow-hidden rounded-xl border border-border bg-card">
                            <div class="space-y-3 p-3 sm:p-4">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div><h2 class="font-semibold">Rekod pemprosesan</h2><p class="mt-1 text-xs text-muted-foreground">Status percubaan bagi tahun {{ receivingYear }}. Baki yang telah direkodkan tidak akan dikreditkan dua kali.</p></div>
                                    <button v-if="showRecovery" type="button" :class="button" class="gap-2 disabled:cursor-not-allowed" :disabled="!canRecoverAll || yearEndBusy" :aria-describedby="bulkRecoveryDisabledReason ? 'bulk-recovery-reason' : undefined" @click="openRecovery('all')"><RefreshCw class="size-4" aria-hidden="true" />Proses semua yang belum selesai</button>
                                </div>
                                <div v-if="showRecovery && bulkRecoveryDisabledReason" id="bulk-recovery-reason" class="flex items-start gap-2 rounded-md bg-muted/50 px-3 py-2 text-xs text-muted-foreground"><Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" /><span>{{ bulkRecoveryDisabledReason }}</span></div>
                                <div v-if="recoverySummary && recoverySummary.year === receivingYear" role="status" class="rounded-lg border border-border bg-muted/30 p-3">
                                    <p class="mb-2 text-sm font-semibold">Hasil pemulihan manual</p>
                                    <div class="grid grid-cols-2 gap-2 text-xs sm:grid-cols-5">
                                        <div v-for="item in [{ label: 'Berjaya', value: recoverySummary.completed }, { label: 'Sudah selesai', value: recoverySummary.already_completed }, { label: 'Ditangguh', value: recoverySummary.deferred }, { label: 'Gagal', value: recoverySummary.failed }, { label: 'Akaun sendiri', value: recoverySummary.excluded }]" :key="item.label"><p class="text-muted-foreground">{{ item.label }}</p><p class="mt-0.5 text-base font-semibold tabular-nums">{{ item.value }}</p></div>
                                    </div>
                                </div>
                                <section v-if="showRecovery && canRecover && recoveryTarget !== null" ref="recoveryPanel" tabindex="-1" class="rounded-lg border border-primary/30 bg-muted/20 p-3 outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                    <form class="space-y-3" @submit.prevent="submitRecovery">
                                        <h3 class="text-sm font-semibold">{{ recoveryTarget === 'all' ? 'Pemulihan semua pekerja yang belum selesai' : 'Pemulihan: ' + recoveryTarget.name }}</h3>
                                        <p class="text-xs text-muted-foreground">Tahun penerima {{ receivingYear }}. Server menyemak semula kelayakan, baki dan had Tabung sebelum posting.</p>
                                        <label :class="recordField">Sebab tindakan (maksimum 100 bait)<textarea v-model="recoveryForm.reason" :class="recordInput" rows="2" maxlength="100" required /></label>
                                        <label class="flex items-start gap-2 text-sm"><input v-model="recoveryForm.acknowledged" type="checkbox" required class="mt-1 accent-primary" /> Saya mengesahkan pemprosesan semula mengikut kelayakan dan baki yang sah.</label>
                                        <p v-for="(error, key) in recoveryForm.errors" :key="key" role="alert" class="text-xs text-destructive">{{ error }}</p>
                                        <div class="flex flex-wrap items-center gap-2"><button type="submit" :class="button" :disabled="yearEndBusy || !recoveryForm.reason.trim() || !recoveryForm.acknowledged">{{ recoveryForm.processing ? 'Memproses...' : 'Sahkan pemulihan' }}</button><button type="button" class="rounded-md border border-input px-3 py-2 text-sm" :disabled="yearEndBusy" @click="recoveryTarget = null">Batal</button><span v-if="!recoveryForm.reason.trim() || !recoveryForm.acknowledged" class="text-xs text-muted-foreground">Lengkapkan sebab dan pengesahan.</span></div>
                                    </form>
                                </section>
                            </div>
                            <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Rekod pemprosesan tahun cuti">
                                <table class="w-full min-w-[650px] text-left text-sm">
                                    <thead class="bg-table-header text-xs text-table-header-foreground"><tr><th scope="col" class="px-3 py-2">Pekerja</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Semakan terakhir</th><th scope="col" class="px-3 py-2">Catatan</th><th v-if="showRecovery" scope="col" class="px-3 py-2">Tindakan</th></tr></thead>
                                    <tbody class="divide-y divide-border">
                                        <tr v-for="row in transitions.data" :key="row.id" class="align-top hover:bg-muted/20">
                                            <td class="px-3 py-2"><p class="font-medium">{{ row.display_name }}</p><p class="text-xs text-muted-foreground">{{ row.employee_no }}</p></td>
                                            <td class="px-3 py-2"><span class="inline-flex whitespace-nowrap rounded-md px-2 py-1 text-xs font-medium" :class="statusStyles[row.outcome] ?? 'bg-muted text-muted-foreground'">{{ transitionLabels[row.outcome] ?? row.outcome }}</span></td>
                                            <td class="px-3 py-2 text-xs tabular-nums">{{ row.occurred_at ?? 'Belum ada' }}<span v-if="row.source" class="mt-1 block text-muted-foreground">{{ row.source === 'manual_year_transition' ? 'Pemulihan HR' : 'Scheduler' }}</span></td>
                                            <td class="max-w-64 px-3 py-2 text-xs leading-5">{{ row.reason === 'COMPLETED' ? 'Transaksi selesai' : row.reason === 'ALREADY_COMPLETED' ? 'Transaksi sedia ada disahkan' : (row.reason ?? 'Tiada') }}</td>
                                            <td v-if="showRecovery" class="px-3 py-2">
                                                <button type="button" class="whitespace-nowrap rounded-md border border-input px-2.5 py-1.5 text-xs font-medium enabled:hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50" :disabled="!row.can_recover || yearEndBusy" :aria-describedby="row.recovery_disabled_reason === bulkRecoveryDisabledReason && bulkRecoveryDisabledReason ? 'bulk-recovery-reason' : row.recovery_disabled_reason ? 'recovery-reason-' + row.id : undefined" @click="openRecovery({ id: row.id, name: row.display_name })">Proses semula</button>
                                                <span v-if="row.recovery_disabled_reason && row.recovery_disabled_reason !== bulkRecoveryDisabledReason" :id="'recovery-reason-' + row.id" class="mt-1 block max-w-40 text-xs text-muted-foreground">{{ row.recovery_disabled_reason }}</span>
                                            </td>
                                        </tr>
                                        <tr v-if="!transitions.data.length"><td :colspan="showRecovery ? 5 : 4" class="px-3 py-6 text-center text-sm text-muted-foreground">Tiada pekerja dalam tempoh perkhidmatan.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <CompactTablePagination :total="transitions.total" :page="transitions.current_page" :page-size="transitions.per_page" :busy="yearEndBusy" label="Halaman status pemprosesan" @change="transitionPage" />
                        </section>
                    </template>
                    <template v-else-if="yearEndTab === 'preview'">
                        <section class="rounded-xl border border-border bg-card p-3 sm:p-4">
                            <h2 class="text-sm font-semibold">Preview baki pekerja</h2>
                            <p class="mt-1 text-xs text-muted-foreground">Semak baki bebas, tempahan dilindungi dan had Tabung sebelum pindahan manual.</p>
                            <form class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="previewEmployee">
                                <label class="min-w-48 flex-1 space-y-1 text-xs font-medium">Pekerja<select v-model="employee" :class="recordInput" :disabled="yearEndBusy" required><option value="">Pilih pekerja</option><option v-for="item in employees" :key="item.id" :value="item.id">{{ item.employee_no }} · {{ item.display_name }}</option></select></label>
                                <button :class="button" type="submit" :disabled="!employee || yearEndBusy">Kira preview</button>
                            </form>
                            <p v-if="!employee" class="mt-2 text-xs text-muted-foreground">Pilih pekerja dahulu.</p>
                            <div v-if="selectedEmployee && Number(employee) === selectedEmployee" class="mt-4 border-t border-border pt-3">
                                <div class="flex flex-wrap items-center justify-between gap-2"><span class="text-sm text-muted-foreground">Had Tabung tahun penerima {{ receivingYear }}</span><span class="font-semibold tabular-nums">{{ days(props.cap) }}</span></div>
                                <p v-if="props.cap == null" class="mt-2 text-xs text-muted-foreground">Sahkan kelayakan tahun penerima di Profil &amp; Kelayakan.</p>
                                <div v-if="preview" class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3"><article v-for="[key, label] in previewFields" :key="key" class="rounded-lg border border-border px-3 py-2"><p class="text-xs text-muted-foreground">{{ label }}</p><p class="mt-1 text-lg font-semibold tabular-nums">{{ days(preview[key]) }}</p></article></div>
                            </div>
                        </section>
                        <section v-if="showManualClose" class="space-y-3 rounded-xl border border-border bg-card p-3 sm:p-4">
                            <h2 class="text-sm font-semibold">Pengesahan pindahan manual</h2>
                            <p class="text-xs leading-5 text-muted-foreground">Kedua-dua tahun mesti disahkan dan dikreditkan. Tempahan pending kekal dilindungi; pindahan dan pelupusan lebihan tertakluk kepada had Tabung serta FIFO. Untuk pemulihan kredit dan penutupan serentak, gunakan Status pemprosesan.</p>
                            <p v-if="closeNotice" role="status" class="text-sm">{{ closeNotice }}</p>
                            <p v-if="!closeEligibility?.can_post || Number(employee) !== selectedEmployee" class="rounded-md bg-muted/50 px-3 py-2 text-xs text-muted-foreground">{{ Number(employee) !== selectedEmployee ? 'Kira preview untuk pekerja yang dipilih.' : (closeEligibility?.reason ?? 'Preview dan had Tabung yang disahkan diperlukan.') }}</p>
                            <form v-if="closeEligibility?.can_post && Number(employee) === selectedEmployee" class="space-y-3" @submit.prevent="postClose">
                                <label :class="recordField">Sebab / rujukan pengesahan<textarea v-model="closeForm.reason" required maxlength="1000" rows="2" :class="recordInput" /></label>
                                <label class="flex items-start gap-2 text-sm"><input v-model="closeForm.acknowledged" type="checkbox" required class="mt-1 accent-primary" /> Saya telah menyemak baki, tempahan dan had. Pos pindahan, burn lebihan AL dan pelupusan lebihan Tabung (jika ada) mengikut FIFO.</label>
                                <p v-for="error in closeForm.errors" :key="error" role="alert" class="text-xs text-destructive">{{ error }}</p>
                                <div class="flex flex-wrap items-center gap-2"><button :class="button" :disabled="yearEndBusy || !closeForm.reason.trim() || !closeForm.acknowledged" type="submit">Sahkan penutupan tahun</button><span v-if="!closeForm.reason.trim() || !closeForm.acknowledged" class="text-xs text-muted-foreground">Lengkapkan sebab dan pengesahan.</span></div>
                            </form>
                            <button v-else type="button" :class="button" disabled>Sahkan penutupan tahun</button>
                        </section>
                    </template>
                </template>
                <form v-else class="@container/record-form rounded-xl border border-border bg-card" @submit.prevent="submit">
                    <div class="grid divide-y divide-border @min-[800px]/record-form:grid-cols-2 @min-[800px]/record-form:divide-x @min-[800px]/record-form:divide-y-0">
                        <section class="min-w-0 space-y-3 p-3 sm:p-4" aria-labelledby="record-leave-heading">
                            <h2 id="record-leave-heading" class="text-sm font-semibold">Butiran permohonan</h2>
                            <label :class="recordField">
                                <span>Pekerja</span>
                                <select v-model="form.employee" required :class="recordInput" :aria-invalid="!!form.errors.employee">
                                    <option value="">Pilih pekerja</option>
                                    <option v-for="item in employees" :key="item.id" :value="String(item.id)">{{ item.employee_no }} · {{ item.display_name }}</option>
                                </select>
                                <span v-if="form.errors.employee" :class="recordError">{{ form.errors.employee }}</span>
                            </label>

                            <div class="grid items-start gap-x-3 gap-y-2.5 @min-[380px]/record-form:grid-cols-2">
                                <label :class="recordField">
                                    <span>Jenis cuti</span>
                                    <select v-model="form.leave_type" :class="recordInput" :aria-invalid="!!form.errors.leave_type">
                                        <option value="AL">Cuti Tahunan (AL)</option>
                                        <option value="EL">Cuti Kecemasan (EL)</option>
                                    </select>
                                    <span v-if="form.errors.leave_type" :class="recordError">{{ form.errors.leave_type }}</span>
                                </label>
                                <label :class="recordField">
                                    <span>Sesi cuti</span>
                                    <select v-model="form.session" :class="recordInput" :aria-invalid="!!form.errors.session">
                                        <option value="FULL">Sehari penuh</option>
                                        <option value="AM">Separuh hari · Pagi</option>
                                        <option value="PM">Separuh hari · Petang</option>
                                    </select>
                                    <span v-if="form.errors.session" :class="recordError">{{ form.errors.session }}</span>
                                </label>
                                <label :class="recordField">
                                    <span>{{ form.session === 'FULL' ? 'Tarikh mula' : 'Tarikh cuti' }}</span>
                                    <input v-model="form.start" type="date" required :min="form.leave_type === 'AL' ? today : undefined" :max="form.leave_type === 'EL' ? today : (currentYear + 1) + '-12-31'" :class="recordInput" :aria-invalid="!!form.errors.start || (form.session !== 'FULL' && !!form.errors.end)" aria-describedby="record-date-hint" />
                                    <span v-if="form.errors.start" :class="recordError">{{ form.errors.start }}</span>
                                    <span v-if="form.session !== 'FULL' && form.errors.end" :class="recordError">{{ form.errors.end }}</span>
                                </label>
                                <label v-if="form.session === 'FULL'" :class="recordField">
                                    <span>Tarikh tamat</span>
                                    <input v-model="form.end" type="date" required :min="form.start" :max="form.leave_type === 'EL' ? today : (currentYear + 1) + '-12-31'" :class="recordInput" :aria-invalid="!!form.errors.end" aria-describedby="record-date-hint" />
                                    <span v-if="form.errors.end" :class="recordError">{{ form.errors.end }}</span>
                                </label>
                                <p id="record-date-hint" class="text-xs text-muted-foreground @min-[380px]/record-form:col-span-2">
                                    {{ form.leave_type === 'AL' ? 'AL: hari ini hingga akhir tahun hadapan.' : 'EL: hari ini atau tarikh lampau dalam tahun semasa.' }}
                                </p>
                            </div>
                        </section>

                        <section class="min-w-0 space-y-3 p-3 sm:p-4" aria-labelledby="record-hr-heading">
                            <h2 id="record-hr-heading" class="text-sm font-semibold">Rekod HR &amp; persetujuan staf</h2>
                            <div class="grid items-start gap-x-3 gap-y-2.5 @min-[440px]/record-form:grid-cols-2">
                                <label :class="recordField">
                                    <span>Alasan cuti <span v-if="form.leave_type === 'AL'" class="text-xs font-normal text-muted-foreground">(pilihan)</span></span>
                                    <textarea v-model="form.reason" :required="form.leave_type === 'EL'" rows="2" maxlength="1000" :class="[recordInput, 'resize-y']" :aria-invalid="!!form.errors.reason" />
                                    <span v-if="form.errors.reason" :class="recordError">{{ form.errors.reason }}</span>
                                </label>
                                <label :class="recordField">
                                    <span>Sebab direkod oleh HR</span>
                                    <textarea v-model="form.recording_reason" required rows="2" maxlength="1000" :class="[recordInput, 'resize-y']" :aria-invalid="!!form.errors.recording_reason" />
                                    <span v-if="form.errors.recording_reason" :class="recordError">{{ form.errors.recording_reason }}</span>
                                </label>
                                <label :class="recordField">
                                    <span>Rujukan persetujuan</span>
                                    <input v-model="form.consent_reference" required maxlength="120" :class="recordInput" :aria-invalid="!!form.errors.consent_reference" aria-describedby="record-consent-hint" placeholder="Contoh: REF-HR-2026-001" />
                                    <span v-if="form.errors.consent_reference" :class="recordError">{{ form.errors.consent_reference }}</span>
                                </label>
                                <label :class="recordField">
                                    <span>Masa pengesahan (MYT)</span>
                                    <input v-model="form.confirmed_at" type="datetime-local" required :class="recordInput" :aria-invalid="!!form.errors.confirmed_at" />
                                    <span v-if="form.errors.confirmed_at" :class="recordError">{{ form.errors.confirmed_at }}</span>
                                </label>
                                <p id="record-consent-hint" class="text-xs text-muted-foreground @min-[440px]/record-form:col-span-2">Masukkan rujukan sahaja, tanpa maklumat sulit.</p>
                            </div>
                        </section>
                    </div>

                    <footer class="space-y-2.5 border-t border-border px-3 py-2.5 sm:px-4">
                        <div v-if="Object.keys(form.errors).length" role="alert" class="rounded-md bg-destructive/5 px-2.5 py-2 text-sm text-destructive">
                            <p>Semak maklumat pada ruangan yang ditandakan.</p>
                            <p v-if="form.errors.key">{{ form.errors.key }}</p>
                        </div>
                        <p v-if="success" role="status" class="text-sm font-medium text-emerald-700 dark:text-emerald-300">Permohonan berjaya direkodkan dan dihantar untuk proses kelulusan.</p>
                        <div class="flex flex-col gap-2.5 @min-[520px]/record-form:flex-row @min-[520px]/record-form:items-center">
                            <div class="flex-1">
                                <label class="flex w-fit items-start gap-2 py-1 text-sm">
                                    <input v-model="form.consent_acknowledged" type="checkbox" required class="mt-0.5 size-4 shrink-0 rounded accent-primary focus-visible:ring-2 focus-visible:ring-ring" :aria-invalid="!!form.errors.consent_acknowledged" />
                                    <span>Saya mengesahkan staf telah memberi persetujuan untuk permohonan ini.</span>
                                </label>
                                <p v-if="form.errors.consent_acknowledged" :class="recordError">{{ form.errors.consent_acknowledged }}</p>
                            </div>
                            <button type="submit" :class="[button, 'shrink-0 justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring']" :disabled="form.processing">
                                {{ form.processing ? 'Menghantar permohonan…' : 'Hantar permohonan staf' }}
                            </button>
                        </div>
                    </footer>
                </form>
            </main>
        </div>
    </div>
</template>
