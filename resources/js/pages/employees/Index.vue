<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Employee = {
    id: number;
    employee_no: string;
    display_name: string;
    service_start: string;
    service_end: string | null;
    user_id?: number | null;
};
type Assignment = {
    employee_id: number;
    effective_from: string;
    effective_to: string | null;
    unit_name: string;
    category_name: string;
};
type Paginator<T> = {
    data: T[];
    current_page: number;
    per_page: number;
    total: number;
};

const props = defineProps<{
    employees: Paginator<Employee>;
    filters: { search: string };
    assignments: Assignment[];
    today: string;
    canCreate: boolean;
    canManageChanges: boolean;
    canLink: boolean;
}>();

const search = ref(props.filters.search);
const loading = ref(false);
const inputClass = 'h-10 w-full rounded-lg border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
const buttonClass = 'inline-flex min-h-10 items-center justify-center rounded-lg border border-input bg-background px-3 text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primaryClass = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function visitPage(page = 1, useDraft = false) {
    router.get('/employees', {
        search: (useDraft ? search.value : props.filters.search) || undefined,
        page,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}
function resetSearch() {
    search.value = '';
    visitPage(1, true);
}
function assignmentFor(employeeId: number) {
    return props.assignments.find((item) => item.employee_id === employeeId);
}
function serviceStatus(employee: Employee) {
    if (employee.service_start > props.today) {
        return { label: 'Belum mula', class: 'bg-sky-500/10 text-sky-700 dark:text-sky-300' };
    }
    if (employee.service_end && employee.service_end < props.today) {
        return { label: 'Tamat', class: 'bg-muted text-muted-foreground' };
    }
    return { label: 'Aktif', class: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' };
}
function formatDate(value: string) {
    return new Intl.DateTimeFormat('ms-MY', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(new Date(value + 'T00:00:00'));
}
</script>

<template>
    <Head title="Direktori Pekerja" />
    <main class="mx-auto w-full max-w-7xl min-w-0 space-y-6 px-4 py-6 sm:px-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <p class="text-xs font-semibold tracking-[0.14em] text-primary uppercase">MOD-004 · Pekerja &amp; Organisasi</p>
                <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">Direktori Pekerja</h1>
                <p class="max-w-2xl text-sm leading-6 text-muted-foreground">Urus rekod asas pekerja, maklumat perkhidmatan dan penempatan organisasi.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Link v-if="canManageChanges" href="/employees/promotions" :class="primaryClass">Pengurusan Perubahan</Link>
                <Link v-if="canCreate" href="/employees/create" :class="primaryClass">+ Tambah pekerja</Link>
            </div>
        </header>

        <form class="grid gap-3 rounded-xl border border-border bg-card p-4 shadow-sm sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-end" role="search" @submit.prevent="visitPage(1, true)">
            <label class="space-y-1 text-sm font-medium">
                Carian
                <input v-model="search" :class="inputClass" type="search" maxlength="100" placeholder="Nama atau nombor pekerja" />
            </label>
            <button type="submit" :class="primaryClass" :disabled="loading">Cari</button>
            <button v-if="filters.search" type="button" :class="buttonClass" :disabled="loading" @click="resetSearch">Reset</button>
        </form>

        <section class="overflow-hidden rounded-xl border border-border bg-card shadow-sm" :aria-busy="loading" aria-labelledby="employee-list-heading">
            <header class="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <div>
                    <h2 id="employee-list-heading" class="font-semibold">Senarai pekerja</h2>
                    <p class="text-sm text-muted-foreground" aria-live="polite">{{ employees.total }} rekod ditemui</p>
                </div>
                <span v-if="loading" class="text-xs text-muted-foreground">Memuatkan…</span>
            </header>

            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Jadual direktori pekerja">
                <table class="w-full min-w-[54rem] text-left text-sm">
                    <thead class="bg-table-header text-xs text-table-header-foreground">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Pekerja</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Penempatan semasa</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold whitespace-nowrap">Mula perkhidmatan</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Status</th>
                            <th v-if="canLink" scope="col" class="px-4 py-2.5 font-semibold">Akaun</th>
                            <th scope="col" class="px-4 py-2.5 text-right font-semibold">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="employee in employees.data" :key="employee.id" class="border-t border-border transition-colors hover:bg-muted/20">
                            <td class="px-4 py-2.5 align-middle">
                                <p class="font-medium leading-5">{{ employee.display_name }}</p>
                                <p class="font-mono text-xs leading-4 text-muted-foreground">{{ employee.employee_no }}</p>
                            </td>
                            <td class="px-4 py-2.5 align-middle">
                                <template v-if="assignmentFor(employee.id)">
                                    <p class="font-medium">{{ assignmentFor(employee.id)?.unit_name }}</p>
                                    <p class="text-xs text-muted-foreground">{{ assignmentFor(employee.id)?.category_name }}</p>
                                </template>
                                <span v-else class="text-xs text-muted-foreground">Tiada penempatan semasa</span>
                            </td>
                            <td class="px-4 py-2.5 align-middle whitespace-nowrap">{{ formatDate(employee.service_start) }}</td>
                            <td class="px-4 py-2.5 align-middle">
                                <span :class="['inline-flex rounded-full px-2.5 py-1 text-xs font-semibold', serviceStatus(employee).class]">{{ serviceStatus(employee).label }}</span>
                            </td>
                            <td v-if="canLink" class="px-4 py-2.5 align-middle">
                                <span v-if="employee.user_id" class="text-xs font-medium text-emerald-700 dark:text-emerald-300">Dipaut</span>
                                <span v-else class="text-xs text-muted-foreground">Belum dipaut</span>
                            </td>
                            <td class="px-4 py-2.5 text-right align-middle">
                                <Link :href="'/employees/' + employee.id" class="inline-flex min-h-8 items-center justify-center rounded-md border border-input px-3 text-xs font-semibold hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring">Urus</Link>
                            </td>
                        </tr>
                        <tr v-if="!employees.data.length">
                            <td :colspan="canLink ? 6 : 5" class="px-4 py-10 text-center text-sm text-muted-foreground">
                                {{ filters.search ? 'Tiada padanan. Cuba ubah carian.' : 'Belum ada rekod pekerja.' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <CompactTablePagination :total="employees.total" :page="employees.current_page" :page-size="employees.per_page" :busy="loading" label="Halaman direktori pekerja" @change="visitPage($event)" />
        </section>
    </main>
</template>
