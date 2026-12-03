<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

export type CorrectionPolicyPage = {
    data: { id: number; effective_from: string; working_days: number; cutoff_time: string; reminder_days_before: number; reference: string; actor: string; created_at: string; activated_at: string | null; activation_reference: string | null }[];
    current_page: number; per_page: number; total: number;
};
const props = defineProps<{ policies: CorrectionPolicyPage; today: string; latestEffective: string | null; canConfigure: boolean }>();
const form = useForm({ effective_from: props.today, working_days: 5, cutoff_time: '17:00', reminder_days_before: 1, reference: '' });
const busy = ref(false);
const activating = ref<number|null>(null);
const activation = useForm({ acknowledged:false, reference:'' });
function openActivation(id:number) { activating.value=id; activation.reset(); activation.clearErrors(); }
function activate(id:number) { if (activation.acknowledged && activation.reference.trim()) activation.post('/leave/policy-drafts/correction-deadline/'+id+'/activate',{preserveScroll:true,onSuccess:()=>{activating.value=null;activation.reset();}}); }
const field = 'grid gap-1 text-sm';
const input = 'min-h-10 w-full rounded-lg border border-input bg-background px-3 py-2 text-sm';
const reason = computed(() => {
    if (form.processing) return 'Sedang merekodkan konfigurasi.';
    if (!form.effective_from || form.effective_from < props.today || (props.latestEffective && form.effective_from <= props.latestEffective)) return 'Pilih tarikh hari ini atau selepasnya, dan selepas versi terakhir.';
    if (!Number.isInteger(Number(form.working_days)) || Number(form.working_days) < 2 || Number(form.working_days) > 365) return 'Masukkan 2 hingga 365 hari bekerja.';
    if (!form.cutoff_time) return 'Pilih waktu akhir.';
    if (!Number.isInteger(Number(form.reminder_days_before)) || Number(form.reminder_days_before) < 1 || Number(form.reminder_days_before) >= Number(form.working_days)) return 'Peringatan mesti sekurang-kurangnya satu hari sebelum tarikh akhir dan kurang daripada tempoh pembetulan.';
    if (!form.reference.trim() || new TextEncoder().encode(form.reference.trim()).length > 120) return 'Masukkan rujukan atau sebab konfigurasi (maksimum 120 bait).';
    return '';
});
function save() {
    if (!reason.value && props.canConfigure) form.post('/leave/policy-drafts/correction-deadline', { preserveScroll: true, onSuccess: () => form.reset('reference') });
}
function pageTo(page: number) {
    router.get('/leave/policy-drafts', { correction_page: page }, { preserveState: true, preserveScroll: true, onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; } });
}
</script>

<template>
    <section class="space-y-4 rounded-xl border border-border bg-card p-4 sm:p-5" aria-labelledby="correction-policy-title">
        <header>
            <h2 id="correction-policy-title" class="text-lg font-semibold">Tempoh pembetulan permohonan</h2>
            <p class="mt-1 text-sm text-muted-foreground">CT-DEC-025 menetapkan lima hari bekerja sebagai konfigurasi awal. Hari pertama selepas pemulangan, cutoff 17:00 dan peringatan satu hari bekerja sebelum tamat ialah cadangan untuk pengesahan HR.</p>
        </header>
        <div class="grid gap-3 rounded-lg bg-muted/40 p-3 text-sm sm:grid-cols-3">
            <div><p class="text-muted-foreground">Tempoh awal</p><p class="font-semibold">5 hari bekerja</p></div>
            <div><p class="text-muted-foreground">Kaedah cadangan</p><p class="font-semibold">Hari bekerja berikutnya</p></div>
            <div><p class="text-muted-foreground">Automasi</p><p class="font-semibold">Mengikut versi yang disahkan</p></div>
        </div>
        <form v-if="canConfigure" class="space-y-3 border-t border-border pt-4" @submit.prevent="save">
            <h3 class="text-sm font-semibold">Rekod versi konfigurasi cadangan</h3>
            <div class="grid gap-3 sm:grid-cols-2">
                <label :class="field">Tarikh kuat kuasa<input v-model="form.effective_from" type="date" :min="today" :class="input" required /></label>
                <label :class="field">Tempoh (hari bekerja)<input v-model.number="form.working_days" type="number" min="2" max="365" :class="input" required /></label>
                <label :class="field">Waktu akhir (MYT)<input v-model="form.cutoff_time" type="time" :class="input" required /></label>
                <label :class="field">Peringatan (hari bekerja sebelum tamat)<input v-model.number="form.reminder_days_before" type="number" min="1" :max="Number(form.working_days) - 1" :class="input" required /></label>
            </div>
            <label :class="field">Rujukan / sebab konfigurasi<input v-model="form.reference" :class="input" maxlength="120" placeholder="Contoh: Semakan dasar HR atau rujukan memo" required /></label>
            <p class="text-xs text-muted-foreground">Versi baharu hanya digunakan untuk cadangan tarikh bagi pemulangan baharu. Rekod lama tidak dikira semula. Simpan sebagai cadangan dahulu. Pengaktifan berasingan memerlukan rujukan keputusan HR dan hanya terpakai kepada pemulangan baharu.</p>
            <p v-for="(error, key) in form.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
            <button type="submit" :disabled="!!reason" class="min-h-10 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50">Simpan versi cadangan</button>
            <p v-if="reason" class="text-xs text-muted-foreground">{{ reason }}</p>
        </form>
        <div class="overflow-hidden rounded-lg border border-border">
            <div tabindex="0" role="region" aria-label="Sejarah konfigurasi pembetulan" class="overflow-x-auto">
                <table class="w-full min-w-[40rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Kuat kuasa</th><th scope="col" class="px-3 py-2">Tempoh</th><th scope="col" class="px-3 py-2">Cutoff / peringatan</th><th scope="col" class="px-3 py-2">Rujukan</th><th scope="col" class="px-3 py-2">Direkod oleh</th><th scope="col" class="px-3 py-2">Pengaktifan</th></tr></thead><tbody class="divide-y divide-border">
                    <template v-for="row in policies.data" :key="row.id"><tr><th scope="row" class="px-3 py-2 font-medium">{{ row.effective_from }}</th><td class="px-3 py-2">{{ row.working_days }} hari</td><td class="px-3 py-2">{{ row.cutoff_time.slice(0, 5) }} / {{ row.reminder_days_before }} hari</td><td class="px-3 py-2 break-words">{{ row.reference }}</td><td class="px-3 py-2">{{ row.actor }}<span class="block text-xs text-muted-foreground">{{ row.created_at }}</span></td><td class="px-3 py-2"><span v-if="row.activated_at">Disahkan · {{ row.activated_at }}</span><template v-else-if="canConfigure"><button type="button" :disabled="row.effective_from !== latestEffective || row.effective_from < today || activation.processing" class="text-primary disabled:opacity-50" @click="openActivation(row.id)">Aktifkan versi</button><p v-if="row.effective_from !== latestEffective || row.effective_from < today" class="text-xs text-muted-foreground">Versi terkini dengan tarikh sah diperlukan.</p></template><span v-else>Cadangan</span></td></tr><tr v-if="activating===row.id && !row.activated_at"><td colspan="6" class="space-y-2 p-4"><label class="flex items-start gap-2"><input v-model="activation.acknowledged" type="checkbox" />Saya mengesahkan ketetapan HR tentang hari pertama, waktu akhir dan peringatan; pengaktifan ini untuk pembangunan sahaja.</label><label :class="field">Rujukan pengesahan HR<input v-model="activation.reference" :class="input" maxlength="120" placeholder="Rujukan keputusan HR" /></label><p v-for="(error,key) in activation.errors" :key="key" role="alert" class="text-destructive">{{ error }}</p><button type="button" :disabled="!activation.acknowledged || !activation.reference.trim() || activation.processing" class="min-h-10 rounded-lg bg-primary px-4 text-primary-foreground disabled:opacity-50" @click="activate(row.id)">Sahkan & aktifkan</button><p v-if="!activation.acknowledged || !activation.reference.trim()" class="text-xs text-muted-foreground">Pengesahan dan rujukan diperlukan.</p></td></tr></template>
                    <tr v-if="!policies.data.length"><td colspan="6" class="px-3 py-3 text-muted-foreground">Belum ada versi cadangan HR. Nilai awal simulasi ialah lima hari bekerja.</td></tr>
                </tbody></table>
            </div>
            <CompactTablePagination label="Halaman sejarah konfigurasi" :total="policies.total" :page="policies.current_page" :page-size="policies.per_page" :busy="busy" @change="pageTo" />
        </div>
    </section>
</template>
