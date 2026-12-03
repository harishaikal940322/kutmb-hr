<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import type { AnnualAccess } from './AnnualLeaveNavigation.vue';
import { back, button, date, field, input, muted, promotionPath, type Employee, type Employment, type Page } from './promotionDisplay';
import PromotionWorkspace from './PromotionWorkspace.vue';

const props = defineProps<{ access: AnnualAccess; employee: Employee | null; employees: Page<Employee> | null; options: Employment[]; q: string; year: number; canEmployment: boolean }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }, { title: 'Pelarasan Kenaikan Pangkat', href: promotionPath }] } });

const path = promotionPath + '/create';
const search = ref(props.q);
const busy = ref(false);
const selected = ref(props.options.length === 1 ? props.options[0].effective_on : '');
const form = useForm({ employee: props.employee?.id, effective_on: '' });
const employment = computed(() => props.options.find((option) => option.effective_on === selected.value));
const effective = computed(() => employment.value?.effective_on ?? form.effective_on);
const reason = computed(() => form.processing ? 'Rekod sedang disimpan.' : !selected.value ? 'Pilih rekod pekerjaan yang telah direkodkan.' : !effective.value ? 'Tarikh kuat kuasa diperlukan.' : '');

function find(page = 1, q = search.value) {
    router.get(path, { q: q || undefined, page }, { preserveScroll: true, preserveState: true,
        onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; } });
}
function save() {
    if (reason.value) return;
    form.transform((data) => ({ ...data, effective_on: effective.value })).post(promotionPath);
}
</script>

<template>
    <PromotionWorkspace :access="access" title="Cipta kes pelarasan kenaikan pangkat">
        <header>
            <Link :href="promotionPath" :class="back">Kembali ke senarai kes</Link>
            <h1 class="text-2xl font-semibold tracking-tight">Cipta kes pelarasan kenaikan pangkat</h1>
            <p class="mt-1 text-sm text-muted-foreground">Pautkan rekod pekerjaan sedia ada. Untuk kenaikan pangkat baharu, mulakan melalui Pengurusan Perubahan dalam modul Pekerja.</p>
            <Link v-if="canEmployment" href="/employees/promotions/create" :class="back">Rekod kenaikan pangkat baharu</Link>
        </header>

        <template v-if="employees">
            <form class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-3" @submit.prevent="find()">
                <label :class="[field, 'w-full sm:max-w-md']"><span>Cari pekerja</span><input v-model="search" :class="input" type="search" maxlength="100" placeholder="Nama atau nombor pekerja" /></label>
                <button :class="button" :disabled="busy" type="submit">{{ busy ? 'Mencari…' : 'Cari' }}</button>
            </form>
            <section aria-label="Pilih pekerja" class="overflow-hidden rounded-xl border border-border bg-card">
                <div class="overflow-x-auto focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring" tabindex="0" role="region" aria-label="Jadual pilihan pekerja">
                    <table class="w-full min-w-[24rem] text-left text-sm">
                        <thead><tr><th scope="col" class="px-3 py-2">No. pekerja</th><th scope="col" class="px-3 py-2">Nama</th><th scope="col" class="px-3 py-2">Tindakan</th></tr></thead>
                        <tbody class="divide-y divide-border">
                            <tr v-for="row in employees.data" :key="row.id">
                                <th scope="row" class="px-3 py-2 font-medium">{{ row.employee_no }}</th><td class="px-3 py-2">{{ row.display_name }}</td>
                                <td class="px-3 py-1.5"><Link :href="path + '?employee=' + row.id" :class="back" :aria-label="'Pilih ' + row.display_name">Pilih</Link></td>
                            </tr>
                            <tr v-if="!employees.data.length"><td colspan="3" class="px-3 py-4 text-muted-foreground">Tiada pekerja ditemui.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination label="Halaman pilihan pekerja" :total="employees.total" :page="employees.current_page" :page-size="employees.per_page" :busy="busy" @change="find($event, q)" />
            </section>
        </template>

        <form v-else-if="employee" class="max-w-3xl space-y-4 rounded-xl border border-border bg-card p-4 sm:p-5" @submit.prevent="save">
            <div class="flex flex-wrap items-center justify-between gap-x-4">
                <div><h2 class="font-semibold">{{ employee.display_name }}</h2><p :class="muted">{{ employee.employee_no }}</p></div>
                <Link :href="path" :class="back">Tukar pekerja</Link>
            </div>
            <label :class="field">
                <span>Sumber maklumat pekerjaan</span>
                <select v-model="selected" :class="input">
                    <option value="" disabled>Pilih sumber</option>
                    <option v-for="option in options" :key="option.assignment_id" :value="option.effective_on">Rekod sedia ada · {{ date(option.effective_on) }} · {{ option.old_category }} → {{ option.new_category }}</option>

                </select>
            </label>
            <dl v-if="employment" class="grid gap-3 rounded-md bg-muted/50 p-3 text-sm sm:grid-cols-2">
                <div><dt class="font-medium">Jawatan / kategori asal</dt><dd :class="muted">{{ employment.old_position ?? 'Jawatan tidak direkod' }} / {{ employment.old_category }}</dd></div>
                <div><dt class="font-medium">Jawatan / kategori baharu</dt><dd :class="muted">{{ employment.new_position ?? 'Jawatan tidak direkod' }} / {{ employment.new_category }}</dd></div>
            </dl>
            <p v-if="!options.length" :class="muted">Tiada rekod pertukaran kategori yang sepadan. Rekodkan kenaikan pangkat dalam modul Pekerja dahulu.</p>
            <Link v-if="!options.length && canEmployment" :href="'/employees/promotions/create?employee=' + employee.id" :class="back">Mulakan kes pekerjaan untuk pekerja ini</Link>
            <p :class="muted">Pengurus HR menyemak rujukan pengesahan dan memautkan rekod pekerjaan selepas kes dibuka.</p>
            <p v-for="(error, key) in form.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
            <button :class="button" :disabled="!!reason" :aria-describedby="reason ? 'record-reason' : undefined" type="submit">Simpan draf kes</button>
            <p v-if="reason" id="record-reason" :class="muted">{{ reason }}</p>
        </form>
    </PromotionWorkspace>
</template>
