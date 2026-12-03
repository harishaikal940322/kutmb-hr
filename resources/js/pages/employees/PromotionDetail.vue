<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

type Case = { id: number; display_name: string; employee_no: string; effective_on: string; old_position: string; new_position: string; old_category: string; new_category: string; unit: string; reference: string; notes: string | null; creator: string; created_at: string; confirmer: string | null; confirmed_at: string | null; assignment_id: number | null; employee_id: number; leave_case_id: number | null; leave_state: 'PENDING' | 'NO_CHANGE' | 'LINKED' };
const props = defineProps<{ case: Case; confirmReason: string | null; canLink: boolean; canLeave: boolean }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Pekerja', href: '/employees' }, { title: 'Kenaikan Pangkat', href: '/employees/promotions' }] } });
const confirm = useForm({ acknowledged: false });
const link = useForm({});
const reason = computed(() => confirm.processing ? 'Pengesahan sedang diproses.' : props.case.confirmed_at ? 'Rekod penempatan sudah disahkan.' : props.confirmReason ?? (!confirm.acknowledged ? 'Sahkan semakan dokumen HR dahulu.' : ''));
const linkReason = computed(() => link.processing ? 'Pautan sedang disediakan.' : !props.case.confirmed_at ? 'Sahkan rekod pekerjaan dahulu.' : props.case.leave_state === 'NO_CHANGE' ? 'Tiada perubahan kadar cuti berdasarkan dasar yang disahkan.' : props.case.leave_state === 'LINKED' ? 'Kes cuti telah dipaut.' : '');
const primary = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50';
function save() { if (!reason.value) confirm.post('/employees/promotions/' + props.case.id + '/confirm', { preserveScroll: true }); }
function attach() { if (!linkReason.value && props.canLink) link.post('/employees/promotions/' + props.case.id + '/link', { preserveScroll: true }); }
</script>

<template>
    <Head title="Butiran kes kenaikan pangkat" />
    <main class="mx-auto w-full max-w-5xl space-y-4 p-4 sm:p-6">
        <header><Link href="/employees/promotions" class="text-sm font-medium text-primary hover:underline">Kembali ke senarai kes</Link><h1 class="mt-1 text-2xl font-semibold tracking-tight">Kes PK-{{ String(props.case.id).padStart(6, '0') }}</h1><p class="mt-1 text-sm">{{ props.case.display_name }} · {{ props.case.employee_no }} · {{ props.case.effective_on }}</p></header>
        <ol class="space-y-3" aria-label="Langkah proses kenaikan pangkat">
            <li class="space-y-3 rounded-xl border border-border bg-card p-4">
                <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">1. Rekod maklumat kenaikan pangkat</h2><span class="rounded-md bg-secondary px-2 py-1 text-xs font-medium text-secondary-foreground">Direkodkan</span></div>
                <p class="text-xs text-muted-foreground">HR · {{ props.case.creator }} · {{ props.case.created_at }}</p>
                <dl class="grid gap-3 rounded-lg bg-muted/40 p-3 text-sm sm:grid-cols-2"><div><dt class="text-muted-foreground">Jawatan / kategori asal</dt><dd class="font-medium">{{ props.case.old_position }} / {{ props.case.old_category }}</dd></div><div><dt class="text-muted-foreground">Jawatan / kategori baharu</dt><dd class="font-medium">{{ props.case.new_position }} / {{ props.case.new_category }}</dd></div><div><dt class="text-muted-foreground">Unit (kekal)</dt><dd>{{ props.case.unit }}</dd></div><div><dt class="text-muted-foreground">Tarikh kuat kuasa</dt><dd>{{ props.case.effective_on }}</dd></div><div><dt class="text-muted-foreground">Rujukan HR</dt><dd class="break-words">{{ props.case.reference }}</dd></div><div v-if="props.case.notes"><dt class="text-muted-foreground">Catatan</dt><dd class="break-words">{{ props.case.notes }}</dd></div></dl>
            </li>
            <li class="space-y-3 rounded-xl border border-border bg-card p-4">
                <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">2. Sahkan rekod pekerjaan</h2><span class="rounded-md bg-secondary px-2 py-1 text-xs font-medium text-secondary-foreground">{{ props.case.confirmed_at ? 'Disahkan' : 'Menunggu pengesahan' }}</span></div>
                <p class="text-sm text-muted-foreground">HR berkuasa mengesahkan bahawa keputusan kenaikan pangkat dan tarikh telah disahkan di luar kes ini. Ini bukan kelulusan kenaikan pangkat baharu.</p>
                <p v-if="props.case.confirmed_at" class="text-sm">{{ props.case.confirmer }} · {{ props.case.confirmed_at }}</p>
                <label v-else class="flex items-start gap-2 text-sm"><input v-model="confirm.acknowledged" type="checkbox" class="mt-1" :disabled="!!props.confirmReason || confirm.processing" /><span>Saya telah menyemak dokumen HR, jawatan, kategori dan tarikh kuat kuasa.</span></label>
                <button :class="primary" type="button" :disabled="!!reason" :aria-describedby="reason ? 'confirm-reason' : undefined" @click="save">Sahkan dan rekod penempatan</button>
                <p v-if="reason" id="confirm-reason" class="text-sm text-muted-foreground">{{ reason }}</p><p v-for="(error, key) in confirm.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
            </li>
            <li class="space-y-2 rounded-xl border border-border bg-card p-4">
                <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">3. Rekod penempatan baharu</h2><span class="rounded-md bg-secondary px-2 py-1 text-xs font-medium text-secondary-foreground">{{ props.case.assignment_id ? 'Direkodkan' : 'Menunggu pengesahan' }}</span></div>
                <p class="text-sm text-muted-foreground">Sistem menutup penempatan asal sehari sebelum tarikh kuat kuasa dan merekod penempatan baharu tanpa memadam sejarah. Jawatan dalam kes ialah bukti HR, bukan penetapan pegawai kelulusan.</p>
                <Link v-if="props.case.assignment_id" :href="'/employees/' + props.case.employee_id" class="text-sm font-medium text-primary hover:underline">Lihat sejarah penempatan pekerja</Link>
            </li>
            <li class="space-y-3 rounded-xl border border-border bg-card p-4">
                <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">4. Impak kepada Cuti Tahunan</h2><span class="rounded-md bg-secondary px-2 py-1 text-xs font-medium text-secondary-foreground">{{ props.case.leave_state === 'LINKED' ? 'Kes cuti dipaut' : props.case.leave_state === 'NO_CHANGE' ? 'Kadar kekal' : 'Menunggu semakan' }}</span></div>
                <p v-if="props.case.leave_state === 'NO_CHANGE'" class="text-sm text-muted-foreground">Kadar tahunan lama dan baharu yang dikonfigurasi adalah sama. Tiada top-up automatik.</p>
                <p v-else class="text-sm text-muted-foreground">Kes cuti mengurus prorata, had Tabung dan pengesahan top-up secara berasingan. Kadar belum disahkan atau kes kompleks memerlukan semakan HR; tiada kredit automatik.</p>
                <Link v-if="props.case.leave_case_id && canLeave" :href="'/leave/annual/promotions/' + props.case.leave_case_id" :class="primary">Buka kes pelarasan cuti</Link>
                <template v-else-if="canLink"><button :class="primary" type="button" :disabled="!!linkReason" @click="attach">Pautkan kes pelarasan cuti</button><p v-if="linkReason" class="text-sm text-muted-foreground">{{ linkReason }}</p></template>
                <p v-else-if="props.case.leave_state === 'PENDING'" class="text-sm text-muted-foreground">Pegawai HR dengan akses pelarasan cuti perlu memautkan kes ini.</p>
                <p v-for="(error, key) in link.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
            </li>
        </ol>
    </main>
</template>
