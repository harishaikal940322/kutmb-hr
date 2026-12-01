<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Reference = { id: number; code: string; name: string };
defineProps<{ units: Reference[]; categories: Reference[] }>();

const currentStep = ref(1);
const localError = ref('');
const steps = [
    { number: 1, title: 'Maklumat pekerja', description: 'Identiti asas pekerja' },
    { number: 2, title: 'Perkhidmatan', description: 'Tarikh perkhidmatan' },
    { number: 3, title: 'Penempatan', description: 'Unit dan kategori awal' },
];
const form = useForm({
    employee_no: '',
    display_name: '',
    service_start: '',
    confirmation_date: '',
    service_end: '',
    effective_from: '',
    unit_id: '',
    category_id: '',
});
const inputClass = 'h-11 w-full rounded-lg border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
const buttonClass = 'inline-flex min-h-10 items-center justify-center rounded-lg border border-input bg-background px-4 text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
const primaryClass = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-5 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function nextStep() {
    localError.value = '';
    if (currentStep.value === 1 && (!form.employee_no.trim() || !form.display_name.trim())) {
        localError.value = 'Lengkapkan nombor pekerja dan nama penuh sebelum meneruskan.';
        return;
    }
    if (currentStep.value === 2 && !form.service_start) {
        localError.value = 'Masukkan tarikh mula perkhidmatan sebelum meneruskan.';
        return;
    }
    if (currentStep.value === 3 && (!form.effective_from || !form.unit_id || !form.category_id)) {
        localError.value = 'Lengkapkan tarikh, unit dan kategori penempatan awal.';
        return;
    }
    currentStep.value = Math.min(3, currentStep.value + 1);
}
function previousStep() {
    localError.value = '';
    currentStep.value = Math.max(1, currentStep.value - 1);
}
function submit() {
    localError.value = '';
    form.post('/employees', {
        preserveScroll: true,
        onError: (errors) => {
            const keys = Object.keys(errors);
            if (keys.some((key) => ['employee_no', 'display_name'].includes(key))) currentStep.value = 1;
            else if (keys.some((key) => ['service_start', 'confirmation_date', 'service_end'].includes(key))) currentStep.value = 2;
            else currentStep.value = 3;
        },
    });
}
</script>

<template>
    <Head title="Tambah Pekerja" />
    <main class="mx-auto w-full max-w-4xl space-y-6 px-4 py-6 sm:px-6">
        <header class="space-y-2">
            <Link href="/employees" class="inline-flex items-center text-sm font-medium text-muted-foreground hover:text-foreground">← Kembali ke direktori pekerja</Link>
            <p class="pt-2 text-xs font-semibold tracking-[0.14em] text-primary uppercase">MOD-004 · Pekerja &amp; Organisasi</p>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">Tambah pekerja</h1>
            <p class="text-sm leading-6 text-muted-foreground">Lengkapkan maklumat pekerja dan penempatan awal melalui tiga langkah ringkas.</p>
        </header>

        <nav aria-label="Langkah pendaftaran pekerja" class="rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5">
            <ol class="grid gap-3 sm:grid-cols-3">
                <li v-for="step in steps" :key="step.number" class="flex items-start gap-3">
                    <span :class="['flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-semibold', currentStep === step.number ? 'bg-primary text-primary-foreground' : currentStep > step.number ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground']">{{ step.number }}</span>
                    <span class="min-w-0">
                        <span :class="['block text-sm font-semibold', currentStep === step.number ? 'text-foreground' : 'text-muted-foreground']">{{ step.title }}</span>
                        <span class="block text-xs text-muted-foreground">{{ step.description }}</span>
                    </span>
                </li>
            </ol>
            <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-muted">
                <div class="h-full rounded-full bg-primary transition-all" :style="{ width: (currentStep / 3 * 100) + '%' }"></div>
            </div>
        </nav>

        <section class="rounded-xl border border-border bg-card p-4 shadow-sm sm:p-6">
            <div class="mb-5 border-b border-border pb-4">
                <p class="text-xs font-semibold text-primary">LANGKAH {{ currentStep }} DARIPADA 3</p>
                <h2 class="mt-1 text-lg font-semibold">{{ steps[currentStep - 1].title }}</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ steps[currentStep - 1].description }}</p>
            </div>

            <p v-if="localError" role="alert" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ localError }}</p>
            <p v-if="!units.length || !categories.length" role="status" class="mb-4 rounded-lg border border-border bg-muted/40 p-3 text-sm text-muted-foreground">Unit dan kategori aktif diperlukan sebelum pekerja boleh didaftarkan. Sediakan rujukan organisasi terlebih dahulu.</p>

            <form @submit.prevent="submit">
                <div v-if="currentStep === 1" class="grid gap-4 sm:grid-cols-2">
                    <label class="grid gap-1.5 text-sm font-medium">Nombor pekerja
                        <input v-model="form.employee_no" :class="inputClass" required maxlength="64" autocomplete="off" placeholder="Contoh: KUTMB-001" />
                        <span v-if="form.errors.employee_no" class="text-xs text-destructive">{{ form.errors.employee_no }}</span>
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium">Nama penuh
                        <input v-model="form.display_name" :class="inputClass" required maxlength="255" autocomplete="name" placeholder="Nama seperti rekod rasmi" />
                        <span v-if="form.errors.display_name" class="text-xs text-destructive">{{ form.errors.display_name }}</span>
                    </label>
                </div>

                <div v-else-if="currentStep === 2" class="grid gap-4 sm:grid-cols-2">
                    <label class="grid gap-1.5 text-sm font-medium">Tarikh mula perkhidmatan
                        <input v-model="form.service_start" :class="inputClass" required type="date" />
                        <span v-if="form.errors.service_start" class="text-xs text-destructive">{{ form.errors.service_start }}</span>
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium">Tarikh pengesahan <span class="font-normal text-muted-foreground">(Pilihan)</span>
                        <input v-model="form.confirmation_date" :class="inputClass" type="date" />
                        <span v-if="form.errors.confirmation_date" class="text-xs text-destructive">{{ form.errors.confirmation_date }}</span>
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium sm:col-span-2">Tarikh tamat perkhidmatan <span class="font-normal text-muted-foreground">(Pilihan)</span>
                        <input v-model="form.service_end" :class="inputClass" type="date" />
                        <span v-if="form.errors.service_end" class="text-xs text-destructive">{{ form.errors.service_end }}</span>
                    </label>
                </div>

                <div v-else class="space-y-5">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="grid gap-1.5 text-sm font-medium sm:col-span-2">Tarikh mula penempatan
                            <input v-model="form.effective_from" :class="inputClass" required type="date" />
                            <span v-if="form.errors.effective_from" class="text-xs text-destructive">{{ form.errors.effective_from }}</span>
                        </label>
                        <label class="grid gap-1.5 text-sm font-medium">Unit
                            <select v-model="form.unit_id" :class="inputClass" required>
                                <option value="">Pilih unit</option>
                                <option v-for="unit in units" :key="unit.id" :value="String(unit.id)">{{ unit.code }} · {{ unit.name }}</option>
                            </select>
                            <span v-if="form.errors.unit_id" class="text-xs text-destructive">{{ form.errors.unit_id }}</span>
                        </label>
                        <label class="grid gap-1.5 text-sm font-medium">Kategori pekerjaan
                            <select v-model="form.category_id" :class="inputClass" required>
                                <option value="">Pilih kategori</option>
                                <option v-for="category in categories" :key="category.id" :value="String(category.id)">{{ category.code }} · {{ category.name }}</option>
                            </select>
                            <span v-if="form.errors.category_id" class="text-xs text-destructive">{{ form.errors.category_id }}</span>
                        </label>
                    </div>
                    <div class="rounded-lg border border-border bg-muted/30 p-4">
                        <p class="text-sm font-semibold">Semakan ringkas</p>
                        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                            <div><dt class="text-xs text-muted-foreground">Nama pekerja</dt><dd class="font-medium">{{ form.display_name || 'Belum diisi' }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Nombor pekerja</dt><dd class="font-mono font-medium">{{ form.employee_no || 'Belum diisi' }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Mula perkhidmatan</dt><dd class="font-medium">{{ form.service_start || 'Belum diisi' }}</dd></div>
                        </dl>
                        <p class="mt-3 text-xs leading-5 text-muted-foreground">Rekod pekerja dan penempatan awal disimpan bersama melalui proses transaksi yang sama.</p>
                    </div>
                </div>

                <footer class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
                    <button v-if="currentStep > 1" type="button" :class="buttonClass" :disabled="form.processing" @click="previousStep">Kembali</button>
                    <Link v-else href="/employees" :class="buttonClass">Batal</Link>
                    <button v-if="currentStep < 3" type="button" :class="primaryClass" @click="nextStep">Seterusnya</button>
                    <button v-else type="submit" :class="primaryClass" :disabled="form.processing || !units.length || !categories.length">{{ form.processing ? 'Menyimpan…' : 'Daftar pekerja' }}</button>
                </footer>
            </form>
        </section>
    </main>
</template>
