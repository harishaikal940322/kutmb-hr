<script setup lang="ts">
import BatchAdjustmentForm from './BatchAdjustmentForm.vue';
import BatchAdjustmentRecords, { type Batch } from './BatchAdjustmentRecords.vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { computed, ref, watch } from 'vue';
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';

type Adjustment = {
    id: number;
    display_name: string;
    employee_no: string;
    leave_year: number;
    bucket: string;
    source_year: number | null;
    signed_units: number;
    reason: string;
    evidence_reference: string;
    prepared_balance: number;
    prepared_pending: number;
    status: 'PENDING' | 'APPROVED' | 'REJECTED';
    before_units: number | null;
    after_units: number | null;
    decision_reason: string | null;
    prepared_by_name: string;
    decided_by_name: string | null;
    historical_eligible: number | boolean;
    reconciliation_transfer: number | null;
    reconciliation_burn: number | null;
    can_decide: boolean;
    promotion_url: string | null;
    promotion_decision: boolean;
};
type SpecialCase = {
    id: number;
    request_key: string;
    display_name: string;
    employee_no: string;
    status: string;
    request_reason: string;
    evidence_reference: string;
    actual_return_date: string | null;
    actual_return_session: string | null;
    unused_half_day_units: number | null;
    reconciliation_transfer: number | null;
    reconciliation_burn: number | null;
};
type ListingTab = 'records' | 'special';
const props = defineProps<{
    access: AnnualAccess;
    canPrepare: boolean;
    year: number;
    employees: { id: number; employee_no: string; display_name: string }[];
    batches: { data: Batch[]; current_page: number; per_page: number; total: number };
    adjustments: { data: Adjustment[]; current_page: number; per_page: number; total: number };
    specialCases: { data: SpecialCase[]; current_page: number; prev_page_url: string | null; next_page_url: string | null };
    specialCandidates: { request_key: string; display_name: string; employee_no: string; leave_year: number }[];
}>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }] } });

const indexPath = '/leave/annual/adjustments';
const page = usePage();
const listingTab = computed<ListingTab>(() => {
    const params = new URLSearchParams(page.url.split('?')[1]?.split('#')[0]);
    const tab = params.get('tab');
    return tab === 'special' || (tab === null && params.has('special_page')) ? 'special' : 'records';
});
const activeTab = ref<string | number>(listingTab.value);
watch(listingTab, (tab) => { activeTab.value = tab; });
watch(() => props.canPrepare, (allowed) => {
    if (!allowed && ['prepare', 'all'].includes(String(activeTab.value))) activeTab.value = 'records';
});

const prepare = useForm({ employee: '', bucket: 'AL', leave_year: props.year - 1, historical_eligible: false, source_year: props.year, units: '', reason: '', evidence_reference: '', key: '' });
const decide = useForm({ decision: 'APPROVED', reason: '', key: '', historical_verified: false });
const special = useForm({ request_key: '', reason: '', evidence_reference: '', key: '' });
const selected = ref<number | null>(null);
const selectedSpecial = ref<number | null>(null);
const notice = ref('');
const loadingPage = ref(false);
const busy = computed(() => loadingPage.value || prepare.processing || decide.processing || special.processing);

const tabStyle = 'min-h-10 whitespace-nowrap rounded-t-md border-b-2 border-transparent px-3 text-sm font-medium text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring data-[state=active]:border-primary data-[state=active]:bg-accent data-[state=active]:text-accent-foreground';
const panel = 'min-w-0 space-y-3 pt-3 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';
const input = 'block min-h-10 w-full min-w-0 rounded-md border border-input bg-background px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';
const field = 'block min-w-0 space-y-1 text-sm font-medium';
const button = 'inline-flex min-h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const smallButton = 'inline-flex min-h-8 items-center justify-center rounded-md border border-input px-2.5 text-xs font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-40';
const statusStyle = 'inline-flex rounded-full bg-muted px-2 py-0.5 text-xs font-medium whitespace-nowrap';
const adjustmentStatuses = { PENDING: 'Menunggu semakan', APPROVED: 'Diluluskan', REJECTED: 'Ditolak' };
const specialStatuses: Record<string, string> = { REQUESTED: 'Menunggu HR', HR_VERIFIED: 'Menunggu Pengurus Besar', CONFIRMED: 'Disahkan', REJECTED: 'Ditolak' };

function visitPage(tab: ListingTab | 'batch', target: number) {
    if (busy.value) return;
    const recordPage = tab === 'records' ? target : props.adjustments.current_page;
    const specialPage = tab === 'special' ? target : props.specialCases.current_page;
    router.get(indexPath, {
        tab: tab === 'batch' ? 'records' : tab,
        ...((tab === 'batch' ? target : props.batches.current_page) > 1 ? { batch_page: tab === 'batch' ? target : props.batches.current_page } : {}),
        ...(recordPage > 1 ? { page: recordPage } : {}),
        ...(specialPage > 1 ? { special_page: specialPage } : {}),
    }, {
        preserveState: true,
        preserveScroll: true,
        onStart: () => { loadingPage.value = true; },
        onFinish: () => { loadingPage.value = false; },
    });
}

function send() {
    if (busy.value) return;
    prepare.key ||= crypto.randomUUID();
    prepare.post(indexPath, {
        preserveScroll: true,
        onError: () => { activeTab.value = 'prepare'; },
        onSuccess: () => { prepare.reset(); notice.value = 'Pelarasan disediakan. Baki belum berubah.'; },
    });
}

function sendSpecial() {
    if (busy.value) return;
    special.key ||= crypto.randomUUID();
    special.post(indexPath + '/special', {
        preserveScroll: true,
        onError: () => { activeTab.value = 'special'; },
        onSuccess: () => { special.reset(); notice.value = 'Pelarasan khas disediakan. Baki belum berubah.'; },
    });
}

function open(id: number) {
    selected.value = selected.value === id ? null : id;
    decide.reset();
    decide.clearErrors();
}

function decision(id: number) {
    if (busy.value) return;
    decide.key ||= crypto.randomUUID();
    decide.post(indexPath + '/' + id + '/decision', {
        preserveScroll: true,
        onError: () => { activeTab.value = 'records'; },
        onSuccess: () => { selected.value = null; decide.reset(); notice.value = 'Keputusan direkodkan.'; },
    });
}

function days(value: number | null) {
    return value === null ? '—' : (Number(value) / 2).toLocaleString('ms-MY', { maximumFractionDigits: 1 }) + ' hari';
}
</script>

<template>
    <Head title="Pelarasan Baki" />
    <div class="@container/leave-module mx-auto flex w-full min-w-0 max-w-[100rem] flex-col bg-background text-foreground">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" active="adjustments" />
            <main class="min-w-0 space-y-3 px-1 py-2">
                <header>
                    <h1 class="text-2xl font-semibold tracking-tight">Pelarasan Baki</h1>
                    <p class="mt-1 text-sm text-muted-foreground">Baki berubah selepas pelarasan diluluskan oleh pegawai selain penyedia.</p>
                </header>
                <p v-if="notice" role="status" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm">{{ notice }}</p>

                <TabsRoot v-model="activeTab">
                    <TabsList aria-label="Pelarasan Baki" class="flex flex-wrap gap-1 border-b border-border">
                        <TabsTrigger value="records" :class="tabStyle">Rekod Pelarasan</TabsTrigger>
                        <TabsTrigger v-if="canPrepare" value="prepare" :class="tabStyle">Pelarasan Terpilih</TabsTrigger>
                        <TabsTrigger v-if="canPrepare" value="all" :class="tabStyle">Pelarasan Menyeluruh</TabsTrigger>
                        <TabsTrigger value="special" :class="tabStyle">Pelarasan Khas</TabsTrigger>
                    </TabsList>

                    <TabsContent value="records" :class="panel">
                        <BatchAdjustmentRecords :batches="batches" :busy="busy" @change="visitPage('batch', $event)" @decided="notice = 'Keputusan batch direkodkan.'" />
                        <h2 class="text-sm font-semibold">Rekod individu terdahulu</h2>
                        <div class="@container rounded-xl border border-border bg-card">
                            <div class="overflow-x-auto rounded-t-xl focus-visible:ring-2 focus-visible:ring-ring" tabindex="0" role="region" aria-label="Jadual rekod pelarasan">
                                <table class="w-full min-w-[560px] text-left text-sm">
                                    <thead class="bg-table-header text-xs text-table-header-foreground">
                                        <tr>
                                            <th scope="col" class="px-3 py-2">Pekerja</th>
                                            <th scope="col" class="px-3 py-2">Akaun</th>
                                            <th scope="col" class="px-3 py-2">Perubahan</th>
                                            <th scope="col" class="px-3 py-2">Status</th>
                                            <th scope="col" class="px-3 py-2 text-right">Tindakan</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-border">
                                        <template v-for="row in adjustments.data" :key="row.id">
                                            <tr class="align-middle">
                                                <th scope="row" class="px-3 py-2 text-left font-medium">
                                                    {{ row.display_name }}
                                                    <span class="block text-xs font-normal text-muted-foreground">{{ row.employee_no }}</span>
                                                </th>
                                                <td class="px-3 py-2 whitespace-nowrap">
                                                    {{ row.bucket === 'TABUNG' ? 'Tabung' : row.bucket }} · {{ row.leave_year }}
                                                    <span v-if="row.source_year" class="block text-xs text-muted-foreground">Sumber {{ row.source_year }}</span>
                                                </td>
                                                <td class="px-3 py-2 font-medium whitespace-nowrap tabular-nums">{{ Number(row.signed_units) > 0 ? '+' : '' }}{{ days(row.signed_units) }}</td>
                                                <td class="px-3 py-2"><span :class="statusStyle">{{ adjustmentStatuses[row.status] ?? row.status }}</span></td>
                                                <td class="px-3 py-2 text-right">
                                                    <button type="button" :class="smallButton" :aria-expanded="selected === row.id" :aria-controls="selected === row.id ? 'adjustment-detail-' + row.id : undefined" :disabled="decide.processing" @click="open(row.id)">
                                                        {{ selected === row.id ? 'Tutup' : row.can_decide ? 'Semak' : 'Butiran' }}
                                                    </button>
                                                </td>
                                            </tr>
                                            <tr v-if="selected === row.id" :id="'adjustment-detail-' + row.id">
                                                <td colspan="5" class="bg-muted/25 px-3 py-3">
                                                    <div class="sticky left-3 max-w-[min(36rem,calc(100cqw-1.5rem))] space-y-2 wrap-anywhere">
                                                        <p class="whitespace-pre-wrap">{{ row.reason }}</p>
                                                        <p class="text-xs text-muted-foreground">Rujukan {{ row.evidence_reference }} · Penyedia {{ row.prepared_by_name }}</p>
                                                        <p>Baki ketika disediakan {{ days(row.prepared_balance) }} · Tempahan {{ days(row.prepared_pending) }}</p>
                                                        <p v-if="row.status === 'APPROVED'">Baki sebelum {{ days(row.before_units) }} · Baki selepas {{ days(row.after_units) }}</p>
                                                        <p v-if="row.historical_eligible && row.status === 'APPROVED'">Pindah ke Tabung {{ days(row.reconciliation_transfer) }} · Luput {{ days(row.reconciliation_burn) }}</p>
                                                        <p v-if="row.decided_by_name" class="text-muted-foreground">{{ row.decided_by_name }} · {{ row.decision_reason }}</p>
                                                        <div v-if="row.promotion_url || row.promotion_decision" class="space-y-2 border-t border-border pt-3">
                                                            <Link v-if="row.promotion_url" :href="row.promotion_url" class="inline-flex min-h-9 items-center font-semibold text-primary underline underline-offset-2">Buka Pelarasan Kenaikan Pangkat</Link>
                                                            <div v-if="row.promotion_decision" class="space-y-1">
                                                                <button type="button" :class="button" disabled :aria-describedby="'promotion-decision-' + row.id">Sahkan keputusan</button>
                                                                <p :id="'promotion-decision-' + row.id" class="text-xs text-muted-foreground">Keputusan untuk top-up ini disediakan dalam kes Pelarasan Kenaikan Pangkat.</p>
                                                            </div>
                                                        </div>
                                                        <form v-if="row.can_decide" class="space-y-2.5 border-t border-border pt-3" @submit.prevent="decision(row.id)">
                                                            <label :class="field">
                                                                Keputusan
                                                                <select v-model="decide.decision" :class="[input, 'max-w-xs']">
                                                                    <option value="APPROVED">Lulus dan pos</option>
                                                                    <option value="REJECTED">Tolak</option>
                                                                </select>
                                                            </label>
                                                            <label v-if="row.historical_eligible && decide.decision === 'APPROVED'" class="flex items-start gap-2 text-sm">
                                                                <input v-model="decide.historical_verified" type="checkbox" required class="mt-1 shrink-0 accent-primary" />
                                                                <span>Saya telah menyemak bukti secara bebas. Baki ini baru layak, tanpa pertindihan, pemulihan baki luput, pembatalan atau kes kehadiran.</span>
                                                            </label>
                                                            <label :class="field">Sebab keputusan<textarea v-model="decide.reason" required rows="2" maxlength="1000" :class="[input, 'resize-y']" /></label>
                                                            <p v-for="(error, key) in decide.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
                                                            <button type="submit" :class="button" :disabled="busy">Sahkan keputusan</button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        </template>
                                        <tr v-if="!adjustments.data.length">
                                            <td colspan="5" class="px-3 py-4 text-muted-foreground">Tiada rekod pelarasan.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <CompactTablePagination :total="adjustments.total" :page="adjustments.current_page" :page-size="adjustments.per_page" :busy="busy" label="Halaman rekod pelarasan" @change="visitPage('records', $event)" />
                        </div>
                    </TabsContent>

                    <TabsContent value="special" :class="panel">
                        <div>
                            <p class="text-sm text-muted-foreground">Untuk cuti yang sudah tamat. HR menyemak bukti kehadiran dan sumber asal sebelum Pengurus Besar mengesahkan pemulangan baki.</p>
                            <Link v-if="access.can_review_partial" href="/leave/annual?view=workflow&section=approvals" class="mt-1 inline-block text-sm font-medium text-primary underline underline-offset-2">Buka senarai tindakan semakan HR</Link>
                        </div>
                        <details v-if="canPrepare" :open="Object.keys(special.errors).length > 0 || undefined" class="rounded-xl border border-border bg-card">
                            <summary class="cursor-pointer rounded-xl px-3 py-2.5 text-sm font-semibold focus-visible:ring-2 focus-visible:ring-ring">Sediakan pelarasan khas</summary>
                            <form class="space-y-3 border-t border-border p-3 sm:p-4" @submit.prevent="sendSpecial">
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <label :class="field">
                                        Permohonan asal
                                        <input v-model="special.request_key" list="special-requests" required maxlength="80" :class="input" placeholder="Masukkan rujukan permohonan cuti" />
                                        <datalist id="special-requests">
                                            <option v-for="row in specialCandidates" :key="row.request_key" :value="row.request_key">{{ row.employee_no }} · {{ row.display_name }} · {{ row.leave_year }}</option>
                                        </datalist>
                                    </label>
                                    <label :class="field">Rujukan bukti kehadiran<input v-model="special.evidence_reference" required maxlength="120" :class="input" /></label>
                                </div>
                                <label :class="field">Sebab pelarasan<textarea v-model="special.reason" required rows="2" maxlength="1000" :class="[input, 'resize-y']" /></label>
                                <p v-for="(error, key) in special.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
                                <button type="submit" :class="button" :disabled="busy">Hantar untuk semakan HR</button>
                            </form>
                        </details>

                        <div class="@container rounded-xl border border-border bg-card">
                            <div class="overflow-x-auto rounded-t-xl focus-visible:ring-2 focus-visible:ring-ring" tabindex="0" role="region" aria-label="Jadual pelarasan khas">
                                <table class="w-full min-w-[500px] text-left text-sm">
                                    <thead class="bg-table-header text-xs text-table-header-foreground">
                                        <tr>
                                            <th scope="col" class="px-3 py-2">Pekerja</th>
                                            <th scope="col" class="px-3 py-2">Permohonan asal</th>
                                            <th scope="col" class="px-3 py-2">Status</th>
                                            <th scope="col" class="px-3 py-2 text-right">Tindakan</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-border">
                                        <template v-for="row in specialCases.data" :key="row.id">
                                            <tr class="align-middle">
                                                <th scope="row" class="px-3 py-2 text-left font-medium">
                                                    {{ row.display_name }}
                                                    <span class="block text-xs font-normal text-muted-foreground">{{ row.employee_no }}</span>
                                                </th>
                                                <td class="px-3 py-2 text-xs text-muted-foreground">
                                                    <span class="block max-w-44 truncate" :title="row.request_key">{{ row.request_key }}</span>
                                                </td>
                                                <td class="px-3 py-2"><span :class="statusStyle">{{ specialStatuses[row.status] ?? row.status }}</span></td>
                                                <td class="px-3 py-2 text-right">
                                                    <button type="button" :class="smallButton" :aria-expanded="selectedSpecial === row.id" :aria-controls="selectedSpecial === row.id ? 'special-detail-' + row.id : undefined" @click="selectedSpecial = selectedSpecial === row.id ? null : row.id">
                                                        {{ selectedSpecial === row.id ? 'Tutup' : 'Butiran' }}
                                                    </button>
                                                </td>
                                            </tr>
                                            <tr v-if="selectedSpecial === row.id" :id="'special-detail-' + row.id">
                                                <td colspan="4" class="bg-muted/25 px-3 py-3">
                                                    <div class="sticky left-3 max-w-[min(36rem,calc(100cqw-1.5rem))] space-y-2 wrap-anywhere">
                                                        <p class="break-all text-xs text-muted-foreground">Permohonan {{ row.request_key }}</p>
                                                        <p class="whitespace-pre-wrap">{{ row.request_reason }}</p>
                                                        <p class="text-xs text-muted-foreground">Bukti kehadiran {{ row.evidence_reference }}</p>
                                                        <p v-if="row.actual_return_date">Tarikh kembali {{ row.actual_return_date }} {{ row.actual_return_session }} · {{ days(row.unused_half_day_units) }} tidak digunakan</p>
                                                        <p v-if="row.reconciliation_transfer !== null">Pindah ke Tabung {{ days(row.reconciliation_transfer) }} · Luput {{ days(row.reconciliation_burn) }}</p>
                                                    </div>
                                                </td>
                                            </tr>
                                        </template>
                                        <tr v-if="!specialCases.data.length">
                                            <td colspan="4" class="px-3 py-4 text-muted-foreground">Tiada rekod pelarasan khas.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <nav aria-label="Halaman pelarasan khas" class="flex flex-wrap items-center justify-between gap-2 border-t border-border px-3 py-2">
                                <p aria-live="polite" class="text-xs text-muted-foreground">Halaman {{ specialCases.current_page }} · {{ specialCases.data.length }} rekod</p>
                                <div class="flex gap-1">
                                    <button type="button" :class="smallButton" :disabled="busy || !specialCases.prev_page_url" @click="visitPage('special', specialCases.current_page - 1)">Sebelum</button>
                                    <button type="button" :class="smallButton" :disabled="busy || !specialCases.next_page_url" @click="visitPage('special', specialCases.current_page + 1)">Seterusnya</button>
                                </div>
                            </nav>
                        </div>
                    </TabsContent>

                    <TabsContent v-if="canPrepare" value="all" :class="panel" force-mount v-show="activeTab === 'all'">
                        <BatchAdjustmentForm mode="ALL" :year="year" :employees="employees" @submitted="activeTab = 'records'; notice = 'Batch disediakan. Baki belum berubah.'" />
                    </TabsContent>
                    <TabsContent v-if="canPrepare" value="prepare" :class="panel" force-mount v-show="activeTab === 'prepare'">
                        <BatchAdjustmentForm mode="SELECTED" :year="year" :employees="employees" @submitted="activeTab = 'records'; notice = 'Batch disediakan. Baki belum berubah.'" />
                        <details :open="Object.keys(prepare.errors).length > 0 || undefined" class="rounded-xl border border-border bg-card">
                            <summary class="cursor-pointer px-3 py-2.5 text-sm font-semibold">Pelarasan tahun tertutup (seorang pekerja)</summary>
                        <form class="space-y-3 rounded-xl border border-border bg-card p-3 sm:p-4" @submit.prevent="send">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label :class="field">
                                    Pekerja
                                    <select v-model="prepare.employee" required :class="input">
                                        <option value="">Pilih pekerja</option>
                                        <option v-for="item in employees" :key="item.id" :value="String(item.id)">{{ item.employee_no }} · {{ item.display_name }}</option>
                                    </select>
                                </label>
                                <label :class="field">
                                    Akaun
                                    <select v-model="prepare.bucket" :class="input">
                                        <option value="AL">Cuti Tahunan</option>
                                        <!-- Historical manual correction remains AL-only. -->
                                    </select>
                                </label>
                                <label :class="field">Perubahan (unit separuh hari, +/−)<input v-model="prepare.units" type="number" min="-100000" max="100000" required :class="input" /></label>
                                <label :class="field">Tahun akaun AL<input v-model.number="prepare.leave_year" type="number" min="1900" :max="year - 1" required :class="input" /></label>
                                <label v-if="prepare.bucket === 'TABUNG'" :class="field">Tahun sumber<input v-model.number="prepare.source_year" type="number" min="1900" :max="year" required :class="input" /></label>
                                <label :class="field">Rujukan bukti<input v-model="prepare.evidence_reference" required maxlength="120" :class="input" /></label>
                            </div>
                            <div v-if="prepare.leave_year < year" class="space-y-2 rounded-md border border-border bg-muted/30 p-3 text-sm">
                                <p>Untuk tahun tertutup, hanya tambahan AL yang baru layak dibenarkan. Baki dipindahkan mengikut kapasiti Tabung semasa dan lebihan luput.</p>
                                <Link v-if="access.can_view_reports" :href="'/leave/annual/reports?year=' + prepare.leave_year + '&deficits_only=1'" class="inline-block font-medium text-primary underline underline-offset-2">Lihat laporan defisit bagi tahun {{ prepare.leave_year }}</Link>
                                <label class="flex items-start gap-2">
                                    <input v-model="prepare.historical_eligible" type="checkbox" required class="mt-1 shrink-0 accent-primary" />
                                    <span>Saya mengesahkan kelayakan ini belum pernah dipindahkan atau dilupuskan. Pembatalan cuti dan semakan kehadiran menggunakan proses berasingan.</span>
                                </label>
                            </div>
                            <label :class="field">Sebab pelarasan<textarea v-model="prepare.reason" required rows="2" maxlength="1000" :class="[input, 'resize-y']" /></label>
                            <p v-for="(error, key) in prepare.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
                            <button type="submit" :class="button" :disabled="busy">Hantar untuk semakan</button>
                        </form>
                        </details>
                    </TabsContent>
                </TabsRoot>
            </main>
        </div>
    </div>
</template>
