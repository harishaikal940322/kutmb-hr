<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';

type Review = { id:number; key:string; kind:string; reason:string; status:string; original_status:string; current_status:string;
    before_units:number; proposed_units:number|null; affected_dates:string[]; slots:{id:number;leave_date:string;session_code:string;status:string;allocation_bucket:string|null;source_year:number|null}[];
    actions:{action:string;reference:string;note:string;created_at:string}[]; can_act:boolean; can_close_terminal:boolean; can_retain:boolean };
const props = defineProps<{versionId:number}>();
const rows = ref<Review[]>([]);
const total = ref(0);
const page = ref(1);
const busy = ref(false);
const error = ref('');
const selected = ref<number|null>(null);
let controller:AbortController|undefined;
const form = useForm({action:'REFER',reference:'',note:'',operation_key:''});
const kinds:Record<string,string> = {APPROVED_REVIEW:'Semakan AL diluluskan',APPROVED_INCREASE:'Penambahan sesi AL',CANCELLATION_PENDING:'Pembatalan belum muktamad',EL_REVIEW:'Semakan EL',DRAFT_RECALC:'Draf dikira semula'};
const states:Record<string,string> = {OPEN:'Perlu tindakan',REFERRED:'Dirujuk',CLOSED:'Selesai',INFORMATIONAL:'Makluman'};
const actions:Record<string,string> = {REFER:'Rekod rujukan tindakan',CLOSE_TERMINAL:'Tutup selepas permohonan terminal',RETAIN_ORIGINAL:'Kekalkan kelulusan asal tanpa debit'};
async function load(next=1) {
    controller?.abort();
    const current=new AbortController(); controller=current; busy.value=true; error.value='';
    try {
        const response=await fetch('/leave/calendar-drafts/'+props.versionId+'/review-cases?page='+next,{headers:{Accept:'application/json'},cache:'no-store',signal:current.signal});
        if(!response.ok) throw new Error('Review unavailable');
        const result=await response.json();
        if(!current.signal.aborted) {rows.value=result.data;total.value=result.total;page.value=result.current_page;}
    } catch { if(!current.signal.aborted) error.value='Kes rekonsiliasi gagal dimuatkan. Semak akses atau refresh.'; }
    finally {if(!current.signal.aborted)busy.value=false;}
}
function open(row:Review) {selected.value=selected.value===row.id?null:row.id;form.reset();form.clearErrors();}
function canSubmit(row:Review) {return row.can_act && (form.action==='REFER'||(form.action==='CLOSE_TERMINAL'&&row.can_close_terminal)||(form.action==='RETAIN_ORIGINAL'&&row.can_retain)) && !!form.reference.trim() && !!form.note.trim() && !form.processing;}
function submit(row:Review) {if(!canSubmit(row))return;form.operation_key ||= crypto.randomUUID();form.post('/leave/calendar-drafts/'+props.versionId+'/review-cases/'+row.id,{preserveScroll:true,onSuccess:()=>{form.reset();void load(page.value);}});}
onMounted(()=>load());onUnmounted(()=>controller?.abort());
</script>
<template>
    <section class="space-y-3">
        <div class="flex flex-wrap items-start justify-between gap-2"><div><h3 class="font-semibold">Kes rekonsiliasi kalendar</h3><p class="text-xs text-muted-foreground">Kes direkod selepas pengaktifan. Rujukan HR tidak membuat transaksi baki; hanya proses berkuasa sedia ada boleh melaksanakannya.</p></div><button type="button" :disabled="busy" class="rounded-lg border border-input px-3 py-2 text-xs font-medium disabled:opacity-50" @click="load()">Refresh</button></div>
        <p v-if="error" role="alert" class="text-sm text-destructive">{{error}}</p><p v-if="busy" role="status" class="text-sm text-muted-foreground">Memuatkan kes…</p>
        <div class="overflow-hidden rounded-lg border border-border">
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Kes rekonsiliasi">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead class="bg-secondary text-secondary-foreground"><tr><th class="px-3 py-2">Permohonan</th><th class="px-3 py-2">Jenis</th><th class="px-3 py-2">Hari pada tarikh pindaan</th><th class="px-3 py-2">Status kes</th><th class="px-3 py-2">Tindakan</th></tr></thead>
                    <tbody class="divide-y divide-border"><tr v-for="row in rows" :key="row.id"><th scope="row" class="px-3 py-2 font-medium">{{row.key}}</th><td class="px-3 py-2">{{kinds[row.kind]??row.kind}}</td><td class="px-3 py-2 tabular-nums">{{row.before_units/2}} → {{row.proposed_units===null?'Semak':row.proposed_units/2}}</td><td class="px-3 py-2">{{states[row.status]??row.status}}</td><td class="px-3 py-2"><button type="button" :aria-expanded="selected===row.id" class="text-primary" @click="open(row)">{{selected===row.id?'Tutup':'Butiran'}}</button></td></tr><tr v-if="!rows.length"><td colspan="5" class="p-3 text-muted-foreground">Tiada kes pada versi ini.</td></tr></tbody>
                </table>
            </div><CompactTablePagination label="Halaman kes" :total="total" :page="page" :page-size="10" :busy="busy" @change="load"/>
        </div>
        <template v-for="row in rows" :key="'detail'+row.id"><section v-if="selected===row.id" class="space-y-3 rounded-lg border border-border bg-card p-3">
            <h4 class="font-semibold">{{row.key}} · {{kinds[row.kind]??row.kind}}</h4><p class="text-sm">{{row.reason}}</p><p class="text-xs text-muted-foreground">Tarikh pindaan: {{row.affected_dates.join(', ')}}. Angka ialah sesi pada tarikh pindaan, bukan kelulusan refund. Status asal {{row.original_status}}; status semasa {{row.current_status}}.</p>
            <details v-if="row.slots.length"><summary class="cursor-pointer text-sm font-medium">Bukti sesi asal</summary><div class="overflow-x-auto"><table class="mt-2 w-full text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Tarikh</th><th class="p-2">Sesi</th><th class="p-2">Sumber</th><th class="p-2">Status</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="slot in row.slots" :key="slot.id"><td class="p-2">{{slot.leave_date}}</td><td class="p-2">{{slot.session_code}}</td><td class="p-2">{{slot.allocation_bucket??'Semak'}} {{slot.source_year??''}}</td><td class="p-2">{{slot.status}}</td></tr></tbody></table></div></details>
            <details v-if="row.actions.length" open><summary class="cursor-pointer text-sm font-medium">Sejarah tindakan</summary><div class="overflow-x-auto"><table class="mt-2 w-full text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Tindakan</th><th class="p-2">Rujukan</th><th class="p-2">Catatan</th><th class="p-2">Tarikh</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="(action,i) in row.actions" :key="i"><td class="p-2">{{actions[action.action]??action.action}}</td><td class="p-2">{{action.reference}}</td><td class="p-2 whitespace-pre-wrap">{{action.note}}</td><td class="p-2">{{action.created_at}}</td></tr></tbody></table></div></details>
            <form v-if="row.can_act" class="space-y-2" @submit.prevent="submit(row)"><label class="grid gap-1 text-sm">Tindakan<select v-model="form.action" :disabled="form.processing" class="min-h-10 rounded-lg border border-input bg-background px-2"><option value="REFER">Rekod rujukan tindakan (kes kekal terbuka)</option><option value="CLOSE_TERMINAL" :disabled="!row.can_close_terminal">Tutup selepas keputusan terminal</option><option value="RETAIN_ORIGINAL" :disabled="!row.can_retain">Kekalkan kelulusan asal tanpa debit</option></select></label><p class="text-xs text-muted-foreground">Penutupan terminal hanya selepas pembatalan/penolakan muktamad tanpa semakan kehadiran. Kekalkan kelulusan hanya untuk penambahan sesi yang masih diluluskan.</p><label class="grid gap-1 text-sm">Rujukan bukti<input v-model="form.reference" maxlength="120" required :disabled="form.processing" class="min-h-10 rounded-lg border border-input bg-background px-2"/></label><label class="grid gap-1 text-sm">Catatan keputusan<textarea v-model="form.note" maxlength="1000" required :disabled="form.processing" class="rounded-lg border border-input bg-background p-2"/></label><p v-for="message in form.errors" :key="message" role="alert" class="text-sm text-destructive">{{message}}</p><button type="submit" :disabled="!canSubmit(row)" class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-50">Rekod tindakan</button><p v-if="!canSubmit(row)&&!form.processing" class="text-xs text-muted-foreground">Lengkapkan rujukan, catatan dan tindakan yang dibenarkan.</p></form><p v-else class="text-xs text-muted-foreground">Tiada tindakan dibenarkan pada kes ini (makluman, selesai atau permohonan sendiri).</p>
        </section></template>
    </section>
</template>
