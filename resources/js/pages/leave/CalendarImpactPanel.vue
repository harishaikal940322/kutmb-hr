<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { onMounted, onUnmounted, ref } from 'vue';

type Impact = {
    key: string; status: string; type: string; start: string; end: string;
    recorded_units: number; new_holiday_units: number; removed_dates: string[]; action: string;
    range_known: boolean; session_mode: string | null;
};
type Preview = { baseline: { id: number; label: string; linked: boolean } | null; added: string[]; removed: string[];
    rows: Impact[]; total: number; page: number; guard_count: number; reason: string | null };
const props = defineProps<{ versionId: number }>();
const data = ref<Preview | null>(null);
const busy = ref(false);
const error = ref('');
const page = ref(1);
let controller: AbortController | undefined;
const actionLabels: Record<string, string> = {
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
    try {
        const response = await fetch(`/leave/calendar-drafts/${props.versionId}/impact?page=${next}`, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: current.signal,
        });
        if (!response.ok) throw new Error('Preview unavailable');
        const result: Preview = await response.json();
        if (!current.signal.aborted) { data.value = result; page.value = result.page; }
    } catch {
        if (!current.signal.aborted) error.value = 'Pratonton gagal dimuatkan. Muat semula atau semak akses anda.';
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
        <p v-if="busy" role="status" class="text-sm text-muted-foreground">Memuatkan pratonton…</p>
        <p v-else-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
        <p v-else-if="data?.reason" class="rounded-lg border border-border p-3 text-sm text-muted-foreground">{{ data.reason }}</p>
        <template v-else-if="data">
            <p class="text-sm">Versi asal: <strong>{{ data.baseline?.label }}</strong> <span class="text-xs text-muted-foreground">{{ data.baseline?.linked ? '· Pautan pindaan direkodkan' : '· Padanan tempoh sahaja (rekod lama)' }}</span></p>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <div v-for="item in [{label:'Cuti ditambah',value:data.added.length},{label:'Cuti dibuang',value:data.removed.length},{label:'Calon semakan',value:data.total},{label:'Rekod dalam guard',value:data.guard_count}]" :key="item.label" class="rounded-lg border border-border p-3">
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
                            <th scope="col" class="px-3 py-2">Permohonan</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Julat direkod</th><th scope="col" class="px-3 py-2">Hari direkod</th><th scope="col" class="px-3 py-2">Hari jatuh cuti baharu</th><th scope="col" class="px-3 py-2">Tarikh cuti dibuang</th><th scope="col" class="px-3 py-2">Tindakan diperlukan</th>
                        </tr></thead>
                        <tbody class="divide-y divide-border">
                            <tr v-for="row in data.rows" :key="row.key">
                                <th scope="row" class="px-3 py-2 font-medium">{{ row.key }}<span class="block text-xs text-muted-foreground">{{ row.type }}</span></th>
                                <td class="px-3 py-2">{{ statusLabels[row.status] ?? row.status }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ row.start }}<span class="block text-xs text-muted-foreground">{{ row.end }}</span><span class="block text-xs text-muted-foreground">{{ row.range_known ? 'Julat asal · ' + row.session_mode : 'Julat sesi sahaja · rekod lama' }}</span></td>
                                <td class="px-3 py-2 tabular-nums">{{ row.recorded_units / 2 }}</td><td class="px-3 py-2 tabular-nums">{{ row.new_holiday_units / 2 }}</td>
                                <td class="px-3 py-2 text-xs">{{ row.removed_dates.join(', ') || '—' }}</td>
                                <td class="px-3 py-2">{{ actionLabels[row.action] ?? 'Semakan HR' }}</td>
                            </tr>
                            <tr v-if="!data.rows.length"><td colspan="7" class="px-3 py-4 text-muted-foreground">Tiada calon dalam julat sesi yang direkodkan. Ini bukan pengesahan bahawa tiada impak.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination label="Halaman calon semakan" :total="data.total" :page="page" :page-size="10" :busy="busy" @change="load" />
            </div>
            <p class="text-xs text-muted-foreground">Pratonton menggunakan julat asal jika tersedia, atau julat sesi untuk rekod lama. Ini bukan jumlah refund. Rekod lama tanpa julat asal, pembatalan separa, penggunaan sebenar dan sumber baki perlu disahkan sebelum pengiraan muktamad. Guard turut mengambil kira sejarah versi; jumlahnya boleh berbeza daripada calon semakan.</p>
            <div class="space-y-1 rounded-lg border border-border p-3">
                <button type="button" disabled class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50">Laksanakan rekonsiliasi</button>
                <p class="text-xs text-muted-foreground">Belum tersedia: pengaktifan pindaan, pengiraan semula reservation, hierarki, notifikasi dan pelarasan baki belum diintegrasikan. Versi asal tidak berubah.</p>
            </div>
        </template>
    </section>
</template>
