<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

export type Member = { employee_no: string; display_name: string; prepared_balance: number; prepared_pending: number; before_units: number | null; after_units: number | null };
export type Batch = { id: number; mode: 'SELECTED' | 'ALL'; bucket: string; leave_year: number; source_year: number | null; signed_units: number; reason: string; evidence_reference: string;
    status: string; prepared_by_name: string; decided_by_name: string | null; decision_reason: string | null; can_decide: boolean; members: Member[];
    excluded: { employee_id: number; employee_no: string; display_name: string; error: string }[] };
defineProps<{ batches: { data: Batch[]; current_page: number; per_page: number; total: number }; busy: boolean }>();
const emit = defineEmits<{ change: [page: number]; decided: [] }>();
const open = ref<number | null>(null);
const memberPage = ref(1);
const excludedPage = ref(1);
const decision = useForm({ decision: 'APPROVED', reason: '', key: '' });
const status: Record<string, string> = { PENDING: 'Menunggu semakan', APPROVED: 'Diluluskan', REJECTED: 'Ditolak' };
const input = 'block min-h-10 w-full rounded-md border border-input bg-background px-3 py-1.5 text-sm focus-visible:ring-2 focus-visible:ring-ring';
function days(units: number | null) { return units === null ? '—' : (Number(units)/2).toLocaleString('ms-MY', {maximumFractionDigits: 1}) + ' hari'; }
function toggle(id: number) { open.value = open.value === id ? null : id; memberPage.value = 1; excludedPage.value = 1; decision.reset(); decision.clearErrors(); }
function send(id: number) {
    if (decision.processing) return;
    decision.key ||= crypto.randomUUID();
    decision.post('/leave/annual/adjustments/batches/' + id + '/decision', {preserveScroll: true,
        onSuccess: () => { open.value = null; decision.reset(); emit('decided'); }});
}
</script>
<template>
    <section class="rounded-xl border border-border bg-card">
        <h2 class="px-3 py-3 text-sm font-semibold">Permohonan pelarasan batch</h2>
        <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Rekod batch">
            <table class="w-full min-w-[620px] text-left text-sm">
                <thead class="bg-table-header text-table-header-foreground text-xs"><tr><th class="px-3 py-2">Rujukan / kaedah</th><th class="px-3 py-2">Akaun</th><th class="px-3 py-2">Pekerja</th><th class="px-3 py-2">Setiap pekerja</th><th class="px-3 py-2">Status</th><th class="px-3 py-2 text-right">Tindakan</th></tr></thead>
                <tbody class="divide-y divide-border">
                    <template v-for="row in batches.data" :key="row.id">
                        <tr><th class="px-3 py-2 font-medium">BA-{{ row.id }}<span class="block text-xs font-normal text-muted-foreground">{{ row.mode === 'ALL' ? 'Menyeluruh' : 'Terpilih' }}</span></th><td class="px-3 py-2">{{ row.bucket === 'AL' ? 'AL' : 'Tabung' }} · {{ row.leave_year }}<span v-if="row.source_year" class="block text-xs text-muted-foreground">Sumber {{ row.source_year }}</span></td><td class="px-3 py-2">{{ row.members.length }}</td><td class="px-3 py-2">{{ Number(row.signed_units) > 0 ? '+' : '' }}{{ days(row.signed_units) }}</td><td class="px-3 py-2">{{ status[row.status] ?? row.status }}</td><td class="px-3 py-2 text-right"><button type="button" class="rounded border border-input px-2 py-1 text-xs" :aria-expanded="open === row.id" :disabled="decision.processing" @click="toggle(row.id)">{{ open === row.id ? 'Tutup' : row.can_decide ? 'Semak' : 'Butiran' }}</button></td></tr>
                        <tr v-if="open === row.id"><td colspan="6" class="space-y-3 bg-muted/25 p-3">
                            <p class="whitespace-pre-wrap">{{ row.reason }}</p>
                            <p class="text-xs text-muted-foreground">Bukti {{ row.evidence_reference }} · Penyedia {{ row.prepared_by_name }} · Jumlah {{ days(row.signed_units * row.members.length) }}</p>
                            <p v-if="row.decided_by_name" class="text-xs text-muted-foreground">{{ row.decided_by_name }} · {{ row.decision_reason }}</p>
                            <table class="w-full text-left text-xs"><thead class="bg-table-header text-table-header-foreground"><tr><th class="px-2 py-2">Pekerja</th><th class="px-2 py-2">Baki penyediaan</th><th class="px-2 py-2">Tempahan</th><th class="px-2 py-2">{{ row.status === 'APPROVED' ? 'Baki dipos' : 'Unjuran' }}</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="member in row.members.slice((memberPage-1)*10,memberPage*10)" :key="member.employee_no"><td class="px-2 py-2">{{ member.display_name }} · {{ member.employee_no }}</td><td class="px-2 py-2">{{ days(member.prepared_balance) }}</td><td class="px-2 py-2">{{ days(member.prepared_pending) }}</td><td class="px-2 py-2">{{ days(row.status === 'APPROVED' ? member.after_units : Number(member.prepared_balance) + Number(row.signed_units)) }}</td></tr></tbody></table>
                            <CompactTablePagination :total="row.members.length" :page="memberPage" :page-size="10" label="Penerima batch" @change="memberPage = $event" />
                            <details v-if="row.excluded.length"><summary class="cursor-pointer font-medium">Pengecualian ({{ row.excluded.length }})</summary><table class="w-full text-left text-xs"><thead class="bg-table-header text-table-header-foreground"><tr><th class="px-2 py-2">Pekerja</th><th class="px-2 py-2">Sebab</th></tr></thead><tbody><tr v-for="member in row.excluded.slice((excludedPage-1)*10,excludedPage*10)" :key="member.employee_id"><td class="px-2 py-2">{{ member.display_name }} · {{ member.employee_no }}</td><td class="px-2 py-2">{{ member.error }}</td></tr></tbody></table><CompactTablePagination :total="row.excluded.length" :page="excludedPage" :page-size="10" label="Pengecualian batch" @change="excludedPage = $event" /></details>
                            <form v-if="row.can_decide" class="max-w-lg space-y-2 border-t border-border pt-3" @submit.prevent="send(row.id)">
                                <label class="block space-y-1">Keputusan<select v-model="decision.decision" :class="input"><option value="APPROVED">Lulus dan pos semua</option><option value="REJECTED">Tolak semua</option></select></label>
                                <label class="block space-y-1">Sebab keputusan<textarea v-model="decision.reason" required maxlength="1000" rows="2" :class="input" /></label>
                                <p v-for="(message,key) in decision.errors" :key="key" role="alert" class="text-destructive">{{ message }}</p>
                                <button type="submit" class="min-h-10 rounded-md bg-primary px-4 font-semibold text-primary-foreground disabled:opacity-50" :disabled="decision.processing || busy">Sahkan keputusan batch</button>
                            </form>
                        </td></tr>
                    </template>
                    <tr v-if="!batches.data.length"><td colspan="6" class="px-3 py-4 text-muted-foreground">Tiada batch pelarasan.</td></tr>
                </tbody>
            </table>
        </div>
        <CompactTablePagination :total="batches.total" :page="batches.current_page" :page-size="batches.per_page" :busy="busy || decision.processing" label="Halaman batch pelarasan" @change="emit('change', $event)" />
    </section>
</template>
