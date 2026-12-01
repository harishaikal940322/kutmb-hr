<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';

type Row = Record<string, string | number | null>;
type Page = { data: Row[]; prev_page_url: string | null; next_page_url: string | null; total: number };
type Mode = 'ledger' | 'reports' | 'year-end' | 'record';
const props = defineProps<{
    access: AnnualAccess; mode: Mode; year: number; currentYear: number; today?: string;
    entries?: Page; balance?: { annual_half_day_units: number; tabung_half_day_units: number } | null; employeeName?: string;
    deficitsOnly?: boolean; summary?: Row[]; reviews?: Page; reviewSlots?: Record<string, { id: number; leave_date: string; session_code: string }[]>; accounts?: Page; employees?: { id: number; employee_no: string; display_name: string }[];
    selectedEmployee?: number | null; cap?: number | null; preview?: Record<string, number | string | boolean> | null;
    closeEligibility?: { can_post: boolean; reason: string | null; snapshot: { annual: number; pending: number; tabung: number; transfer: number } | null } | null;
}>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }] } });
const titles = { ledger: 'Baki & transaksi saya', reports: 'Laporan & semakan HR', 'year-end': 'Pratonton tutup tahun', record: 'Rekod bagi pihak staf' };
const year = ref(props.year);
const deficitsOnly = ref(props.deficitsOnly ?? false);
const employee = ref<number | ''>(props.selectedEmployee ?? '');
const success = ref(false);
const closeForm = useForm({ employee: 0, year: props.year, cap: 0, annual: 0, pending: 0, tabung: 0, transfer: 0, reason: '', acknowledged: false });
const closeNotice = ref('');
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
const selectedEmployee = computed(() => props.employees?.find((item) => String(item.id) === form.employee) ?? null);
const input = 'block min-h-11 w-full rounded-lg border border-input bg-background px-3 py-2.5 text-sm outline-none transition focus-visible:ring-2 focus-visible:ring-ring';
const textareaInput = input + ' min-h-28 resize-y';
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
    ['posted_annual_half_day_units', 'Baki AL dipos'], ['pending_annual_hold_half_day_units', 'Tempahan / semakan HR dilindungi'],
    ['free_annual_half_day_units', 'Baki AL bebas'], ['tabung_capacity_half_day_units', 'Kapasiti Tabung'],
    ['transfer_half_day_units', 'Cadangan pindahan'], ['untransferred_half_day_units', 'Lebihan AL untuk burn'],
];
</script>

<template>
    <Head :title="titles[mode]" />
    <div class="@container/leave-module mx-auto flex w-full min-w-0 max-w-[100rem] flex-col bg-background text-foreground">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" :active="mode" />
            <main class="min-w-0 space-y-5 px-1 py-2">
                <header v-if="mode === 'record'" class="space-y-2">
                    <p class="text-xs font-semibold tracking-[0.14em] text-primary uppercase">MOD-005 · PENGURUSAN CUTI</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ titles[mode] }}</h1>
                        <span class="rounded-full border border-primary/20 bg-primary/5 px-2.5 py-1 text-xs font-semibold text-primary">Akses HR</span>
                    </div>
                    <p class="max-w-2xl text-sm leading-6 text-muted-foreground">Rekodkan permohonan bagi pihak staf selepas persetujuan diterima dan pengesahan dibuat oleh staf berkenaan.</p>
                </header>
                <header v-else>
                    <p class="text-xs font-semibold text-primary uppercase">Data pembangunan</p>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight">{{ titles[mode] }}</h1>
                </header>
                <form v-if="mode !== 'record'" class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-4" @submit.prevent="filter">
                    <label class="space-y-1 text-sm font-medium">Tahun<input v-model.number="year" type="number" min="1900" :max="currentYear + 1" required :class="input" /></label>
                    <label v-if="mode === 'reports' && year < currentYear" class="flex min-h-10 items-center gap-2 text-sm"><input v-model="deficitsOnly" type="checkbox" class="accent-primary" />Defisit AL dipos sahaja</label>
                    <template v-if="mode === 'year-end'">
                        <label class="min-w-48 flex-1 space-y-1 text-sm font-medium">Pekerja<select v-model="employee" required :class="input"><option value="">Pilih pekerja</option><option v-for="item in employees" :key="item.id" :value="item.id">{{ item.employee_no }} · {{ item.display_name }}</option></select></label>
                        <p class="text-xs text-muted-foreground">Cap diambil daripada kelayakan tahun penerima yang disahkan HR.</p>
                    </template>
                    <button :class="button" type="submit">{{ mode === 'year-end' ? 'Kira pratonton' : 'Semak' }}</button>
                </form>
                <template v-if="mode === 'ledger'">
                    <p class="text-sm text-muted-foreground">{{ employeeName }} · AL tahun dipilih; Tabung ialah lejar berterusan semua tahun.</p>
                    <div v-if="balance" class="grid gap-3 sm:grid-cols-2"><div class="rounded-xl border border-border bg-card p-4"><p class="text-sm text-muted-foreground">AL dipos</p><p class="mt-2 text-2xl font-semibold">{{ days(balance.annual_half_day_units) }}</p></div><div class="rounded-xl border border-border bg-card p-4"><p class="text-sm text-muted-foreground">Tabung dipos</p><p class="mt-2 text-2xl font-semibold">{{ days(balance.tabung_half_day_units) }}</p></div></div>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-3 font-semibold">Lejar transaksi</h2><table class="w-full min-w-[520px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Tarikh rekod</th><th class="p-2">Akaun</th><th class="p-2">Jenis</th><th class="p-2">Perubahan</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in entries?.data" :key="row.id"><td class="p-2">{{ row.created_at }}</td><td class="p-2">{{ row.annual_account_id ? 'AL' : 'Tabung ' + (row.source_year ?? '') }}</td><td class="p-2 break-all">{{ row.kind }}</td><td class="p-2">{{ Number(row.signed_half_day_units) > 0 ? '+' : '' }}{{ days(row.signed_half_day_units) }}</td></tr></tbody></table><p v-if="!entries?.data.length" class="p-3 text-sm text-muted-foreground">Tiada transaksi.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="entries?.prev_page_url" :href="entries.prev_page_url">Sebelum</Link><Link v-if="entries?.next_page_url" :href="entries.next_page_url">Seterusnya</Link></nav></section>
                </template>
                <template v-else-if="mode === 'reports'">
                    <section class="rounded-xl border border-border bg-card p-4"><h2 class="font-semibold">Ringkasan status permohonan {{ year }}</h2><p class="mt-1 text-xs text-muted-foreground">Bilangan permohonan dan tempoh dimohon, bukan jumlah penggunaan rasmi.</p><div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><article v-for="row in summary" :key="String(row.leave_type) + row.status" class="rounded-lg border border-border p-3"><p class="text-xs break-words text-muted-foreground">{{ row.leave_type }} · {{ row.status }}</p><p class="mt-1 text-xl font-semibold">{{ row.request_count }} permohonan</p><p class="text-sm">{{ days(row.units) }}</p></article></div><p v-if="!summary?.length" class="mt-3 text-sm text-muted-foreground">Tiada permohonan.</p></section>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-3 font-semibold">Kelayakan & baki pekerja</h2><div v-if="props.year < currentYear" class="mb-3 space-y-1 text-sm text-muted-foreground"><p>Defisit tahun terdahulu untuk semakan HR sahaja. Tiada potongan AL tahun semasa, Tabung atau gaji secara automatik.</p><p>Defisit dipos ialah baki AL negatif sebenar; kekurangan unjuran turut mengambil kira tempahan dan semakan HR yang dilindungi. Kedua-duanya bukan jumlah yang perlu ditambah bersama.</p><p v-if="props.deficitsOnly" class="font-medium">{{ accounts?.total ?? 0 }} pekerja dengan defisit dipos bagi tahun {{ props.year }}. Penapis ini tidak termasuk kekurangan unjuran semata-mata.</p></div><table class="w-full min-w-[620px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Staf</th><th class="p-2">Kelayakan</th><th class="p-2">AL dipos</th><th class="p-2">AL pending</th><th class="p-2">Tabung dipos</th><th class="p-2">Tabung pending</th><th v-if="props.year < currentYear" class="p-2">Semakan tahun lama</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in accounts?.data" :key="row.id"><td class="p-2">{{ row.display_name }}<span class="block text-xs text-muted-foreground">{{ row.employee_no }}</span></td><td class="p-2">{{ days(row.confirmed_half_day_units) }}</td><td class="p-2">{{ days(row.annual_posted) }}</td><td class="p-2">{{ days(row.annual_pending) }}</td><td class="p-2">{{ days(row.tabung_posted) }}</td><td class="p-2">{{ days(row.tabung_pending) }}</td><td v-if="props.year < currentYear" class="p-2"><template v-if="row.historical_deficit_units !== null"><span>{{ Number(row.historical_closed) === 1 ? 'Tahun ditutup' : 'Belum ditutup' }}</span><span v-if="Number(row.historical_deficit_units) > 0" class="block font-medium text-destructive">Defisit dipos: {{ days(row.historical_deficit_units) }}</span><span v-if="Number(row.historical_projected_shortfall_units) > 0" class="block text-muted-foreground">Kekurangan unjuran: {{ days(row.historical_projected_shortfall_units) }} · semakan HR</span></template><span v-else class="text-muted-foreground">Tiada akaun AL</span></td></tr></tbody></table><p v-if="!accounts?.data.length" class="p-3 text-sm text-muted-foreground">Tiada rekod untuk penapis ini.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="accounts?.prev_page_url" :href="accounts.prev_page_url">Sebelum</Link><Link v-if="accounts?.next_page_url" :href="accounts.next_page_url">Seterusnya</Link></nav></section>
                    <section class="overflow-x-auto rounded-xl border border-border bg-card p-4"><h2 class="mb-2 font-semibold">Kes semakan HR</h2><p class="mb-3 text-sm text-muted-foreground">EL retrospektif atau AL lewat ditolak. Ini rekod semakan, bukan keputusan kehadiran atau potongan gaji.</p><table class="w-full min-w-[560px] text-left text-sm"><thead class="border-b border-border text-muted-foreground"><tr><th class="p-2">Staf</th><th class="p-2">Rujukan</th><th class="p-2">Jenis</th><th class="p-2">Dibuka</th><th class="p-2">Hasil / tindakan</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in reviews?.data" :key="row.id"><td class="p-2">{{ row.display_name }}</td><td class="p-2 break-all">{{ row.request_key }}</td><td class="p-2">{{ row.review_code }}<span v-if="Number(row.legacy_missing_claim) === 1" class="block text-xs text-muted-foreground">Legacy: sumber belum disahkan. Rekonsiliasi tertakluk pada bukti sumber asal.</span></td><td class="p-2">{{ row.opened_at }}</td><td class="p-2"><span v-if="row.finding">{{ findingLabels[String(row.finding)] ?? row.finding }}<span v-if="row.finding === 'PARTIAL_NON_USE_CONFIRMED'" class="block text-xs text-muted-foreground">{{ row.partial_non_use_count }} sesi disahkan tidak digunakan; selebihnya kekal dilindungi.</span></span><button v-else-if="row.can_record" type="button" class="text-primary underline" @click="openReview(Number(row.id))">Rekod hasil</button><span v-else>Belum direkodkan</span></td></tr></tbody></table><p v-if="reviewNotice" role="status" class="mt-3 text-sm">{{ reviewNotice }}</p><form v-if="selectedReview !== null" class="mt-4 space-y-3 rounded-lg border border-border p-4" @submit.prevent="saveReview"><h3 class="font-semibold">Hasil semakan #{{ selectedReview }}</h3><p class="text-xs text-muted-foreground">Rekod bukti sintetik sahaja. Pengesahan semua atau sebahagian sesi AL lama tidak digunakan boleh memindahkan baki yang layak ke Tabung atau burn lebihan. Sesi lain kekal untuk semakan HR; tiada perubahan gaji.</p><label class="block text-sm">Dapatan<select v-model="reviewForm.finding" :class="input"><template v-for="(label, code) in findingLabels" :key="code"><option v-if="(code !== 'NO_ABSENCE_CONFIRMED' || reviews?.data.find(row => Number(row.id) === selectedReview)?.review_code === 'LATE_AL_REJECTION') && (code !== 'PARTIAL_NON_USE_CONFIRMED' || !!reviewSlots?.[String(selectedReview)]?.length)" :value="code">{{ label }}</option></template></select></label><fieldset v-if="reviewForm.finding === 'PARTIAL_NON_USE_CONFIRMED'" class="space-y-2 rounded-lg border border-border p-3"><legend class="px-1 text-sm font-semibold">Sesi disahkan tidak digunakan</legend><p class="text-xs text-muted-foreground">Tandakan sesi berdasarkan bukti HR sahaja. Sesi lain kekal dilindungi untuk tindakan lanjut; tiada potongan kehadiran atau gaji automatik.</p><label v-for="slot in reviewSlots?.[String(selectedReview)] ?? []" :key="slot.id" class="flex items-center gap-2 text-sm"><input v-model="reviewForm.unused_slots" type="checkbox" :value="Number(slot.id)" />{{ slot.leave_date }} · {{ slot.session_code }}</label></fieldset><label class="block text-sm">Catatan<textarea v-model="reviewForm.note" :class="input" required maxlength="1000" /></label><label class="block text-sm">Rujukan bukti<input v-model="reviewForm.evidence_reference" :class="input" required maxlength="255" /></label><p v-for="(error, field) in reviewForm.errors" :key="field" class="text-sm text-destructive">{{ error }}</p><div class="flex gap-3"><button :class="button" :disabled="reviewForm.processing">Simpan hasil</button><button type="button" class="text-sm" @click="selectedReview = null">Batal</button></div></form><p v-if="!reviews?.data.length" class="p-3 text-sm text-muted-foreground">Tiada kes semakan.</p><nav class="mt-3 flex gap-4 text-sm text-primary"><Link v-if="reviews?.prev_page_url" :href="reviews.prev_page_url">Sebelum</Link><Link v-if="reviews?.next_page_url" :href="reviews.next_page_url">Seterusnya</Link></nav></section>
                </template>
                <template v-else-if="mode === 'year-end'">
                    <p class="rounded-xl border border-border bg-muted/30 p-4 text-sm leading-6">Pratonton dahulu. Baki pending tidak dipindahkan. Pindahan manual hanya tersedia jika kedua-dua tahun sudah dikreditkan, cap tidak menurun dan semua baki layak muat dalam Tabung. Tiada pelupusan automatik.</p>
                    <div v-if="selectedEmployee" class="rounded-xl border border-border bg-card p-4">
                        <p class="text-sm text-muted-foreground">Had Tabung tahun penerima {{ props.year + 1 }}</p>
                        <p class="mt-1 text-xl font-semibold">{{ days(props.cap) }}</p>
                        <p v-if="props.cap == null" class="mt-2 text-sm text-muted-foreground">Sahkan kelayakan tahun penerima di Profil &amp; Kelayakan sebelum membuat pratonton.</p>
                    </div>
                    <div v-if="preview" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><article v-for="[key, label] in previewFields" :key="key" class="rounded-xl border border-border bg-card p-4"><p class="text-sm text-muted-foreground">{{ label }}</p><p class="mt-2 text-xl font-semibold">{{ days(preview[key]) }}</p></article></div>
                    <p v-if="closeNotice" role="status" class="text-sm">{{ closeNotice }}</p>
                    <p v-if="closeEligibility && !closeEligibility.can_post" class="rounded-lg border border-border bg-muted/30 p-3 text-sm">{{ closeEligibility.reason }}</p>
                    <form v-if="closeEligibility?.can_post" class="space-y-4 rounded-xl border border-border bg-card p-4" @submit.prevent="postClose">
                        <h2 class="font-semibold">Pengesahan pindahan</h2>
                        <label class="space-y-1 text-sm font-medium">Sebab / rujukan pengesahan<textarea v-model="closeForm.reason" required maxlength="1000" :class="input" /></label>
                        <label class="flex gap-2 text-sm"><input v-model="closeForm.acknowledged" type="checkbox" required class="accent-primary" /> Saya telah menyemak baki, tempahan dan had. Pos pindahan, burn lebihan AL dan pelupusan lebihan Tabung (jika ada) mengikut FIFO.</label>
                        <p v-for="error in closeForm.errors" :key="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                        <button :class="button" :disabled="closeForm.processing" type="submit">Sahkan penutupan tahun</button>
                    </form>
                </template>
                <form v-else class="max-w-4xl space-y-4" @submit.prevent="submit">
                    <section class="flex items-start gap-3 rounded-xl border border-primary/20 bg-primary/[0.04] p-4 sm:p-5">
                        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-sm font-bold text-primary">HR</span>
                        <div class="min-w-0 space-y-1">
                            <h2 class="text-sm font-semibold">Tanggungjawab pegawai HR</h2>
                            <p class="text-sm leading-6 text-muted-foreground">Staf yang dipilih kekal sebagai pemohon. Akaun HR direkodkan sebagai pelaksana sahaja. Pastikan persetujuan dan masa pengesahan staf telah diterima sebelum menghantar permohonan.</p>
                        </div>
                    </section>

                    <section class="space-y-4 rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5" aria-labelledby="record-employee-heading">
                        <div class="flex items-start gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">1</span>
                            <div class="min-w-0">
                                <h2 id="record-employee-heading" class="font-semibold">Maklumat pemohon</h2>
                                <p class="mt-0.5 text-sm text-muted-foreground">Pilih staf yang telah memberikan persetujuan untuk permohonan ini.</p>
                            </div>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(15rem,0.8fr)] sm:items-end">
                            <label class="grid gap-1.5 text-sm font-medium">
                                Pekerja <span class="text-destructive">*</span>
                                <select v-model="form.employee" required :class="input" :aria-invalid="!!form.errors.employee">
                                    <option value="">Pilih pekerja</option>
                                    <option v-for="item in employees" :key="item.id" :value="String(item.id)">{{ item.employee_no }} · {{ item.display_name }}</option>
                                </select>
                                <span class="text-xs font-normal text-muted-foreground">Hanya staf aktif yang mempunyai pautan akaun dipaparkan.</span>
                                <span v-if="form.errors.employee" class="text-xs font-medium text-destructive">{{ form.errors.employee }}</span>
                            </label>
                            <div v-if="selectedEmployee" class="rounded-lg border border-border bg-muted/30 px-3 py-2.5">
                                <p class="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">Pemohon dipilih</p>
                                <p class="mt-1 text-sm font-semibold">{{ selectedEmployee.display_name }}</p>
                                <p class="mt-0.5 font-mono text-xs text-muted-foreground">{{ selectedEmployee.employee_no }}</p>
                            </div>
                            <div v-else class="rounded-lg border border-dashed border-border px-3 py-3 text-xs leading-5 text-muted-foreground sm:min-h-[4.5rem]">
                                Ringkasan staf akan dipaparkan selepas pekerja dipilih.
                            </div>
                        </div>
                    </section>

                    <section class="space-y-4 rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5" aria-labelledby="record-leave-heading">
                        <div class="flex items-start gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">2</span>
                            <div class="min-w-0">
                                <h2 id="record-leave-heading" class="font-semibold">Butiran permohonan cuti</h2>
                                <p class="mt-0.5 text-sm text-muted-foreground">Tetapkan jenis cuti, sesi dan tempoh yang dimohon oleh staf.</p>
                            </div>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="grid gap-1.5 text-sm font-medium">
                                Jenis cuti <span class="text-destructive">*</span>
                                <select v-model="form.leave_type" :class="input">
                                    <option value="AL">Cuti Tahunan (AL)</option>
                                    <option value="EL">Cuti Kecemasan (EL)</option>
                                </select>
                                <span class="text-xs font-normal text-muted-foreground">AL boleh direkodkan untuk hari ini hingga akhir tahun hadapan. EL terhad kepada hari ini atau tarikh lampau dalam tahun semasa.</span>
                                <span v-if="form.errors.leave_type" class="text-xs font-medium text-destructive">{{ form.errors.leave_type }}</span>
                            </label>
                            <label class="grid gap-1.5 text-sm font-medium">
                                Sesi cuti <span class="text-destructive">*</span>
                                <select v-model="form.session" :class="input">
                                    <option value="FULL">Sehari penuh</option>
                                    <option value="AM">Separuh hari · Pagi</option>
                                    <option value="PM">Separuh hari · Petang</option>
                                </select>
                                <span class="text-xs font-normal text-muted-foreground">Separuh hari hanya boleh direkodkan untuk satu tarikh.</span>
                                <span v-if="form.errors.session" class="text-xs font-medium text-destructive">{{ form.errors.session }}</span>
                            </label>
                            <label class="grid gap-1.5 text-sm font-medium">
                                Tarikh mula <span class="text-destructive">*</span>
                                <input v-model="form.start" type="date" required :min="form.leave_type === 'AL' ? today : undefined" :max="form.leave_type === 'EL' ? today : (currentYear + 1) + '-12-31'" :class="input" :aria-invalid="!!form.errors.start" />
                                <span v-if="form.errors.start" class="text-xs font-medium text-destructive">{{ form.errors.start }}</span>
                            </label>
                            <label class="grid gap-1.5 text-sm font-medium">
                                Tarikh tamat <span v-if="form.session === 'FULL'" class="text-destructive">*</span>
                                <input v-model="form.end" type="date" :required="form.session === 'FULL'" :disabled="form.session !== 'FULL'" :min="form.start" :max="form.leave_type === 'EL' ? today : (currentYear + 1) + '-12-31'" :class="[input, form.session !== 'FULL' ? 'cursor-not-allowed bg-muted text-muted-foreground' : '']" :aria-invalid="!!form.errors.end" />
                                <span class="text-xs font-normal text-muted-foreground">{{ form.session === 'FULL' ? 'Pilih tarikh akhir bagi tempoh cuti.' : 'Tarikh tamat ditetapkan sama dengan tarikh mula untuk sesi separuh hari.' }}</span>
                                <span v-if="form.errors.end" class="text-xs font-medium text-destructive">{{ form.errors.end }}</span>
                            </label>
                        </div>
                    </section>

                    <section class="space-y-4 rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5" aria-labelledby="record-justification-heading">
                        <div class="flex items-start gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">3</span>
                            <div class="min-w-0">
                                <h2 id="record-justification-heading" class="font-semibold">Alasan &amp; rekod HR</h2>
                                <p class="mt-0.5 text-sm text-muted-foreground">Asingkan alasan yang diberikan oleh staf daripada sebab tindakan direkodkan oleh HR.</p>
                            </div>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="grid gap-1.5 text-sm font-medium">
                                Alasan cuti <span v-if="form.leave_type === 'EL'" class="text-destructive">*</span><span v-else class="text-xs font-normal text-muted-foreground">(Pilihan)</span>
                                <textarea v-model="form.reason" :required="form.leave_type === 'EL'" maxlength="1000" :class="textareaInput" :aria-invalid="!!form.errors.reason" placeholder="Masukkan alasan yang diberikan oleh staf..." />
                                <span class="text-xs font-normal text-muted-foreground">{{ form.leave_type === 'EL' ? 'Wajib diisi untuk Cuti Kecemasan.' : 'Boleh dikosongkan untuk Cuti Tahunan.' }}</span>
                                <span v-if="form.errors.reason" class="text-xs font-medium text-destructive">{{ form.errors.reason }}</span>
                            </label>
                            <label class="grid gap-1.5 text-sm font-medium">
                                Sebab rekod oleh HR <span class="text-destructive">*</span>
                                <textarea v-model="form.recording_reason" required maxlength="1000" :class="textareaInput" :aria-invalid="!!form.errors.recording_reason" placeholder="Nyatakan sebab permohonan direkodkan oleh HR..." />
                                <span class="text-xs font-normal text-muted-foreground">Catatan dalaman tentang tindakan merekod bagi pihak staf.</span>
                                <span v-if="form.errors.recording_reason" class="text-xs font-medium text-destructive">{{ form.errors.recording_reason }}</span>
                            </label>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="grid gap-1.5 text-sm font-medium">
                                Rujukan bukti persetujuan <span class="text-destructive">*</span>
                                <input v-model="form.consent_reference" required maxlength="120" :class="input" :aria-invalid="!!form.errors.consent_reference" placeholder="Contoh: REF-HR-2026-001" />
                                <span class="text-xs font-normal text-muted-foreground">Masukkan rujukan sahaja, bukan kandungan sulit atau maklumat peribadi berlebihan.</span>
                                <span v-if="form.errors.consent_reference" class="text-xs font-medium text-destructive">{{ form.errors.consent_reference }}</span>
                            </label>
                            <label class="grid gap-1.5 text-sm font-medium">
                                Masa pengesahan staf <span class="text-destructive">*</span>
                                <input v-model="form.confirmed_at" type="datetime-local" required :class="input" :aria-invalid="!!form.errors.confirmed_at" />
                                <span class="text-xs font-normal text-muted-foreground">Gunakan waktu Malaysia (UTC+08:00) ketika staf mengesahkan persetujuan.</span>
                                <span v-if="form.errors.confirmed_at" class="text-xs font-medium text-destructive">{{ form.errors.confirmed_at }}</span>
                            </label>
                        </div>
                    </section>

                    <section class="space-y-4 rounded-xl border border-border bg-muted/20 p-4 sm:p-5" aria-labelledby="record-confirm-heading">
                        <div class="flex items-start gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">4</span>
                            <div class="min-w-0">
                                <h2 id="record-confirm-heading" class="font-semibold">Pengesahan sebelum hantar</h2>
                                <p class="mt-0.5 text-sm text-muted-foreground">Semak semula maklumat dan sahkan bahawa persetujuan staf telah diterima.</p>
                            </div>
                        </div>
                        <label class="flex items-start gap-3 rounded-lg border border-border bg-card p-4 text-sm leading-6">
                            <input v-model="form.consent_acknowledged" type="checkbox" required class="mt-1 size-4 shrink-0 accent-primary" />
                            <span>Saya mengesahkan bahawa persetujuan staf telah diterima sebelum permohonan ini direkodkan dan dihantar untuk proses kelulusan.</span>
                        </label>
                        <span v-if="form.errors.consent_acknowledged" class="block text-xs font-medium text-destructive">{{ form.errors.consent_acknowledged }}</span>
                    </section>

                    <div v-if="Object.keys(form.errors).length" role="alert" class="rounded-lg border border-destructive/30 bg-destructive/5 p-4">
                        <p class="text-sm font-semibold text-destructive">Permohonan belum dapat dihantar.</p>
                        <p class="mt-1 text-sm text-muted-foreground">Sila semak mesej ralat pada ruangan yang ditandakan dan lengkapkan maklumat yang diperlukan.</p>
                        <p v-if="form.errors.key" class="mt-2 text-sm text-destructive">{{ form.errors.key }}</p>
                    </div>
                    <p v-if="success" role="status" class="rounded-lg border border-emerald-600/20 bg-emerald-600/5 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">Permohonan berjaya direkodkan dan dihantar untuk proses kelulusan.</p>

                    <footer class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-card p-4 shadow-sm">
                        <p class="max-w-lg text-xs leading-5 text-muted-foreground">Permohonan akan dihantar menggunakan identiti staf yang dipilih. Pastikan semua maklumat dan bukti persetujuan telah disemak.</p>
                        <button type="submit" :class="button" :disabled="form.processing">
                            {{ form.processing ? 'Menghantar permohonan…' : 'Hantar permohonan staf' }}
                        </button>
                    </footer>
                </form>
            </main>
        </div>
    </div>
</template>
