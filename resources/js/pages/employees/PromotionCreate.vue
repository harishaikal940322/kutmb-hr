<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Employee = { id: number; display_name: string; employee_no: string; service_start?: string; service_end?: string | null };
type Assignment = { id: number; category_id: number; effective_from: string; effective_to: string | null; unit: string; category: string };
const props = defineProps<{ employee: Employee | null; employees: { data: Employee[]; total: number; current_page: number; per_page: number } | null; assignment: Assignment | null; oldTitle: string | null; categories: { id: number; name: string }[]; q: string; today: string }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Pekerja', href: '/employees' }, { title: 'Kenaikan Pangkat', href: '/employees/promotions' }] } });
const search = ref(props.q);
const busy = ref(false);
const form = useForm({ employee: props.employee?.id, old_assignment_id: props.assignment?.id, new_category_id: '', effective_on: props.today, old_position: props.oldTitle ?? '', new_position: '', reference: '', notes: '' });
const field = 'block space-y-1 text-sm';
const input = 'block min-h-10 w-full rounded-lg border border-input bg-background px-3 py-2 text-sm';
const primary = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50';
const reason = computed(() => {
    if (form.processing) return 'Draf sedang disimpan.';
    if (!props.assignment || props.assignment.effective_to) return 'Penempatan asal yang terbuka diperlukan.';
    if (!form.new_category_id) return 'Pilih kategori baharu yang berbeza.';
    if (!form.effective_on || form.effective_on.slice(0, 4) !== props.today.slice(0, 4) || form.effective_on <= props.assignment.effective_from || (props.employee?.service_start && form.effective_on < props.employee.service_start) || (props.employee?.service_end && form.effective_on > props.employee.service_end)) return 'Pilih tarikh tahun semasa selepas tarikh mula penempatan asal dan dalam tempoh perkhidmatan.';
    if (!form.old_position.trim() || !form.new_position.trim() || !form.reference.trim()) return 'Lengkapkan jawatan asal, jawatan baharu dan rujukan HR.';
    if ([form.old_position, form.new_position, form.reference].some((value) => new TextEncoder().encode(value.trim()).length > 120)) return 'Ringkaskan jawatan atau rujukan kepada maksimum 120 bait setiap medan.';
    return '';
});
function load(page = 1, q = search.value) {
    router.get('/employees/promotions/create', { q: q || undefined, page }, { preserveState: true, preserveScroll: true, onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; } });
}
function save() {
    if (!reason.value) form.post('/employees/promotions');
}
</script>

<template>
    <Head title="Cipta kes kenaikan pangkat" />
    <main class="mx-auto w-full max-w-7xl space-y-4 p-4 sm:p-6">
        <header><Link href="/employees/promotions" class="text-sm font-medium text-primary hover:underline">Kembali ke senarai kes</Link><h1 class="mt-1 text-2xl font-semibold tracking-tight">Cipta kes kenaikan pangkat</h1><p class="mt-1 text-sm text-muted-foreground">Draf tidak mengubah penempatan atau baki cuti.</p></header>
        <template v-if="employees">
            <form class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-3" @submit.prevent="load()">
                <label :class="[field, 'w-full sm:max-w-md']">Cari pekerja<input v-model="search" :class="input" type="search" maxlength="100" placeholder="Nama atau nombor pekerja" /></label><button :class="primary" :disabled="busy" type="submit">Cari</button>
            </form>
            <section class="overflow-hidden rounded-xl border border-border bg-card">
                <div role="region" aria-label="Pilihan pekerja" tabindex="0" class="overflow-x-auto">
                    <table class="w-full min-w-[26rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">No. pekerja</th><th scope="col" class="px-3 py-2">Nama</th><th scope="col" class="px-3 py-2">Tindakan</th></tr></thead><tbody class="divide-y divide-border">
                        <tr v-for="row in employees.data" :key="row.id"><th scope="row" class="px-3 py-2">{{ row.employee_no }}</th><td class="px-3 py-2">{{ row.display_name }}</td><td class="px-3 py-2"><Link :href="'/employees/promotions/create?employee=' + row.id" class="font-medium text-primary hover:underline">Pilih</Link></td></tr><tr v-if="!employees.data.length"><td colspan="3" class="px-3 py-4 text-muted-foreground">Tiada pekerja ditemui.</td></tr>
                    </tbody></table>
                </div>
                <CompactTablePagination label="Halaman pilihan pekerja" :total="employees.total" :page="employees.current_page" :page-size="employees.per_page" :busy="busy" @change="load($event, props.q)" />
            </section>
        </template>
        <form v-else-if="employee" class="max-w-3xl space-y-5 rounded-xl border border-border bg-card p-4 sm:p-6" @submit.prevent="save">
            <div class="flex flex-wrap items-center justify-between gap-2"><div><h2 class="font-semibold">{{ employee.display_name }}</h2><p class="text-sm text-muted-foreground">{{ employee.employee_no }}</p></div><Link href="/employees/promotions/create" class="text-sm font-medium text-primary hover:underline">Tukar pekerja</Link></div>
            <section class="space-y-3 rounded-lg border border-border bg-muted/40 p-3">
                <h2 class="font-semibold">1. Penempatan asal</h2>
                <dl v-if="assignment" class="grid gap-3 text-sm sm:grid-cols-3"><div><dt class="text-muted-foreground">Unit</dt><dd class="font-medium">{{ assignment.unit }}</dd></div><div><dt class="text-muted-foreground">Kategori</dt><dd class="font-medium">{{ assignment.category }}</dd></div><div><dt class="text-muted-foreground">Tarikh mula</dt><dd class="font-medium">{{ assignment.effective_from }}</dd></div></dl>
                <p v-else class="text-sm text-muted-foreground">Penempatan asal belum tersedia.</p>
                <label :class="field">Jawatan asal *<input v-model="form.old_position" :class="input" maxlength="120" placeholder="Jawatan dalam surat atau rekod HR" required /><span class="block text-xs text-muted-foreground">Semak berdasarkan dokumen HR. Katalog jawatan umum belum tersedia.</span></label>
            </section>
            <section class="space-y-3">
                <h2 class="font-semibold">2. Maklumat kenaikan pangkat</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label :class="field">Jawatan baharu *<input v-model="form.new_position" :class="input" maxlength="120" placeholder="Contoh: Eksekutif Kanan" required /></label>
                    <label :class="field">Kategori baharu *<select v-model="form.new_category_id" :class="input" required><option value="" disabled>Pilih kategori</option><option v-for="category in categories.filter((item) => item.id !== assignment?.category_id)" :key="category.id" :value="String(category.id)">{{ category.name }}</option></select></label>
                    <label :class="field">Tarikh kuat kuasa *<input v-model="form.effective_on" :class="input" type="date" :min="today.slice(0, 4) + '-01-01'" :max="today.slice(0, 4) + '-12-31'" required /></label>
                    <label :class="field">Rujukan dokumen HR *<input v-model="form.reference" :class="input" maxlength="120" placeholder="Contoh: HR/KP/2026/001" required /></label>
                </div>
                <label :class="field">Catatan (pilihan)<textarea v-model="form.notes" :class="input" rows="3" maxlength="1000" placeholder="Maklumat tambahan daripada dokumen kenaikan pangkat." /></label>
                <p class="text-xs text-muted-foreground">Unit asal dikekalkan. Penetapan pegawai kelulusan dan permission tidak berubah secara automatik.</p>
            </section>
            <section class="space-y-2 border-t border-border pt-4 text-sm"><h2 class="font-semibold">3. Pihak yang terlibat</h2><p>HR yang mempunyai kuasa pengurusan penempatan merekod dan mengesahkan keputusan pekerjaan. Selepas pengesahan, sistem menyediakan pautan kes impak cuti jika perlu; pelarasan AL kekal di bawah kawalan maker-checker.</p></section>
            <p v-for="(error, key) in form.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
            <button :class="primary" :disabled="!!reason" type="submit" :aria-describedby="reason ? 'draft-reason' : undefined">Simpan draf kes</button>
            <p v-if="reason" id="draft-reason" class="text-sm text-muted-foreground">{{ reason }}</p>
        </form>
    </main>
</template>
