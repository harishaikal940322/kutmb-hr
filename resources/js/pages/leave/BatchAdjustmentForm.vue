<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Employee = { id: number; employee_no: string; display_name: string };
type Target = { employee_id: number; employee_no: string; display_name: string; before: number; pending: number; after: number };
type Excluded = { employee_id: number; employee_no: string; display_name: string; error: string };
type Preview = { eligible: Target[]; excluded: Excluded[]; token: string; can_submit: boolean };
const props = defineProps<{ mode: 'SELECTED' | 'ALL'; year: number; employees: Employee[] }>();
const emit = defineEmits<{ submitted: [] }>();
const path = '/leave/annual/adjustments/batches';
const form = useForm({ mode: props.mode, employees: [] as number[], leave_year: props.year, bucket: 'AL',
    source_year: props.year, units: 0, reason: '', evidence_reference: '', preview_token: '', key: '' });
const amount = ref<number | string>('');
const search = ref('');
const employeePage = ref(1);
const previewPage = ref(1);
const excludedPage = ref(1);
const preview = ref<Preview | null>(null);
const loading = ref(false);
const error = ref('');
const size = 10;
const field = 'block min-w-0 space-y-1 text-sm font-medium';
const input = 'block min-h-10 w-full rounded-md border border-input bg-background px-3 py-1.5 text-sm focus-visible:ring-2 focus-visible:ring-ring';
const button = 'min-h-10 rounded-md bg-primary px-4 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const filtered = computed(() => {
    const q = search.value.trim().toLocaleLowerCase();
    return props.employees.filter(e => (e.employee_no + ' ' + e.display_name).toLocaleLowerCase().includes(q));
});
const shown = computed(() => filtered.value.slice((employeePage.value - 1) * size, employeePage.value * size));
watch(search, () => { employeePage.value = 1; });
const payload = computed(() => ({ mode: props.mode, employees: props.mode === 'ALL' ? [] : [...form.employees].sort((a,b) => a-b),
    leave_year: props.year, bucket: form.bucket, source_year: form.bucket === 'TABUNG' ? form.source_year : null,
    units: Number(amount.value) * 2, reason: form.reason, evidence_reference: form.evidence_reference }));
const signature = computed(() => JSON.stringify(payload.value));
watch(signature, () => { preview.value = null; form.preview_token = ''; form.key = ''; error.value = ''; });
const valid = computed(() => Number.isInteger(payload.value.units) && payload.value.units !== 0 && Math.abs(payload.value.units) <= 100000
    && !!form.reason.trim() && !!form.evidence_reference.trim() && (props.mode === 'ALL' || form.employees.length > 0));
function days(units: number) { return (units / 2).toLocaleString('ms-MY', { maximumFractionDigits: 1 }) + ' hari'; }
function selectVisible() { form.employees = [...new Set([...form.employees, ...shown.value.map(e => e.id)])]; }
async function review() {
    if (!valid.value || loading.value || form.processing) return;
    const requested = signature.value;
    loading.value = true; error.value = ''; preview.value = null; form.preview_token = '';
    try {
        const cookie = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='));
        const token = cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
        const response = await fetch(path + '/preview', { method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-XSRF-TOKEN': token } : {}), ...(csrf && !token ? { 'X-CSRF-TOKEN': csrf } : {}) },
            body: requested });
        const data = await response.json();
        if (signature.value !== requested) return;
        if (!response.ok) {
            error.value = (Object.values(data.errors ?? {}).flat().join(' ') || data.message || 'Pratonton gagal.');
            return;
        }
        preview.value = data as Preview; form.preview_token = data.token; form.key = crypto.randomUUID();
        previewPage.value = 1; excludedPage.value = 1;
    } catch {
        if (signature.value === requested) error.value = 'Pratonton gagal. Semak sambungan dan cuba lagi.';
    } finally { loading.value = false; }
}
function send() {
    if (!preview.value?.can_submit || !valid.value || loading.value || form.processing) return;
    form.units = payload.value.units;
    form.post(path, { preserveScroll: true, onSuccess: () => { form.reset(); amount.value = ''; preview.value = null; emit('submitted'); },
        onError: () => { error.value = 'Permohonan tidak disimpan. Semak ralat atau sediakan pratonton baharu.'; } });
}
</script>
<template>
    <form class="space-y-4 rounded-xl border border-border bg-card p-3 sm:p-4" @submit.prevent="send">
        <p class="text-sm text-muted-foreground">{{ mode === 'ALL' ? 'Semua pekerja aktif yang layak ditentukan oleh sistem. Pengecualian dipaparkan sebelum dihantar.' : 'Pilih seorang atau ramai pekerja. Pilihan dikekalkan merentas halaman carian.' }}</p>
        <div v-if="mode === 'SELECTED'" class="space-y-2">
            <label :class="field">Cari pekerja<input v-model="search" :class="input" placeholder="Nama atau nombor pekerja" /></label>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <span class="font-medium">{{ form.employees.length }} dipilih</span>
                <button type="button" class="rounded border border-input px-2 py-1" @click="selectVisible">Pilih halaman ini</button>
                <button type="button" class="rounded border border-input px-2 py-1" @click="form.employees = []">Kosongkan pilihan</button>
            </div>
            <div class="rounded-md border border-border">
                <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Pilihan pekerja">
                    <table class="w-full min-w-[320px] text-left text-sm">
                        <thead class="bg-table-header text-table-header-foreground"><tr><th class="px-3 py-2">Pilih</th><th class="px-3 py-2">No. pekerja</th><th class="px-3 py-2">Nama</th></tr></thead>
                        <tbody class="divide-y divide-border">
                            <tr v-for="e in shown" :key="e.id"><td class="px-3 py-2"><input v-model="form.employees" type="checkbox" :value="e.id" :aria-label="'Pilih ' + e.display_name" class="accent-primary" /></td><td class="px-3 py-2">{{ e.employee_no }}</td><td class="px-3 py-2">{{ e.display_name }}</td></tr>
                            <tr v-if="!shown.length"><td colspan="3" class="px-3 py-3 text-muted-foreground">Tiada pekerja ditemui.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination :total="filtered.length" :page="employeePage" :page-size="size" label="Halaman pilihan pekerja" @change="employeePage = $event" />
            </div>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <label :class="field">Akaun<select v-model="form.bucket" :class="input"><option value="AL">Cuti Tahunan</option><option value="TABUNG">Tabung Cuti</option></select></label>
            <label :class="field">Perubahan setiap pekerja (hari, +/−)<input v-model.number="amount" type="number" step="0.5" min="-50000" max="50000" required :class="input" /></label>
            <label :class="field">Tahun akaun<input :value="year" readonly :class="input" /></label>
            <label v-if="form.bucket === 'TABUNG'" :class="field">Tahun sumber<input v-model.number="form.source_year" type="number" min="1900" :max="year" required :class="input" /></label>
            <label :class="field">Rujukan bukti<input v-model="form.evidence_reference" required maxlength="120" :class="input" /></label>
        </div>
        <label :class="field">Sebab pelarasan<textarea v-model="form.reason" rows="2" required maxlength="1000" :class="input" /></label>
        <button type="button" :class="button" :disabled="!valid || loading || form.processing" @click="review">{{ loading ? 'Menyemak…' : 'Pratonton pelarasan' }}</button>
        <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
        <p v-for="(message, key) in form.errors" :key="key" role="alert" class="text-sm text-destructive">{{ message }}</p>
        <div v-if="preview" class="space-y-3 border-t border-border pt-3">
            <div class="grid gap-2 sm:grid-cols-3">
                <div class="rounded-md border border-border p-3"><p class="text-xs text-muted-foreground">Penerima</p><p class="text-xl font-semibold">{{ preview.eligible.length }}</p></div>
                <div class="rounded-md border border-border p-3"><p class="text-xs text-muted-foreground">Dikecualikan</p><p class="text-xl font-semibold">{{ preview.excluded.length }}</p></div>
                <div class="rounded-md border border-border p-3"><p class="text-xs text-muted-foreground">Jumlah perubahan</p><p class="text-xl font-semibold">{{ days(payload.units * preview.eligible.length) }}</p></div>
            </div>
            <div class="rounded-md border border-border">
                <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Pratonton baki">
                    <table class="w-full min-w-[500px] text-left text-sm">
                        <thead class="bg-table-header text-table-header-foreground"><tr><th class="px-3 py-2">Pekerja</th><th class="px-3 py-2">Baki asal</th><th class="px-3 py-2">Tempahan</th><th class="px-3 py-2">Baki baharu</th></tr></thead>
                        <tbody class="divide-y divide-border">
                            <tr v-for="row in preview.eligible.slice((previewPage-1)*size, previewPage*size)" :key="row.employee_id"><td class="px-3 py-2">{{ row.display_name }}<span class="block text-xs text-muted-foreground">{{ row.employee_no }}</span></td><td class="px-3 py-2">{{ days(row.before) }}</td><td class="px-3 py-2">{{ days(row.pending) }}</td><td class="px-3 py-2 font-medium">{{ days(row.after) }}</td></tr>
                            <tr v-if="!preview.eligible.length"><td colspan="4" class="px-3 py-3 text-muted-foreground">Tiada penerima layak.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination :total="preview.eligible.length" :page="previewPage" :page-size="size" label="Halaman pratonton" @change="previewPage = $event" />
            </div>
            <div v-if="preview.excluded.length" class="rounded-md border border-border">
                <p class="px-3 py-2 text-sm font-semibold">Pekerja dikecualikan</p>
                <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Pengecualian pekerja">
                    <table class="w-full min-w-[420px] text-left text-sm"><thead class="bg-table-header text-table-header-foreground"><tr><th class="px-3 py-2">Pekerja</th><th class="px-3 py-2">Sebab</th></tr></thead>
                        <tbody class="divide-y divide-border"><tr v-for="row in preview.excluded.slice((excludedPage-1)*size,excludedPage*size)" :key="row.employee_id"><td class="px-3 py-2">{{ row.display_name }}<span class="block text-xs text-muted-foreground">{{ row.employee_no }}</span></td><td class="px-3 py-2">{{ row.error }}</td></tr></tbody>
                    </table>
                </div>
                <CompactTablePagination :total="preview.excluded.length" :page="excludedPage" :page-size="size" label="Halaman pengecualian" @change="excludedPage = $event" />
            </div>
            <p class="text-sm text-muted-foreground">{{ preview.can_submit ? 'Semak senarai di atas. Baki hanya berubah selepas satu kelulusan batch.' : 'Betulkan pilihan atau amaun sebelum menghantar.' }}</p>
            <button type="submit" :class="button" :disabled="!preview.can_submit || form.processing || loading">Hantar untuk semakan</button>
        </div>
    </form>
</template>
