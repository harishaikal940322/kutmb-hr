<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AccountLinkForm from './AccountLinkForm.vue';
import AssignmentForm from './AssignmentForm.vue';
import EmployeeEditForm from './EmployeeEditForm.vue';

type Reference = { id: number; code: string; name: string };
type Employee = {
    id: number;
    employee_no: string;
    display_name: string;
    service_start: string;
    confirmation_date: string | null;
    service_end: string | null;
    user_id?: number | null;
};
type Assignment = {
    id: number;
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
    employee: Employee;
    today: string;
    assignments: Paginator<Assignment>;
    canEdit: boolean;
    canAssign: boolean;
    canLink: boolean;
    units: Reference[];
    categories: Reference[];
    accounts: { id: number; username: string }[];
}>();
const loading = ref(false);
const buttonClass = 'inline-flex min-h-9 items-center justify-center rounded-lg border border-input px-3 text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring';
function visitAssignmentPage(page: number) {
    router.get('/employees/' + props.employee.id, { assignment_page: page }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}
function serviceStatus() {
    if (props.employee.service_start > props.today) return { label: 'Belum mula', class: 'bg-sky-500/10 text-sky-700 dark:text-sky-300' };
    if (props.employee.service_end && props.employee.service_end < props.today) return { label: 'Tamat', class: 'bg-muted text-muted-foreground' };
    return { label: 'Aktif', class: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' };
}
function assignmentStatus(assignment: Assignment) {
    if (assignment.effective_from > props.today) return { label: 'Akan datang', class: 'bg-sky-500/10 text-sky-700 dark:text-sky-300' };
    if (assignment.effective_to && assignment.effective_to < props.today) return { label: 'Tamat', class: 'bg-muted text-muted-foreground' };
    return { label: 'Semasa', class: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' };
}
function formatDate(value: string | null) {
    if (!value) return '—';
    return new Intl.DateTimeFormat('ms-MY', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(new Date(value + 'T00:00:00'));
}
</script>

<template>
    <Head :title="'Pekerja · ' + employee.display_name" />
    <main class="mx-auto w-full max-w-6xl min-w-0 space-y-6 px-4 py-6 sm:px-6">
        <header class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <Link href="/employees" class="inline-flex items-center text-sm font-medium text-muted-foreground hover:text-foreground">← Kembali ke direktori pekerja</Link>
                <Link v-if="canAssign" :href="'/employees/promotions/create?employee=' + employee.id" class="inline-flex min-h-9 items-center rounded-md border border-input px-3 text-sm font-semibold hover:bg-muted">Urus kenaikan pangkat</Link>
            </div>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs font-semibold tracking-[0.14em] text-primary uppercase">MOD-004 · PROFIL PEKERJA</p>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight sm:text-3xl">{{ employee.display_name }}</h1>
                    <p class="mt-1 font-mono text-sm text-muted-foreground">{{ employee.employee_no }}</p>
                </div>
                <span :class="['inline-flex rounded-full px-3 py-1.5 text-xs font-semibold', serviceStatus().class]">{{ serviceStatus().label }}</span>
            </div>
        </header>

        <section class="rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5" aria-labelledby="employee-summary">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="employee-summary" class="font-semibold">Maklumat perkhidmatan</h2>
                <span class="text-xs text-muted-foreground">Rekod asas pekerja</span>
            </div>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-xs text-muted-foreground">Nombor pekerja</dt><dd class="mt-1 text-sm font-medium">{{ employee.employee_no }}</dd></div>
                <div><dt class="text-xs text-muted-foreground">Mula perkhidmatan</dt><dd class="mt-1 text-sm font-medium">{{ formatDate(employee.service_start) }}</dd></div>
                <div><dt class="text-xs text-muted-foreground">Tarikh pengesahan</dt><dd class="mt-1 text-sm font-medium">{{ formatDate(employee.confirmation_date) }}</dd></div>
                <div><dt class="text-xs text-muted-foreground">Tarikh tamat</dt><dd class="mt-1 text-sm font-medium">{{ formatDate(employee.service_end) }}</dd></div>
            </dl>
        </section>

        <section v-if="canEdit || canAssign || canLink" class="space-y-3" aria-labelledby="employee-actions">
            <div>
                <h2 id="employee-actions" class="font-semibold">Pengurusan rekod</h2>
                <p class="text-sm text-muted-foreground">Pilih tindakan yang diperlukan. Setiap panel dibuka secara berasingan.</p>
            </div>

            <div class="space-y-2">
                <details v-if="canEdit" class="group overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                    <summary class="flex min-h-[4.25rem] cursor-pointer list-none items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/30 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-bold tracking-wide text-primary">PR</span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-foreground">Sunting maklumat pekerja</span>
                                <span class="mt-0.5 block text-xs leading-5 text-muted-foreground">Kemaskini identiti dan tarikh perkhidmatan pekerja.</span>
                            </span>
                        </span>
                        <svg class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m6 9 6 6 6-6" />
                        </svg>
                    </summary>
                    <div class="border-t border-border bg-muted/10 px-4 py-4 sm:px-5">
                        <EmployeeEditForm :employee="employee" />
                    </div>
                </details>

                <details v-if="canAssign" class="group overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                    <summary class="flex min-h-[4.25rem] cursor-pointer list-none items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/30 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-bold tracking-wide text-primary">PN</span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-foreground">Rekod penempatan baharu</span>
                                <span class="mt-0.5 block text-xs leading-5 text-muted-foreground">Tambah penempatan biasa mengikut tarikh kuat kuasa. Untuk kenaikan pangkat, gunakan Urus kenaikan pangkat di atas.</span>
                            </span>
                        </span>
                        <svg class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m6 9 6 6 6-6" />
                        </svg>
                    </summary>
                    <div class="border-t border-border bg-muted/10 px-4 py-4 sm:px-5">
                        <AssignmentForm :employee-id="employee.id" :units="units" :categories="categories" />
                    </div>
                </details>

                <details v-if="canLink" class="group overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                    <summary class="flex min-h-[4.25rem] cursor-pointer list-none items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/30 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-bold tracking-wide text-primary">AK</span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-foreground">Pautan akaun pengguna</span>
                                <span class="mt-0.5 block text-xs leading-5 text-muted-foreground">Paut atau nyahpaut akaun sistem kepada rekod pekerja.</span>
                            </span>
                        </span>
                        <svg class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m6 9 6 6 6-6" />
                        </svg>
                    </summary>
                    <div class="border-t border-border bg-muted/10 px-4 py-4 sm:px-5">
                        <AccountLinkForm :employee-id="employee.id" :linked-user-id="employee.user_id ?? null" :accounts="accounts" />
                    </div>
                </details>
            </div>
        </section>

        <section class="overflow-hidden rounded-xl border border-border bg-card shadow-sm" :aria-busy="loading" aria-labelledby="assignment-history-heading">
            <header class="border-b border-border px-4 py-3">
                <h2 id="assignment-history-heading" class="font-semibold">Sejarah penempatan</h2>
                <p class="text-sm text-muted-foreground">{{ assignments.total }} rekod penempatan</p>
            </header>
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Jadual sejarah penempatan">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead class="bg-table-header text-xs text-table-header-foreground">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Unit</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Kategori</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold whitespace-nowrap">Tarikh mula</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold whitespace-nowrap">Tarikh tamat</th>
                            <th scope="col" class="px-4 py-2.5 font-semibold">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="assignment in assignments.data" :key="assignment.id" class="border-t border-border hover:bg-muted/20">
                            <td class="px-4 py-2.5 font-medium">{{ assignment.unit_name }}</td>
                            <td class="px-4 py-2.5">{{ assignment.category_name }}</td>
                            <td class="px-4 py-2.5 whitespace-nowrap">{{ formatDate(assignment.effective_from) }}</td>
                            <td class="px-4 py-2.5 whitespace-nowrap">{{ formatDate(assignment.effective_to) }}</td>
                            <td class="px-4 py-2.5"><span :class="['inline-flex rounded-full px-2.5 py-1 text-xs font-semibold', assignmentStatus(assignment).class]">{{ assignmentStatus(assignment).label }}</span></td>
                        </tr>
                        <tr v-if="!assignments.data.length">
                            <td colspan="5" class="px-4 py-10 text-center text-sm text-muted-foreground">Belum ada sejarah penempatan.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <CompactTablePagination :total="assignments.total" :page="assignments.current_page" :page-size="assignments.per_page" :busy="loading" label="Halaman sejarah penempatan" @change="visitAssignmentPage" />
        </section>
        <div class="flex justify-start">
            <Link href="/employees" :class="buttonClass">Kembali ke direktori</Link>
        </div>
    </main>
</template>
