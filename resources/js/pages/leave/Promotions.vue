<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Link, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import type { AnnualAccess } from './AnnualLeaveNavigation.vue';
import { back, button, date, field, input, promotionPath, reference, type Page } from './promotionDisplay';
import PromotionWorkspace from './PromotionWorkspace.vue';

const statuses = {
    draft: ['Draf', 'Pengurus HR semak rekod pekerjaan'],
    calculate: ['Rekod disahkan', 'Kira impak'],
    cap: ['Impak dikira', 'Pengurus HR sahkan had Tabung'],
    prepare: ['Had disahkan', 'Eksekutif atau Pengurus HR sediakan top-up AL'],
    decision: ['Menunggu keputusan', 'Pengurus HR bebas semak top-up AL'],
    posted: ['Selesai', 'Transaksi AL (lejar)'],
    rejected: ['Ditolak', 'Semakan HR'],
} as const;
type Status = keyof typeof statuses;
type Row = { id: number; display_name: string; employee_no: string; effective_on: string; status: Status };
type Filters = { q?: string; status?: Status | ''; year?: string };
const props = defineProps<{ access: AnnualAccess; cases: Page<Row>; filters: Filters; canRecord: boolean; canEmployment: boolean; today: string }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }, { title: 'Pelarasan Kenaikan Pangkat', href: promotionPath }] } });

const filters = reactive({ q: props.filters.q ?? '', status: props.filters.status ?? '', year: props.filters.year ?? '' });
const busy = ref(false);
function nextAction(row: Row) {
    if (row.status === 'posted' || row.status === 'rejected') return statuses[row.status][1];
    if (row.effective_on.slice(0, 4) !== props.today.slice(0, 4)) return 'Semakan HR bagi tahun terdahulu';
    if (row.status === 'calculate' && row.effective_on > props.today) return 'Tunggu tarikh kuat kuasa';
    return statuses[row.status][1];
}
function load(page = 1, criteria: Filters = filters) {
    router.get(promotionPath, { q: criteria.q || undefined, status: criteria.status || undefined, year: criteria.year || undefined, page },
        { preserveScroll: true, preserveState: true, onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; } });
}
</script>

<template>
    <PromotionWorkspace :access="access" title="Pelarasan Kenaikan Pangkat">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Pelarasan Kenaikan Pangkat</h1>
                <p class="mt-1 text-sm text-muted-foreground">Urus kes pelarasan kelayakan cuti dan jejaki tindakan HR.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Link v-if="canEmployment" :class="button" href="/employees/promotions/create">Rekod kenaikan pangkat baharu</Link>
                <Link v-if="canRecord" :class="button" :href="promotionPath + '/create'">Link rekod sedia ada</Link>
            </div>
        </header>
        <form class="grid gap-3 rounded-xl border border-border bg-card p-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1.1fr)_minmax(5rem,0.6fr)_auto]" @submit.prevent="load()">
            <label :class="field"><span>Cari kes atau pekerja</span><input v-model="filters.q" :class="input" type="search" maxlength="100" placeholder="Rujukan, nama atau no. pekerja" /></label>
            <label :class="field"><span>Status</span><select v-model="filters.status" :class="input"><option value="">Semua status</option><option v-for="(status, key) in statuses" :key="key" :value="key">{{ status[0] }}</option></select></label>
            <label :class="field"><span>Tahun</span><input v-model="filters.year" :class="input" type="number" min="2000" max="9999" placeholder="Semua" /></label>
            <div class="flex items-end"><button :class="button" :disabled="busy" type="submit">{{ busy ? 'Filtering…' : 'Filter' }}</button></div>
        </form>
        <section aria-label="Senarai kes" class="overflow-hidden rounded-xl border border-border bg-card">
            <div class="overflow-x-auto focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring" tabindex="0" role="region" aria-label="Jadual kes pelarasan kenaikan pangkat">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead>
                        <tr>
                            <th scope="col" class="px-3 py-2">Rujukan</th>
                            <th scope="col" class="px-3 py-2">Pekerja</th>
                            <th scope="col" class="px-3 py-2">Tarikh kuat kuasa</th>
                            <th scope="col" class="px-3 py-2">Status</th>
                            <th scope="col" class="px-3 py-2">Tindakan seterusnya</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="row in cases.data" :key="row.id">
                            <th scope="row" class="px-3 py-1.5"><Link :href="promotionPath + '/' + row.id" :class="back">{{ reference(row.id) }}</Link></th>
                            <td class="px-3 py-2"><span class="block font-medium">{{ row.display_name }}</span><span class="text-xs text-muted-foreground">{{ row.employee_no }}</span></td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ date(row.effective_on) }}</td>
                            <td class="px-3 py-2 font-medium">{{ statuses[row.status][0] }}</td>
                            <td class="px-3 py-2 text-muted-foreground">{{ nextAction(row) }}</td>
                        </tr>
                        <tr v-if="!cases.data.length"><td colspan="5" class="px-3 py-4 text-muted-foreground">Tiada kes ditemui.</td></tr>
                    </tbody>
                </table>
            </div>
            <CompactTablePagination label="Halaman kes pelarasan kenaikan pangkat" :total="cases.total" :page="cases.current_page" :page-size="cases.per_page" :busy="busy" @change="load($event, props.filters)" />
        </section>
    </PromotionWorkspace>
</template>
