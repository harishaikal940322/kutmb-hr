<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { computed, ref } from 'vue';
type Policy = { id:number; effective_from:string; day_basis:string; first_days:number; repeat_days:number|null; max_notices:number; reference:string; created_at:string };
export type ReminderPolicyPage = {data:Policy[];total:number;current_page:number;per_page:number};
const props = defineProps<{policies:ReminderPolicyPage;today:string;enabled:boolean;canConfigure:boolean}>();
const expanded = ref(false);
const busy = ref(false);
const form = useForm({ effective_from:'', day_basis:'', first_days:'', repeat_days:'', max_notices:'', reference:'', acknowledge:false });
const disabledReason = computed(() => {
    if (!form.effective_from || form.effective_from < props.today || !form.day_basis || !form.first_days || !form.max_notices) return 'Lengkapkan tarikh dan semua aturan.';
    if (Number(form.max_notices)>1 && !form.repeat_days) return 'Tetapkan jarak peringatan ulangan.';
    if (Number(form.max_notices)===1 && form.repeat_days) return 'Kosongkan jarak ulangan untuk satu peringatan.';
    if (!form.reference.trim() || !form.acknowledge) return 'Rujukan dan pengesahan HR diperlukan.';
    return '';
});
function save() {
    if (disabledReason.value || form.processing) return;
    form.post('/leave/policy-drafts/pending-reminder', {preserveScroll:true,onSuccess:()=>{form.reset();expanded.value=false;}});
}
function load(page:number) {
    router.get('/leave/policy-drafts', {...Object.fromEntries(new URLSearchParams(window.location.search)),reminder_page:page}, {preserveScroll:true,onStart:()=>busy.value=true,onFinish:()=>busy.value=false});
}
</script>
<template>
    <section id="pending-reminders" class="space-y-3 rounded-xl border border-border bg-card p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div><h2 class="text-lg font-semibold">Peringatan permohonan pending</h2><p class="text-sm text-muted-foreground">CT-DEC-054 · Peringatan in-app kepada pegawai peringkat semasa.</p></div>
            <button v-if="canConfigure" type="button" class="rounded-lg border border-input px-3 py-2 text-sm font-medium" @click="expanded=!expanded">{{ expanded?'Tutup borang':'Konfigurasi baharu' }}</button>
        </div>
        <p class="text-sm text-muted-foreground">{{ enabled?'Runner dibenarkan dalam pembangunan; hanya konfigurasi disahkan digunakan.':'Runner automatik belum diaktifkan.' }} Tiada polisi lalai. Tiada perubahan status, hierarki atau baki.</p>
        <form v-if="canConfigure && expanded" class="grid gap-3 rounded-lg border border-border p-3 sm:grid-cols-2" @submit.prevent="save">
            <label class="grid gap-1 text-sm">Tarikh kuat kuasa<input v-model="form.effective_from" type="date" :min="today" class="rounded-lg border border-input bg-background p-2" /></label>
            <label class="grid gap-1 text-sm">Asas kiraan<select v-model="form.day_basis" class="rounded-lg border border-input bg-background p-2"><option value="">Pilih</option><option value="CALENDAR">Hari kalendar</option><option value="WORKING">Hari bekerja</option></select></label>
            <label class="grid gap-1 text-sm">Peringatan pertama (hari)<input v-model="form.first_days" type="number" min="1" max="365" class="rounded-lg border border-input bg-background p-2" /></label>
            <label class="grid gap-1 text-sm">Maksimum per peringkat<input v-model="form.max_notices" type="number" min="1" max="100" class="rounded-lg border border-input bg-background p-2" /></label>
            <label class="grid gap-1 text-sm">Jarak ulangan (hari, jika lebih satu)<input v-model="form.repeat_days" type="number" min="1" max="365" class="rounded-lg border border-input bg-background p-2" /></label>
            <label class="grid gap-1 text-sm">Rujukan pengesahan HR<input v-model="form.reference" maxlength="120" class="rounded-lg border border-input bg-background p-2" /></label>
            <p class="text-xs text-muted-foreground sm:col-span-2">Kiraan bermula pada tarikh berikutnya selepas revision pertama atau tindakan peringkat terdahulu. Ulangan dikira selepas tarikh penghantaran terakhir. Peringatan hanya bagi peringkat bermula pada atau selepas tarikh kuat kuasa. Saluran: in-app sahaja. Gunakan hanya jika HR mengesahkan semua aturan ini.</p>
            <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="form.acknowledge" type="checkbox" /> Saya mengesahkan rujukan HR dan semua parameter termasuk kaedah kiraan dan saluran.</label>
            <p v-for="error in form.errors" :key="error" class="text-sm text-destructive sm:col-span-2" role="alert">{{ error }}</p>
            <div class="sm:col-span-2"><button type="submit" :disabled="!!disabledReason || form.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground disabled:opacity-50">{{ form.processing?'Menyimpan…':'Simpan konfigurasi disahkan' }}</button><p v-if="disabledReason" class="mt-1 text-xs text-muted-foreground">{{ disabledReason }}</p></div>
        </form>
        <div class="overflow-hidden rounded-lg border border-border">
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Versi polisi peringatan">
                <table class="w-full min-w-[38rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Kuat kuasa</th><th scope="col" class="px-3 py-2">Asas</th><th scope="col" class="px-3 py-2">Pertama</th><th scope="col" class="px-3 py-2">Ulangan</th><th scope="col" class="px-3 py-2">Maksimum</th><th scope="col" class="px-3 py-2">Rujukan</th></tr></thead><tbody class="divide-y divide-border">
                    <tr v-for="row in policies.data" :key="row.id"><td class="px-3 py-2">{{ row.effective_from }}</td><td class="px-3 py-2">{{ row.day_basis==='WORKING'?'Hari bekerja':'Hari kalendar' }}</td><td class="px-3 py-2">{{ row.first_days }}</td><td class="px-3 py-2">{{ row.repeat_days ?? 'Tiada' }}</td><td class="px-3 py-2">{{ row.max_notices }}</td><td class="px-3 py-2">{{ row.reference }}</td></tr>
                    <tr v-if="!policies.data.length"><td colspan="6" class="px-3 py-4 text-muted-foreground">Tiada konfigurasi disahkan. Tiada peringatan akan dihantar.</td></tr>
                </tbody></table>
            </div>
            <CompactTablePagination label="Halaman konfigurasi peringatan" :total="policies.total" :page="policies.current_page" :page-size="policies.per_page" :busy="busy" @change="load" />
        </div>
    </section>
</template>
