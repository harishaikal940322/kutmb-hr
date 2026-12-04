<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';

type UsageSlot = {slot_id:number;allocation_id:number;date:string;session:string;bucket:string;leave_year:number;source_year:number|null};
type UsageInput = {slot_id:number;finding:string;evidence_reference:string};
type UsageHistory = UsageInput & {action_id:number;date:string;session:string;actor_id:number;created_at:string};
type Review = { id:number; key:string; kind:string; reason:string; status:string; original_status:string; current_status:string;
    before_units:number; proposed_units:number|null; affected_dates:string[]; slots:{id:number;leave_date:string;session_code:string;status:string;allocation_bucket:string|null;source_year:number|null}[];
    actions:{action:string;reference:string;note:string;created_at:string}[]; can_act:boolean; can_close_terminal:boolean; can_retain:boolean;
    usage_review?: {slots:UsageSlot[];reason:string|null;can_record:boolean;history:UsageHistory[]}|null };
const props = defineProps<{versionId:number}>();
const rows = ref<Review[]>([]);
const total = ref(0);
const page = ref(1);
const busy = ref(false);
const error = ref('');
const selected = ref<number|null>(null);
let controller:AbortController|undefined;
const form = useForm({action:'REFER',reference:'',note:'',operation_key:'',findings:[] as UsageInput[]});
const usagePage = ref(1);
const historyPage = ref(1);
const usage = computed(()=>rows.value.find(row=>row.id===selected.value)?.usage_review);
const usageRows = computed(()=> (usage.value?.slots??[]).slice((usagePage.value-1)*10, usagePage.value*10));
const historyRows = computed(()=> (usage.value?.history??[]).slice((historyPage.value-1)*10, historyPage.value*10));
const findings:Record<string,string> = {USED:'Digunakan',NOT_USED:'Tidak digunakan',UNCONFIRMED:'Belum dapat disahkan'};
const kinds:Record<string,string> = {APPROVED_REVIEW:'Semakan AL diluluskan',APPROVED_INCREASE:'Penambahan sesi AL',CANCELLATION_PENDING:'Pembatalan belum muktamad',EL_REVIEW:'Semakan EL',DRAFT_RECALC:'Draf dikira semula'};
const states:Record<string,string> = {OPEN:'Perlu tindakan',REFERRED:'Dirujuk',USAGE_RECORDED:'Dapatan direkod · belum selesai',CLOSED:'Selesai',INFORMATIONAL:'Makluman'};
const actions:Record<string,string> = {REFER:'Rekod rujukan tindakan',VERIFY_USAGE:'Pengesahan penggunaan sebenar',CLOSE_TERMINAL:'Tutup selepas permohonan terminal',RETAIN_ORIGINAL:'Kekalkan kelulusan asal tanpa debit'};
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
function resetForm(row:Review) {
    form.reset();form.clearErrors();usagePage.value=1;historyPage.value=1;
    form.findings=(row.usage_review?.slots??[]).map(slot=>({slot_id:slot.slot_id,finding:'',evidence_reference:''}));
}
function open(row:Review) {selected.value=selected.value===row.id?null:row.id;resetForm(row);}
function inputFor(id:number) {return form.findings.find(item=>item.slot_id===id)!;}
function canSubmit(row:Review) {return row.can_act && (form.action==='REFER'||(form.action==='CLOSE_TERMINAL'&&row.can_close_terminal)||(form.action==='RETAIN_ORIGINAL'&&row.can_retain)||(form.action==='VERIFY_USAGE'&&row.usage_review?.can_record&&form.findings.length===row.usage_review.slots.length&&form.findings.every(item=>!!item.finding&&!!item.evidence_reference.trim()))) && !!form.reference.trim() && !!form.note.trim() && !form.processing;}
function submit(row:Review) {if(!canSubmit(row))return;form.operation_key ||= crypto.randomUUID();form.transform(data=>({...data,findings:data.action==='VERIFY_USAGE'?data.findings:[]})).post('/leave/calendar-drafts/'+props.versionId+'/review-cases/'+row.id,{preserveScroll:true,onSuccess:async()=>{await load(page.value);const fresh=rows.value.find(item=>item.id===row.id);if(fresh)resetForm(fresh);}});}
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
            <details v-if="row.usage_review?.history.length" open class="space-y-2"><summary class="cursor-pointer text-sm font-medium">Sejarah dapatan penggunaan sebenar</summary><p class="text-xs text-muted-foreground">Dapatan baharu direkod sebagai tindakan baharu; sejarah lama tidak dipadam. Tiada posting baki.</p><div class="overflow-x-auto"><table class="w-full min-w-[36rem] text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Sesi</th><th class="p-2">Dapatan</th><th class="p-2">Rujukan bukti</th><th class="p-2">Pengesahan</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="item in historyRows" :key="item.action_id+':'+item.slot_id"><td class="p-2">{{item.date}} {{item.session}}</td><td class="p-2">{{findings[item.finding]??item.finding}}</td><td class="p-2 break-all">{{item.evidence_reference}}</td><td class="p-2">Pegawai #{{item.actor_id}} · {{item.created_at}}</td></tr></tbody></table></div><CompactTablePagination label="Halaman dapatan" :total="row.usage_review.history.length" :page="historyPage" :page-size="10" :busy="busy" @change="historyPage=$event"/></details>
            <form v-if="row.can_act" class="space-y-2" @submit.prevent="submit(row)"><label class="grid gap-1 text-sm">Tindakan<select v-model="form.action" :disabled="form.processing" class="min-h-10 rounded-lg border border-input bg-background px-2"><option value="REFER">Rekod rujukan tindakan (kes kekal terbuka)</option><option v-if="row.usage_review" value="VERIFY_USAGE" :disabled="!row.usage_review.can_record">Pengesahan penggunaan sebenar</option><option value="CLOSE_TERMINAL" :disabled="!row.can_close_terminal">Tutup selepas keputusan terminal</option><option value="RETAIN_ORIGINAL" :disabled="!row.can_retain">Kekalkan kelulusan asal tanpa debit</option></select></label><p v-if="row.usage_review?.reason" class="text-xs text-muted-foreground">{{row.usage_review.reason}}</p><div v-if="form.action==='VERIFY_USAGE'&&row.usage_review" class="space-y-2"><p class="text-xs text-muted-foreground">Sahkan setiap sesi berdasarkan bukti kehadiran sebenar. Pilih Belum dapat disahkan jika bukti tidak mencukupi. Semua dapatan direkod tanpa refund, debit atau penutupan kes.</p><div class="overflow-x-auto"><table class="w-full min-w-[40rem] text-left text-xs"><thead class="bg-secondary text-secondary-foreground"><tr><th class="p-2">Tarikh / sesi</th><th class="p-2">Sumber asal</th><th class="p-2">Dapatan HR</th><th class="p-2">Rujukan bukti sesi</th></tr></thead><tbody class="divide-y divide-border"><tr v-for="slot in usageRows" :key="slot.slot_id"><td class="p-2">{{slot.date}} {{slot.session}}</td><td class="p-2">{{slot.bucket}} {{slot.source_year??slot.leave_year}}</td><td class="p-2"><select v-if="inputFor(slot.slot_id)" v-model="inputFor(slot.slot_id).finding" :aria-label="'Dapatan '+slot.date+' '+slot.session" :disabled="form.processing" class="w-full min-h-9 rounded border border-input bg-background px-2"><option value="">Pilih dapatan</option><option v-for="(label,code) in findings" :key="code" :value="code">{{label}}</option></select></td><td class="p-2"><input v-if="inputFor(slot.slot_id)" v-model="inputFor(slot.slot_id).evidence_reference" :aria-label="'Rujukan '+slot.date+' '+slot.session" maxlength="120" :disabled="form.processing" class="w-full min-h-9 rounded border border-input bg-background px-2"/></td></tr></tbody></table></div><CompactTablePagination label="Halaman sesi" :total="row.usage_review.slots.length" :page="usagePage" :page-size="10" :busy="form.processing" @change="usagePage=$event"/></div><p class="text-xs text-muted-foreground">Penutupan terminal hanya selepas pembatalan/penolakan muktamad tanpa semakan kehadiran. Kekalkan kelulusan hanya untuk penambahan sesi yang masih diluluskan.</p><label class="grid gap-1 text-sm">Rujukan bukti<input v-model="form.reference" maxlength="120" required :disabled="form.processing" class="min-h-10 rounded-lg border border-input bg-background px-2"/></label><label class="grid gap-1 text-sm">Catatan keputusan<textarea v-model="form.note" maxlength="1000" required :disabled="form.processing" class="rounded-lg border border-input bg-background p-2"/></label><p v-for="message in form.errors" :key="message" role="alert" class="text-sm text-destructive">{{message}}</p><button type="submit" :disabled="!canSubmit(row)" class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-50">Rekod tindakan</button><p v-if="!canSubmit(row)&&!form.processing" class="text-xs text-muted-foreground">Lengkapkan rujukan, catatan dan tindakan yang dibenarkan.</p></form><p v-else class="text-xs text-muted-foreground">Tiada tindakan dibenarkan pada kes ini (makluman, selesai atau permohonan sendiri).</p>
        </section></template>
    </section>
</template>
