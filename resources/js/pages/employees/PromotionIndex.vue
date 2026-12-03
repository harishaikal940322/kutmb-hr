<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = { id: number; display_name: string; employee_no: string; effective_on: string; new_position: string; new_category: string; confirmed_at: string | null; leave_state: 'PENDING' | 'NO_CHANGE' | 'LINKED' };
const props = defineProps<{ cases: { data: Row[]; total: number; current_page: number; per_page: number }; q: string; canViewExits: boolean }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Pekerja', href: '/employees' }, { title: 'Kenaikan Pangkat', href: '/employees/promotions' }] } });
const search = ref(props.q);
const busy = ref(false);
const primary = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50';
function load(page = 1, q = search.value) {
    router.get('/employees/promotions', { q: q || undefined, page }, { preserveState: true, preserveScroll: true, onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; } });
}
function status(row: Row) {
    if (!row.confirmed_at) return 'Draf · menunggu pengesahan HR';
    if (row.leave_state === 'LINKED') return 'Disahkan · kes cuti dilink';
    if (row.leave_state === 'NO_CHANGE') return 'Disahkan · kadar cuti kekal';
    return 'Disahkan · impak cuti belum dilink';
}
</script>

<template>
    <Head title="Kenaikan Pangkat" />
    <main class="mx-auto w-full max-w-7xl space-y-4 p-4 sm:p-6">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div><Link href="/employees" class="text-sm font-medium text-primary hover:underline">Kembali ke direktori pekerja</Link><h1 class="mt-1 text-2xl font-semibold tracking-tight">Urusan Perkhidmatan · Kenaikan Pangkat</h1><p class="mt-1 text-sm text-muted-foreground">Rekod keputusan pekerjaan yang disahkan HR dan jejaki impaknya terhadap kelayakan cuti.</p></div>
            <Link href="/employees/promotions/create" :class="primary">+ Cipta kes kenaikan pangkat</Link>
        </header>
        <nav aria-label="Urusan perkhidmatan" class="flex flex-wrap gap-2 rounded-xl border border-border bg-card p-2">
            <Link href="/employees/promotions" aria-current="page" class="rounded-lg bg-secondary px-3 py-2 text-sm font-medium text-secondary-foreground">Kenaikan Pangkat</Link>
            <Link v-if="canViewExits" href="/employees/promotions/exits" class="rounded-lg px-3 py-2 text-sm font-medium hover:bg-muted">Tamat Perkhidmatan</Link>
        </nav>
        <form class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-3" @submit.prevent="load()">
            <label class="block w-full space-y-1 text-sm sm:max-w-md"><span>Cari pekerja</span><input v-model="search" type="search" maxlength="100" placeholder="Nama atau nombor pekerja" class="block h-10 w-full rounded-lg border border-input bg-background px-3" /></label>
            <button :class="primary" :disabled="busy" type="submit">Cari</button>
        </form>
        <section class="overflow-hidden rounded-xl border border-border bg-card">
            <div role="region" aria-label="Senarai kes kenaikan pangkat" tabindex="0" class="overflow-x-auto focus-visible:ring-2 focus-visible:ring-ring">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Rujukan</th><th scope="col" class="px-3 py-2">Pekerja</th><th scope="col" class="px-3 py-2">Jawatan baharu</th><th scope="col" class="px-3 py-2">Kuat kuasa</th><th scope="col" class="px-3 py-2">Status / tindakan seterusnya</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="row in cases.data" :key="row.id">
                            <th scope="row" class="px-3 py-2"><Link :href="'/employees/promotions/' + row.id" class="text-primary hover:underline">PK-{{ String(row.id).padStart(6, '0') }}</Link></th>
                            <td class="px-3 py-2"><span class="block font-medium">{{ row.display_name }}</span><span class="text-xs text-muted-foreground">{{ row.employee_no }}</span></td>
                            <td class="px-3 py-2"><span class="block">{{ row.new_position }}</span><span class="text-xs text-muted-foreground">{{ row.new_category }}</span></td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ row.effective_on }}</td>
                            <td class="px-3 py-2">{{ status(row) }}</td>
                        </tr>
                        <tr v-if="!cases.data.length"><td colspan="5" class="px-3 py-4 text-muted-foreground">Tiada kes. Cipta kes untuk memulakan proses kenaikan pangkat.</td></tr>
                    </tbody>
                </table>
            </div>
            <CompactTablePagination label="Halaman kes kenaikan pangkat" :total="cases.total" :page="cases.current_page" :page-size="cases.per_page" :busy="busy" @change="load($event, props.q)" />
        </section>
    </main>
</template>
