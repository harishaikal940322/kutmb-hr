<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';

type OverlapRow = { date: string; session: 'AM' | 'PM'; approved: number; pending: number };
type OverlapResult = { rows: OverlapRow[]; reason: string | null };
const props = defineProps<{ requestId: number }>();
const result = ref<OverlapResult | null>(null);
const loading = ref(false);
const error = ref('');
const page = ref(1);
const perPage = 10;
const pages = computed(() => Math.max(1, Math.ceil((result.value?.rows.length ?? 0) / perPage)));
const visible = computed(() => (result.value?.rows ?? []).slice((page.value - 1) * perPage, page.value * perPage));
const hasOverlap = computed(() => result.value?.rows.some(row => row.approved > 0) ?? false);
let controller: AbortController | undefined;

async function load() {
    controller?.abort();
    const current = new AbortController();
    controller = current;
    loading.value = true;
    error.value = '';
    result.value = null;
    page.value = 1;
    try {
        const response = await fetch(`/leave/annual/requests/${props.requestId}/team-overlap`, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: current.signal,
        });
        if (!response.ok) throw new Error('Semakan tidak tersedia.');
        const data: OverlapResult = await response.json();
        if (!current.signal.aborted) result.value = data;
    } catch {
        if (!current.signal.aborted) error.value = 'Maklumat tidak dapat dimuatkan. Muat semula atau rujuk HR jika permohonan bukan lagi dalam skop anda.';
    } finally {
        if (!current.signal.aborted) loading.value = false;
    }
}

onMounted(load);
onUnmounted(() => controller?.abort());
</script>

<template>
    <section class="space-y-3 rounded-lg border border-border bg-card p-4" aria-label="Ketersediaan staf seunit">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h3 class="font-semibold">Ketersediaan staf seunit</h3>
                <p class="text-xs text-muted-foreground">Bilangan staf lain mengikut tarikh dan sesi yang dipohon.</p>
            </div>
            <button type="button" :disabled="loading" class="rounded-md border border-border px-3 py-1.5 text-xs font-medium hover:bg-muted disabled:opacity-50" @click="load">
                {{ loading ? 'Memuatkan…' : 'Muat semula' }}
            </button>
        </div>
        <p v-if="loading" role="status" class="text-sm text-muted-foreground">Menyemak pertindihan cuti…</p>
        <p v-else-if="error" role="alert" class="text-sm text-muted-foreground">{{ error }}</p>
        <p v-else-if="result?.reason" role="status" class="text-sm text-muted-foreground">{{ result.reason }}</p>
        <template v-else-if="result">
            <div class="rounded-md border border-border bg-muted/50 p-3">
                <p class="font-medium">{{ hasOverlap ? 'Pertindihan cuti diluluskan dikesan' : 'Tiada pertindihan cuti diluluskan dalam rekod yang dapat disahkan' }}</p>
                <p class="mt-1 text-xs text-muted-foreground">Pending dipaparkan berasingan dan bukan cuti diluluskan. Rekod pembatalan yang belum disahkan masih dikira jika sesi belum dipulangkan.</p>
            </div>
            <div class="overflow-x-auto rounded-md border border-border">
                <table class="w-full min-w-[420px] text-left text-xs">
                    <thead class="bg-muted text-muted-foreground">
                        <tr><th scope="col" class="px-3 py-2">Tarikh</th><th scope="col" class="px-3 py-2">Sesi</th><th scope="col" class="px-3 py-2 text-right">Diluluskan</th><th scope="col" class="px-3 py-2 text-right">Pending lain</th></tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="row in visible" :key="row.date + row.session">
                            <td class="whitespace-nowrap px-3 py-2">{{ row.date }}</td>
                            <td class="px-3 py-2">{{ row.session === 'AM' ? 'Pagi (AM)' : 'Petang (PM)' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums" :class="{ 'font-semibold': row.approved > 0 }">{{ row.approved }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ row.pending }}</td>
                        </tr>
                        <tr v-if="visible.length === 0"><td colspan="4" class="px-3 py-3 text-muted-foreground">Tiada sesi tersedia.</td></tr>
                    </tbody>
                </table>
            </div>
            <nav aria-label="Halaman pertindihan cuti" class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                <span>{{ result.rows.length }} sesi · Halaman {{ page }} daripada {{ pages }}</span>
                <div class="flex gap-2">
                    <button type="button" :disabled="page <= 1" class="rounded-md border border-border px-3 py-1.5 disabled:opacity-50" @click="page--">Sebelum</button>
                    <button type="button" :disabled="page >= pages" class="rounded-md border border-border px-3 py-1.5 disabled:opacity-50" @click="page++">Seterusnya</button>
                </div>
            </nav>
            <p class="text-xs text-muted-foreground">Hanya penempatan unit dan sesi yang dapat disahkan dikira. Pemohon tidak termasuk. Maklumat ini tidak menyekat keputusan sokongan atau mengubah baki cuti.</p>
        </template>
    </section>
</template>
