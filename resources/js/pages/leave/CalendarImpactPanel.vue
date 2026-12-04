<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';

type Impact = {
    key: string; status: string; type: string; start: string; end: string;
    recorded_units: number; new_holiday_units: number; removed_dates: string[]; action: string;
    range_known: boolean; session_mode: string | null; proposed_units: number | null;
    review_case?: { kind:string; reason:string } | null;
    commitment_reduction?: {year:number;before:number;after:number;units:number}|null;
    approved_refund?: {annual_units:number;tabung_units:number;burn_units:number;effective_before:number;effective_after:number}|null;
    pending_el_confirmation_required?: boolean; pending_el_review?: boolean; attendance_review_required?: boolean; existing_attendance_review?: boolean;
    cross_year?: boolean; affected_recorded_hold_units?: number|null;
    approved_source_evidence: {date:string;session:string;bucket:string|null;source_year:number|null;leave_year:number|null;started_or_elapsed:boolean;state:string}[] | null;
};
type ElRequirement = {key:string;request_key:string;request_id:number;date:string;session:string;finding:string};
type ElFinding = {key:string;finding:string;evidence_reference:string};
type Preview = { baseline: { id: number; label: string; linked: boolean } | null; added: string[]; removed: string[];
    rows: Impact[]; total: number; page: number; guard_count: number; reason: string | null;
    activation_reason: string | null; preview_token: string | null; pending_reconciliation_count?: number; zero_cancel_count?: number; pending_primary_year_changes?: number; commitment_reduction_count?:number; commitment_reduction_units?:number; commitment_reductions?:{key:string;year:number;before:number;after:number;units:number}[]; pending_el_requirements?: ElRequirement[]; deadline_reconciliation_count?: number; deadline_changes?: {key:string;before:string;after:string;reminder_before:string|null;reminder_after:string|null}[]; approved_refund_count?:number;approved_refund_units?:number;approved_burn_units?:number; review_count?:number; draft_recalculation_count?:number };
const props = defineProps<{ versionId: number }>();
const data = ref<Preview | null>(null);
const busy = ref(false);
const error = ref('');
const page = ref(1);
const deadlinePage = ref(1);
const commitmentPage = ref(1);
const commitmentRows = computed(() => (data.value?.commitment_reductions??[]).slice((commitmentPage.value-1)*10,commitmentPage.value*10));
const deadlineRows = computed(() => (data.value?.deadline_changes ?? []).slice((deadlinePage.value - 1) * 10, deadlinePage.value * 10));
let controller: AbortController | undefined;
const activation = useForm({ preview_token: '', reference: '', acknowledge: false, el_findings: [] as ElFinding[] });
const elPage = ref(1);
const elRows = computed(() => (data.value?.pending_el_requirements??[]).slice((elPage.value-1)*10,elPage.value*10));
const elReady = computed(() => (data.value?.pending_el_requirements??[]).every(row=>{
    const f=activation.el_findings.find(item=>item.key===row.key);
    return f?.finding===row.finding && !!f.evidence_reference.trim();
}));
let lastToken:string|null=null;
function elInput(key:string) { return activation.el_findings.find(item=>item.key===key)!; }
function activate() {
    if (!data.value?.preview_token || data.value.activation_reason || !activation.acknowledge || !activation.reference.trim() || !elReady.value || activation.processing) return;
    activation.preview_token = data.value.preview_token;
    activation.post(`/leave/calendar-drafts/${props.versionId}/activate-amendment`, {
        preserveScroll: true, errorBag: 'calendar-activation',
        onSuccess: () => { activation.reset(); void load(); },
        onError: () => { activation.acknowledge = false; },
    });
}
const actionLabels: Record<string, string> = {
    approved_refund: 'Refund sumber asal selepas pengesahan HR',
    reduce_commitment: 'Kurangkan komitmen belum diposting',
    history: 'Kekalkan sejarah', defer: 'Tunggu pembatalan', hr_review: 'Semakan HR',
    recalculate_draft: 'Kira semula semasa pindaan', recalculate_pending: 'Kira semula tempahan & hierarki',
};
const statusLabels: Record<string, string> = {
    DRAFT: 'Draf / pembetulan', APPROVED: 'Diluluskan', REJECTED: 'Ditolak', CANCELLED: 'Dibatalkan',
    WAITING_CANCELLATION: 'Menunggu pembatalan', WAITING_UNIT_MANAGER_SUPPORT: 'Menunggu sokongan PU',
    WAITING_GENERAL_MANAGER_SUPPORT: 'Menunggu sokongan PB', WAITING_GENERAL_MANAGER_FINAL: 'Menunggu kelulusan PB',
    WAITING_SECRETARY_FINAL: 'Menunggu kelulusan Setiausaha ALK',
};
async function load(next = 1) {
    controller?.abort();
    const current = new AbortController();
    controller = current;
    busy.value = true;
    error.value = '';
    data.value = null;
    deadlinePage.value = 1;
    commitmentPage.value = 1;
    activation.acknowledge = false;
    try {
        const response = await fetch(`/leave/calendar-drafts/${props.versionId}/impact?page=${next}`, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: current.signal,
        });
        if (!response.ok) throw new Error('Preview unavailable');
        const result: Preview = await response.json();
        if (!current.signal.aborted) {
            if(lastToken!==result.preview_token){
                activation.el_findings=(result.pending_el_requirements??[]).map(row=>({key:row.key,finding:'',evidence_reference:''}));
                elPage.value=1;
            }
            lastToken=result.preview_token;
            data.value = result; page.value = result.page;
        }
    } catch {
        if (!current.signal.aborted) error.value = 'Preview gagal dimuatkan. Muat semula atau semak akses anda.';
    } finally {
        if (!current.signal.aborted) busy.value = false;
    }
}
onMounted(() => load());
onUnmounted(() => controller?.abort());
</script>

<template>
    <section class="space-y-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div><h3 class="font-semibold">Semakan impak pindaan kalendar</h3><p class="text-xs text-muted-foreground">Bandingkan draf dengan versi disahkan sebelum sebarang rekonsiliasi.</p></div>
            <button type="button" :disabled="busy" class="rounded-lg border border-input px-3 py-2 text-xs font-medium hover:bg-muted disabled:opacity-50" @click="load()"> {{ busy ? 'Menyemak…' : 'Muat semula' }} </button>
        </div>
        <p v-if="busy" role="status" class="text-sm text-muted-foreground">Memuatkan preview…</p>
        <p v-else-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
        <p v-else-if="data?.reason" class="rounded-lg border border-border p-3 text-sm text-muted-foreground">{{ data.reason }}</p>
        <template v-else-if="data">
            <p class="text-sm">Versi asal: <strong>{{ data.baseline?.label }}</strong> <span class="text-xs text-muted-foreground">{{ data.baseline?.linked ? '· Pautan pindaan direkodkan' : '· Padanan tempoh sahaja (rekod lama)' }}</span></p>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <div v-for="item in [{label:'Cuti ditambah',value:data.added.length},{label:'Cuti dibuang',value:data.removed.length},{label:'Calon semakan',value:data.total},{label:'Rekod pada tarikh pindaan',value:data.guard_count}]" :key="item.label" class="rounded-lg border border-border p-3">
                    <p class="text-xs text-muted-foreground">{{ item.label }}</p><p class="text-xl font-semibold tabular-nums">{{ item.value }}</p>
                </div>
            </div>
            <div class="grid gap-2 sm:grid-cols-2">
                <div class="rounded-lg border border-border p-3 text-sm"><h4 class="font-medium">Tarikh cuti ditambah</h4><p class="mt-1 break-words text-xs text-muted-foreground">{{ data.added.join(', ') || 'Tiada' }}</p></div>
                <div class="rounded-lg border border-border p-3 text-sm"><h4 class="font-medium">Tarikh cuti dibuang</h4><p class="mt-1 break-words text-xs text-muted-foreground">{{ data.removed.join(', ') || 'Tiada' }}</p></div>
            </div>
            <div class="overflow-hidden rounded-lg border border-border">
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Calon permohonan terjejas">
                    <table class="w-full min-w-[52rem] text-left text-sm">
                        <thead class="bg-secondary text-secondary-foreground"><tr>
                            <th scope="col" class="px-3 py-2">Permohonan</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Julat direkod</th><th scope="col" class="px-3 py-2">Hari direkod / cadangan</th><th scope="col" class="px-3 py-2">Hari jatuh cuti baharu</th><th scope="col" class="px-3 py-2">Tarikh cuti dibuang</th><th scope="col" class="px-3 py-2">Tindakan diperlukan</th>
                        </tr></thead>
                        <tbody class="divide-y divide-border">
                            <tr v-for="row in data.rows" :key="row.key">
                                <th scope="row" class="px-3 py-2 font-medium">{{ row.key }}<span class="block text-xs text-muted-foreground">{{ row.type }}</span></th>
                                <td class="px-3 py-2">{{ statusLabels[row.status] ?? row.status }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ row.start }}<span class="block text-xs text-muted-foreground">{{ row.end }}</span><span class="block text-xs text-muted-foreground">{{ row.range_known ? 'Julat asal · ' + row.session_mode : 'Julat sesi sahaja · rekod lama' }}</span></td>
                                <td class="px-3 py-2 tabular-nums">{{ row.recorded_units / 2 }} → {{ row.proposed_units === null ? 'Semak' : row.proposed_units / 2 }}</td><td class="px-3 py-2 tabular-nums">{{ row.new_holiday_units / 2 }}</td>
                                <td class="px-3 py-2 text-xs">{{ row.removed_dates.join(', ') || '—' }}</td>
                                <td class="px-3 py-2">
                                    {{ actionLabels[row.action] ?? 'Semakan HR' }}
                                    <p v-if="row.pending_el_review" class="mt-1 text-xs text-muted-foreground">EL pending: semak ketidakhadiran sebenar dan dokumen melalui workflow EL. Tempahan pada sesi terjejas: {{ (row.affected_recorded_hold_units ?? 0)/2 }} hari. {{row.pending_el_confirmation_required?'Lengkapkan pengesahan sesi EL sebelum pengaktifan.':(data.activation_reason?'Semak sebab sekatan pengaktifan.':'Tiada penggantian sesi EL diperlukan jika sesi asal tidak berubah.')}}</p>
                                    <p v-else-if="row.attendance_review_required" class="mt-1 text-xs text-muted-foreground">Semakan penggunaan sebenar diperlukan; jumlah cadangan tidak boleh dianggap sebagai refund. {{ row.existing_attendance_review ? 'Rekod semakan kehadiran sedia ada turut perlu diperiksa.' : '' }}</p>
                                    <p v-if="row.cross_year" class="mt-1 text-xs text-muted-foreground">Merentas tahun: sahkan akaun mengikut tahun sesi dan sumber asal sebelum pelarasan.</p>
                                    <p v-if="row.review_case" class="mt-1 text-xs text-muted-foreground">{{ row.review_case.reason }}</p>
                                    <p v-if="row.commitment_reduction" class="mt-1 text-xs text-muted-foreground">AL {{row.commitment_reduction.year}}: {{row.commitment_reduction.before/2}} → {{row.commitment_reduction.after/2}} hari komitmen. Tiada refund ledger.</p>
                                    <p v-if="row.approved_refund" class="mt-1 text-xs text-muted-foreground">AL {{ row.approved_refund.annual_units/2 }} hari · Tabung {{ row.approved_refund.tabung_units/2 }} hari · Lebihan lupus {{ row.approved_refund.burn_units/2 }} hari</p>
                                    <details v-if="row.approved_source_evidence?.length" class="mt-2 text-xs">
                                        <summary class="cursor-pointer font-medium text-primary">Sesi dan sumber asal terjejas</summary>
                                        <ul class="mt-1 space-y-1 text-muted-foreground">
                                            <li v-for="slot in row.approved_source_evidence" :key="slot.date+slot.session">
                                                {{ slot.date }} {{ slot.session }} · Tahun cuti {{ slot.leave_year ?? '—' }} · {{ slot.bucket ?? 'Sumber tidak lengkap' }} {{ slot.source_year ?? '' }} · {{ slot.state==='RELEASED'?'Sudah dilepaskan':slot.state==='ACTIVE_HOLD'?'Tempahan aktif':slot.state==='REVIEW_REQUIRED'?'Debit asal / semakan diperlukan':'Tidak dapat disahkan' }}<span v-if="slot.started_or_elapsed"> · Tarikh semasa / berlalu</span>
                                            </li>
                                        </ul>
                                        <p class="mt-1 text-muted-foreground">Bukti tempahan atau sumber asal sahaja, bukan bukti penggunaan sebenar. Tiada perubahan baki melalui preview.</p>
                                    </details>
                                </td>
                            </tr>
                            <tr v-if="!data.rows.length"><td colspan="7" class="px-3 py-4 text-muted-foreground">Tiada calon dalam julat sesi yang direkodkan. Ini bukan pengesahan bahawa tiada impak.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination label="Halaman calon semakan" :total="data.total" :page="page" :page-size="10" :busy="busy" @change="load" />
            </div>
            <p class="text-xs text-muted-foreground">Preview menggunakan julat asal jika tersedia, atau julat sesi untuk rekod lama. Ini bukan jumlah refund. Rekod lama tanpa julat asal, pembatalan separa, penggunaan sebenar dan sumber baki perlu disahkan sebelum pengiraan muktamad. Guard menyemak sejarah pada tarikh yang berubah; jumlahnya boleh berbeza daripada calon semakan. Rekod di luar tarikh pindaan tidak menghalang pengaktifan jika julat asal dapat disahkan.</p>
            <details v-if="data.commitment_reductions?.length" open class="rounded-lg border border-border p-3 space-y-2">
                <summary class="cursor-pointer text-sm font-medium">Pengurangan komitmen belum diposting ({{data.commitment_reduction_count}})</summary>
                <p class="text-xs text-muted-foreground">Tiada refund ledger. Hanya komitmen efektif akan didebit selepas kredit tahunan.</p>
                <div class="overflow-x-auto"><table class="w-full min-w-[32rem] text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Permohonan</th><th class="p-2">Tahun</th><th class="p-2">Komitmen sebelum</th><th class="p-2">Dilepaskan</th><th class="p-2">Komitmen efektif</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in commitmentRows" :key="row.key"><td class="p-2 break-all">{{row.key}}</td><td class="p-2">{{row.year}}</td><td class="p-2">{{row.before/2}} hari</td><td class="p-2">{{row.units/2}} hari</td><td class="p-2">{{row.after/2}} hari</td></tr></tbody></table></div>
                <CompactTablePagination label="Halaman komitmen" :total="data.commitment_reductions.length" :page="commitmentPage" :page-size="10" :busy="busy" @change="commitmentPage=$event"/>
            </details>
            <details v-if="data.deadline_changes?.length" class="rounded-lg border border-border p-3">
                <summary class="cursor-pointer text-sm font-medium">Deadline pembetulan terjejas ({{ data.deadline_reconciliation_count }})</summary>
                <p class="mt-2 text-xs text-muted-foreground">Deadline dikira semula mengikut kalendar baharu tanpa memendekkan tempoh yang telah diberikan.</p>
                <div class="mt-2 overflow-x-auto"><table class="w-full min-w-[32rem] text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Permohonan</th><th class="p-2">Deadline asal (MYT)</th><th class="p-2">Deadline baharu (MYT)</th><th class="p-2">Peringatan baharu</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="change in deadlineRows" :key="change.key"><td class="p-2">{{ change.key }}</td><td class="p-2">{{ change.before }}</td><td class="p-2">{{ change.after }}</td><td class="p-2">{{ change.reminder_after ?? '—' }}</td></tr></tbody></table></div>
                <CompactTablePagination label="Halaman deadline" :total="data.deadline_changes?.length ?? 0" :page="deadlinePage" :page-size="10" :busy="busy" @change="deadlinePage=$event" />
            </details>
            <form class="space-y-3 rounded-lg border border-border p-3" @submit.prevent="activate">
                <h4 class="font-semibold">Pengaktifan pindaan</h4>
                <div v-if="data.pending_el_requirements?.length" class="space-y-2 rounded-lg border border-border p-3">
                    <h5 class="font-medium">Pengesahan HR untuk EL pending</h5>
                    <p class="text-xs text-muted-foreground">Sahkan setiap perubahan sesi selepas menyemak bukti kehadiran sebenar. Sesi yang dibuang mesti tidak digunakan; sesi ditambah mesti mempunyai ketidakhadiran yang disahkan. Jika tidak dapat disahkan, jangan aktifkan pindaan.</p>
                    <div class="overflow-x-auto"><table class="w-full min-w-[42rem] text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Permohonan</th><th class="p-2">Sesi</th><th class="p-2">Dapatan HR</th><th class="p-2">Rujukan bukti</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="row in elRows" :key="row.key"><td class="p-2 break-all">{{row.request_key}}</td><td class="p-2">{{row.date}} {{row.session}}</td><td class="p-2"><select v-if="elInput(row.key)" v-model="elInput(row.key).finding" :disabled="activation.processing" :aria-label="'Dapatan '+row.date+' '+row.session" class="min-h-9 rounded border border-input bg-background px-2"><option value="">Pilih dapatan</option><option :value="row.finding">{{row.finding==='NOT_USED'?'Tidak digunakan':'Ketidakhadiran disahkan'}}</option></select></td><td class="p-2"><input v-if="elInput(row.key)" v-model="elInput(row.key).evidence_reference" :disabled="activation.processing" maxlength="120" :aria-label="'Bukti '+row.date+' '+row.session" class="min-h-9 w-full rounded border border-input bg-background px-2"/></td></tr></tbody></table></div>
                    <CompactTablePagination label="Halaman pengesahan EL" :total="data.pending_el_requirements.length" :page="elPage" :page-size="10" :busy="activation.processing" @change="elPage=$event"/>
                    <p v-if="!elReady" class="text-xs text-muted-foreground">Lengkapkan semua dapatan dan rujukan bukti sebelum mengaktifkan.</p>
                </div>
                <p class="text-xs text-muted-foreground">Pengaktifan mengira semula AL pending yang disokong dan memulangkan sumber asal bagi pengurangan AL diluluskan yang disahkan. Status kelulusan dan sejarah dikekalkan.</p>
                <p v-if="data.activation_reason" class="text-sm text-muted-foreground" role="status">{{ data.activation_reason }}</p>
                <label class="grid gap-1 text-sm">Rujukan pengesahan HR
                    <input v-model="activation.reference" maxlength="100" :disabled="!!data.activation_reason || activation.processing" class="min-h-10 rounded-lg border border-input bg-background px-3" />
                </label>
                <label class="flex items-start gap-2 text-sm"><input v-model="activation.acknowledge" type="checkbox" :disabled="!!data.activation_reason || activation.processing" class="mt-1" /> Saya mengesahkan draf, rujukan, semua impak cuti dan refund sumber asal termasuk lebihan Tabung yang perlu lupus.</label>
                <p v-for="message in activation.errors" :key="message" class="text-sm text-destructive" role="alert">{{ message }}</p>
                <button type="submit" :disabled="!!data.activation_reason || !data.preview_token || !activation.reference.trim() || !activation.acknowledge || !elReady || activation.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50">{{ activation.processing ? 'Mengaktifkan…' : 'Aktifkan pindaan' }}</button>
                <p v-if="!data.activation_reason && (!activation.reference.trim() || !activation.acknowledge)" class="text-xs text-muted-foreground">Isi rujukan dan tandakan pengesahan dahulu.</p>
                <p class="text-xs text-muted-foreground">{{ data.pending_reconciliation_count ?? 0 }} permohonan pending akan dikira semula bersama pengaktifan ({{ data.zero_cancel_count ?? 0 }} akan dibatalkan oleh Sistem kerana sifar hari; {{ data.pending_primary_year_changes ?? 0 }} bertukar tahun akaun utama). Jika sesi berubah, laluan kelulusan dikira semula dari peringkat pertama yang diperlukan; keputusan sokongan terdahulu kekal dalam sejarah. {{ data.approved_refund_count ?? 0 }} permohonan diluluskan: refund {{ (data.approved_refund_units??0)/2 }} hari, lebihan Tabung lupus {{ (data.approved_burn_units??0)/2 }} hari. {{ data.commitment_reduction_count ?? 0 }} komitmen dikurangkan ({{ (data.commitment_reduction_units??0)/2 }} hari, tanpa refund ledger). {{ data.review_count ?? 0 }} kes semakan HR akan direkodkan tanpa transaksi baki automatik. {{ data.draft_recalculation_count ?? 0 }} draf akan menggunakan kalendar baharu semasa dihantar semula. {{ data.deadline_reconciliation_count ?? 0 }} deadline pembetulan akan dikira semula tanpa dipendekkan. Lihat tab Kes rekonsiliasi selepas pengaktifan.</p>
            </form>
        </template>
    </section>
</template>
