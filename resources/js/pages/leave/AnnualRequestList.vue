<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import TeamOverlapPanel from './TeamOverlapPanel.vue';

type Entry = {
    id: number;
    request_key: string;
    leave_type: 'AL' | 'EL';
    status: string;
    display_name: string;
    requested_units: number;
    calendar_zero_cancelled?: boolean;
    calendar_refunded_units?:number;
    calendar_commitment_reduced_units?:number;
    calendar_burned_units?:number;
    reason: string | null;
    starts_on: string;
    ends_on: string;
    session_mode: 'FULL' | 'AM' | 'PM' | 'UNSUPPORTED';
    decision_disabled_reason?: string | null;
    el_rejection_disabled_reason?: string | null;
    can_view_team_overlap?: boolean;
    can_view_el_evidence?: boolean;
    is_final?: boolean;
    can_withdraw?: boolean;
    can_resubmit?: boolean;
    correction_deadline?: { returned_at?: string; working_days?: number; proposed_due_at?: string | null; proposed_reminder_on?: string | null; correction_reason?: string | null; review_reason?: string | null; may_have_started?: boolean; enforced?: boolean; expired?: boolean; closed_at?: string|null; review_opened_at?: string|null; amendment_count?: number; original_due_at?: string|null; last_amendment_at?: string|null } | null;
    can_return_for_correction?: boolean;
    can_request_cancellation?: boolean;
    can_request_partial?: boolean;
    partial_status?: string | null;
    cancellation_reason?: string;
    actions: { action_code: string; created_at: string }[];
};
export type RequestPage = {
    data: Entry[];
    next_page_url: string | null;
    prev_page_url: string | null;
};
const props = defineProps<{
    page: RequestPage;
    approvals: boolean;
    cancellations?: boolean;
}>();

const selected = ref<number>();
const message = ref('');
const form = useForm({ decision: '', reason: '', key: '' });
const correction = useForm({ start: '', end: '', session: 'FULL', reason: '', key: '' });
const labels: Record<string, string> = {
    DRAFT: 'Perlu Pembetulan',
    WAITING_UNIT_MANAGER_SUPPORT: 'Menunggu sokongan Pengurus Unit',
    WAITING_GENERAL_MANAGER_SUPPORT: 'Menunggu sokongan Pengurus Besar',
    WAITING_GENERAL_MANAGER_FINAL: 'Menunggu kelulusan Pengurus Besar',
    WAITING_SECRETARY_FINAL: 'Menunggu kelulusan Setiausaha ALK',
    APPROVED: 'Diluluskan',
    REQUESTED: 'Menunggu pengesahan HR',
    HR_VERIFIED: 'Menunggu keputusan Pengurus Besar',
    CONFIRMED: 'Disahkan',
    WAITING_CANCELLATION: 'Menunggu pembatalan',
    CANCELLED: 'Dibatalkan',
    CANCELLATION_REQUESTED: 'Pembatalan dimohon',
    CANCELLATION_CONFIRMED: 'Pembatalan disahkan',
    CANCELLATION_REJECTED: 'Pembatalan ditolak',
    REJECTED: 'Ditolak',
    SUPPORT: 'Disokong',
    NOT_SUPPORT: 'Tidak disokong',
    APPROVE: 'Lulus',
    REJECT: 'Tolak',
    RETURN_FOR_CORRECTION: 'Dipulangkan untuk pembetulan',
};

function open(row: Entry) {
    selected.value = selected.value === row.id ? undefined : row.id;
    form.reset();
    form.clearErrors();
    correction.reset();
    correction.clearErrors();
    correction.start = row.starts_on;
    correction.end = row.ends_on;
    correction.session = row.session_mode === 'UNSUPPORTED' ? 'FULL' : row.session_mode;
}

function submit(
    id: number,
    action: 'decision' | 'withdraw' | 'partial' | 'cancellation' | 'cancellation/decision',
) {
    const row=props.page.data.find((entry)=>entry.id===id);
    if (action === 'decision' && (row?.decision_disabled_reason || (form.decision==='REJECT'&&row?.el_rejection_disabled_reason))) return;
    form.key ||= crypto.randomUUID();
    message.value = '';
    form.post(`/leave/annual/requests/${id}/${action}`, {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = undefined;
            form.reset();
            message.value = 'Tindakan direkodkan.';
        },
    });
}

function resubmit(id: number) {
    const deadline = props.page.data.find(row => row.id === id)?.correction_deadline;
    if (deadline?.expired || deadline?.review_opened_at) return;
    correction.key ||= crypto.randomUUID();
    correction.post(`/leave/annual/requests/${id}/resubmit`, {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = undefined;
            correction.reset();
            message.value = 'Permohonan yang dibetulkan dihantar semula.';
        },
    });
}
</script>

<template>
    <p v-if="message" role="status" class="text-sm">{{ message }}</p>
    <section
        class="divide-y divide-border overflow-hidden rounded-2xl border border-border bg-card shadow-sm"
    >
        <p v-if="!page.data.length" class="p-5 text-sm text-muted-foreground">
            {{
                approvals
                    ? 'Tiada permohonan menunggu tindakan anda.'
                    : 'Tiada permohonan cuti dalam rekod anda.'
            }}
        </p>
        <article v-for="row in page.data" :key="row.id">
            <button
                type="button"
                class="flex w-full flex-wrap items-center justify-between gap-3 p-5 text-left text-sm hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                :aria-expanded="selected === row.id"
                :disabled="form.processing"
                @click="open(row)"
            >
                <span>
                    <strong>{{
                        approvals
                            ? row.display_name
                            : row.leave_type === 'EL'
                              ? 'Emergency Leave'
                              : 'Cuti Tahunan'
                    }}</strong>
                    <span class="block text-muted-foreground"
                        >{{ row.leave_type }} · {{ row.starts_on }} –
                        {{ row.ends_on }} ·
                        {{ row.calendar_zero_cancelled ? 0 : (row.requested_units-(row.calendar_refunded_units??0)-(row.calendar_commitment_reduced_units??0)) / 2 }} hari<span v-if="row.calendar_refunded_units || row.calendar_commitment_reduced_units"> · Selepas pindaan kalendar</span></span
                    >
                </span>
                <span class="rounded-full bg-muted px-3 py-1 text-xs">{{
                    row.calendar_zero_cancelled ? 'Dibatalkan oleh Sistem' : (labels[row.status] ?? row.status)
                }}</span>
            </button>
            <div v-if="selected === row.id" class="space-y-3 px-5 pb-5 text-sm">
                <p class="break-all text-muted-foreground">
                    {{ row.request_key }}
                </p>
                <Link v-if="row.can_view_el_evidence" :href="'/leave/annual/requests/'+row.id+'/el-evidence'" class="inline-flex rounded-lg border border-input px-3 py-2 font-medium text-primary">Semak alasan &amp; dokumen EL</Link>
                <p v-if="row.reason" class="whitespace-pre-wrap">
                    {{ row.reason }}
                </p>
                <section v-if="row.correction_deadline" class="space-y-3 rounded-lg border border-border bg-card p-4" aria-label="Tempoh pembetulan">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold">{{ row.correction_deadline.closed_at ? "Dibatalkan oleh Sistem" : "Draf · Perlu Pembetulan" }}</h3>
                        <span class="rounded-md bg-muted px-2 py-1 text-xs font-medium">{{ row.correction_deadline.enforced ? "Polisi aktif" : "Tarikh akhir cadangan" }}</span>
                    </div>
                    <div v-if="row.correction_deadline.correction_reason">
                        <p class="text-xs text-muted-foreground">Alasan pegawai</p>
                        <p class="whitespace-pre-wrap">{{ row.correction_deadline.correction_reason }}</p>
                    </div>
                    <dl v-if="row.correction_deadline.returned_at" class="grid gap-3 sm:grid-cols-2">
                        <div><dt class="text-xs text-muted-foreground">Tarikh dipulangkan (MYT)</dt><dd class="font-medium">{{ row.correction_deadline.returned_at }}</dd></div>
                        <div><dt class="text-xs text-muted-foreground">Tempoh pembetulan</dt><dd class="font-medium">{{ row.correction_deadline.working_days }} hari bekerja</dd></div>
                        <div><dt class="text-xs text-muted-foreground">{{ row.correction_deadline.enforced ? "Tarikh akhir (MYT)" : "Tarikh akhir cadangan (MYT)" }}</dt><dd class="font-medium">{{ row.correction_deadline.proposed_due_at ?? 'Semakan HR diperlukan' }}</dd></div>
                        <div><dt class="text-xs text-muted-foreground">Tarikh peringatan</dt><dd class="font-medium">{{ row.correction_deadline.proposed_reminder_on ?? 'Belum tersedia' }}</dd></div>
                    </dl>
                    <p v-if="row.correction_deadline.amendment_count" class="rounded-lg border border-border p-3 text-xs">Deadline asal: {{ row.correction_deadline.original_due_at }} MYT. Dikemas kini {{ row.correction_deadline.amendment_count }} kali selepas pindaan kalendar; deadline tidak dipendekkan. Pindaan terakhir: {{ row.correction_deadline.last_amendment_at }}.</p>
                    <p v-if="row.correction_deadline.review_opened_at && !row.correction_deadline.closed_at" class="text-sm font-medium">Semakan HR masih terbuka. Penghantaran semula tidak dibenarkan walaupun deadline telah dilanjutkan.</p>
                    <p v-if="row.correction_deadline.review_reason" class="text-xs text-muted-foreground">{{ row.correction_deadline.review_reason }}</p>
                    <p v-if="row.correction_deadline.may_have_started" class="text-sm font-medium">Tarikh asal cuti telah bermula atau tidak dapat dipastikan. HR perlu menyemak penggunaan sebenar; tiada penutupan automatik.</p>
                    <p class="text-xs text-muted-foreground">Tempahan versi asal telah dilepaskan. Penghantaran semula menggunakan validasi, tempahan dan laluan kelulusan baharu. {{ row.correction_deadline.enforced ? "Tempoh ini tertakluk kepada polisi aktif." : "Tarikh cadangan tidak menyekat penghantaran semula." }}</p>
                    <p v-if="row.correction_deadline.closed_at" class="text-sm font-medium">Penutupan Automatik: Tempoh Pembetulan Tamat. Ini bukan penolakan pelulus.</p>
                    <p v-else-if="row.correction_deadline.expired" class="text-sm font-medium">Tempoh tamat. {{ row.correction_deadline.review_opened_at ? "Menunggu semakan HR." : "Menunggu pemprosesan Sistem atau HR." }}</p>
                </section>
                <p v-if="row.cancellation_reason" class="whitespace-pre-wrap">
                    Alasan pembatalan: {{ row.cancellation_reason }}
                </p>
                <ul
                    v-if="row.actions.length"
                    class="space-y-1 text-muted-foreground"
                    aria-label="Sejarah keputusan"
                >
                    <li v-for="(action, index) in row.actions" :key="index">
                        {{ labels[action.action_code] ?? action.action_code }} ·
                        {{ action.created_at }}
                    </li>
                </ul>
                <p v-if="row.calendar_zero_cancelled" class="rounded-lg border border-border p-3 text-sm">Dibatalkan oleh Sistem: pindaan kalendar menjadikan permohonan asal {{ row.requested_units/2 }} hari kepada sifar hari. Tempahan dilepaskan tanpa debit atau refund.</p>
                <section v-if="row.calendar_commitment_reduced_units" class="rounded-lg border border-border p-3"><h3 class="font-semibold">Pengurangan komitmen tahun hadapan</h3><p class="text-sm">Kelulusan asal {{row.requested_units/2}} hari; komitmen dilepaskan {{row.calendar_commitment_reduced_units/2}} hari tanpa refund ledger. Sesi efektif {{(row.requested_units-row.calendar_commitment_reduced_units-(row.calendar_refunded_units??0))/2}} hari.</p><p class="text-xs text-muted-foreground">Hanya komitmen efektif akan diposting selepas kredit. Pelarasan khas selepas cuti tamat memerlukan semakan HR berasingan.</p></section>
                <section v-if="row.calendar_refunded_units" class="rounded-lg border border-border p-3"><h3 class="font-semibold">Rekonsiliasi kalendar</h3><p class="text-sm">Kelulusan asal: {{ row.requested_units/2 }} hari. Refund: {{ row.calendar_refunded_units/2 }} hari. Efektif: {{ (row.requested_units-row.calendar_refunded_units)/2 }} hari.</p><p v-if="row.calendar_burned_units" class="text-xs text-muted-foreground">Lebihan Tabung lupus: {{ row.calendar_burned_units/2 }} hari.</p><p class="text-xs text-muted-foreground">Pembatalan penuh, separa dan pelarasan khas dalam skop tahun semasa hanya memulangkan sesi efektif yang belum dipulangkan. Pengesahan penggunaan sebenar oleh HR dan kelulusan PB kekal diperlukan untuk pembatalan separa.</p></section>
                <p v-if="row.partial_status" class="text-muted-foreground">
                    Pembatalan separa · {{ labels[row.partial_status] ?? row.partial_status }}
                </p>
                <TeamOverlapPanel v-if="approvals && !cancellations && row.can_view_team_overlap" :key="row.id" :request-id="row.id" />
                <form
                    v-if="approvals"
                    class="max-w-xl space-y-3"
                    @submit.prevent="
                        submit(
                            row.id,
                            cancellations
                                ? 'cancellation/decision'
                                : 'decision',
                        )
                    "
                >
                    <p v-if="row.decision_disabled_reason" class="text-sm text-muted-foreground" role="status">
                        {{ row.decision_disabled_reason }}
                    </p>
                    <fieldset :disabled="form.processing || !!row.decision_disabled_reason" class="space-y-3">
                        <label class="block space-y-1">
                            <span>Keputusan</span>
                            <select
                                v-model="form.decision"
                                required
                                class="block min-h-11 w-full rounded-lg border border-input bg-background px-3"
                            >
                                <option value="" disabled>
                                    Pilih keputusan
                                </option>
                                <option v-if="cancellations" value="CONFIRM">
                                    Sahkan pembatalan
                                </option>
                                <option
                                    v-if="!cancellations && row.is_final"
                                    value="APPROVE"
                                >
                                    Luluskan
                                </option>
                                <option
                                    v-if="cancellations || row.is_final"
                                    :disabled="!cancellations && !!row.el_rejection_disabled_reason"
                                    value="REJECT"
                                >
                                    Tolak
                                </option>
                                <option
                                    v-if="!cancellations && !row.is_final"
                                    value="SUPPORT"
                                >
                                    Sokong
                                </option>
                                <option
                                    v-if="!cancellations && !row.is_final"
                                    value="NOT_SUPPORT"
                                >
                                    Tidak sokong
                                </option>
                                <option v-if="!cancellations && row.can_return_for_correction" value="RETURN_FOR_CORRECTION">
                                    Pulangkan untuk pembetulan
                                </option>
                            </select>
                        </label>
                        <p v-if="!cancellations && row.el_rejection_disabled_reason" class="text-sm text-muted-foreground" role="status">Penolakan belum tersedia: {{row.el_rejection_disabled_reason}}</p>
                        <label class="block space-y-1">
                            <span>Alasan</span>
                            <textarea
                                v-model="form.reason"
                                maxlength="1000"
                                :required="
                                    ['REJECT', 'NOT_SUPPORT', 'RETURN_FOR_CORRECTION'].includes(
                                        form.decision,
                                    )
                                "
                                class="block w-full rounded-lg border border-input bg-background p-3"
                            />
                        </label>
                        <p
                            v-for="error in form.errors"
                            :key="error"
                            role="alert"
                            class="text-destructive"
                        >
                            {{ error }}
                        </p>
                        <button
                            type="submit"
                            :disabled="form.processing || !form.decision || (!cancellations && form.decision==='REJECT' && !!row.el_rejection_disabled_reason)"
                            class="min-h-11 rounded-lg bg-primary px-4 font-semibold text-primary-foreground disabled:opacity-50"
                        >
                            {{
                                form.processing ? 'Merekod…' : 'Rekod keputusan'
                            }}
                        </button>
                    </fieldset>
                </form>
                <form
                    v-else-if="row.can_resubmit"
                    class="max-w-xl space-y-3"
                    @submit.prevent="resubmit(row.id)"
                >
                    <label class="block space-y-1">
                        <span>Tarikh mula</span>
                        <input v-model="correction.start" type="date" required :disabled="correction.processing" class="block min-h-11 w-full rounded-lg border border-input bg-background px-3" />
                    </label>
                    <label class="block space-y-1">
                        <span>Tarikh akhir</span>
                        <input v-model="correction.end" type="date" required :min="correction.start" :disabled="correction.processing" class="block min-h-11 w-full rounded-lg border border-input bg-background px-3" />
                    </label>
                    <label class="block space-y-1">
                        <span>Sesi</span>
                        <select v-model="correction.session" :disabled="correction.processing" class="block min-h-11 w-full rounded-lg border border-input bg-background px-3">
                            <option value="FULL">Sehari penuh</option>
                            <option value="AM">Separuh hari pagi</option>
                            <option value="PM">Separuh hari petang</option>
                        </select>
                    </label>
                    <label class="block space-y-1">
                        <span>Sebab / catatan</span>
                        <textarea v-model="correction.reason" maxlength="1000" :disabled="correction.processing" class="block w-full rounded-lg border border-input bg-background p-3" />
                    </label>
                    <p v-for="error in correction.errors" :key="error" role="alert" class="text-destructive">{{ error }}</p>
                    <button type="submit" :disabled="correction.processing || !!row.correction_deadline?.expired || !!row.correction_deadline?.review_opened_at" class="min-h-11 rounded-lg bg-primary px-4 font-semibold text-primary-foreground disabled:opacity-50">
                        {{ correction.processing ? 'Menghantar…' : 'Hantar semula untuk semakan' }}
                    </button>
                </form>
                <form
                    v-else-if="row.can_withdraw || row.can_request_cancellation || row.can_request_partial"
                    class="max-w-xl space-y-3"
                    @submit.prevent="
                        submit(
                            row.id,
                            row.can_withdraw ? 'withdraw' : row.can_request_partial ? 'partial' : 'cancellation',
                        )
                    "
                >
                    <label
                        v-if="row.can_request_cancellation || row.can_request_partial"
                        class="block space-y-1"
                    >
                        <span>Alasan pembatalan</span>
                        <textarea
                            v-model="form.reason"
                            required
                            maxlength="1000"
                            :disabled="form.processing"
                            class="block w-full rounded-lg border border-input bg-background p-3"
                        />
                    </label>
                    <p
                        v-for="error in form.errors"
                        :key="error"
                        role="alert"
                        class="text-destructive"
                    >
                        {{ error }}
                    </p>
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="min-h-11 rounded-lg border border-border px-4 font-semibold hover:bg-muted disabled:opacity-50"
                    >
                        {{
                            form.processing
                                ? 'Merekod…'
                                : row.can_withdraw
                                  ? 'Tarik balik permohonan'
                                  : row.can_request_partial ? 'Mohon pembatalan separa' : 'Mohon pembatalan'
                        }}
                    </button>
                </form>
            </div>
        </article>
    </section>
    <nav
        v-if="page.prev_page_url || page.next_page_url"
        aria-label="Halaman permohonan"
        class="flex gap-3 text-sm"
    >
        <Link
            v-if="page.prev_page_url"
            :href="page.prev_page_url"
            preserve-state
            preserve-scroll
            class="rounded-lg border border-border px-3 py-2"
            >Sebelum</Link
        >
        <Link
            v-if="page.next_page_url"
            :href="page.next_page_url"
            preserve-state
            preserve-scroll
            class="rounded-lg border border-border px-3 py-2"
            >Seterusnya</Link
        >
    </nav>
</template>
