<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
type Notice = { notice_source:'el-evidence'|'calendar'|'calendar-approved'|'calendar-review'|'correction'|'pending'|'transfer'; id:number; event:string; request_reference:string; message:string; created_at:string; read_at:string|null };
const props = defineProps<{ notices:{data:Notice[];total:number;current_page:number;per_page:number} }>();
const form = useForm({});
const busy = ref(false);
const labels:Record<string,string> = { EL_EVIDENCE_REQUESTED:'Permintaan dokumen EL',EL_EVIDENCE_RECEIVED:'Dokumen EL diterima',EL_EVIDENCE_CLOSED:'Semakan dokumen EL ditutup', RETURNED:'Perlu pembetulan',REMINDER:'Peringatan',REVIEW:'Semakan HR',CLOSED:'Penutupan sistem',CALENDAR_RECALCULATED:'Pengiraan semula cuti',CALENDAR_ZERO_CANCELLED:'Pembatalan sistem: sifar hari',CALENDAR_APPROVED_REFUND:'Refund pindaan kalendar',CALENDAR_REVIEW:'Kes rekonsiliasi kalendar',CALENDAR_DRAFT_RECALC:'Kalendar draf dikemas kini',CALENDAR_REVIEW_CLOSED:'Semakan kalendar selesai',CALENDAR_USAGE_RECORDED:'Dapatan penggunaan sebenar',CALENDAR_COMMITMENT_REDUCED:'Komitmen tahun hadapan dikurangkan',CALENDAR_ACTION_REQUIRED:'Tindakan kelulusan',CALENDAR_ACTION_REASSIGNED:'Tindakan dipindahkan',PENDING_APPROVAL:'Peringatan tindakan kelulusan',UNIT_SUPPORT_REASSIGNED:'Sokongan pertukaran unit' };
function read(row:Notice) { form.post('/leave/annual/'+(row.notice_source==='el-evidence'?'el-evidence-notices':row.notice_source==='calendar-review'?'calendar-review-notices':row.notice_source==='calendar-approved'?'calendar-approved-notices':row.notice_source==='transfer'?'transfer-notices':row.notice_source==='pending'?'pending-notices':row.notice_source==='calendar'?'calendar-notices':'correction-notices')+'/'+row.id+'/read',{preserveScroll:true}); }
function load(page:number) { router.get('/leave/annual/correction-notices',{page},{preserveScroll:true,onStart:()=>busy.value=true,onFinish:()=>busy.value=false}); }
</script>
<template>
    <Head title="Notifikasi Cuti Tahunan" />
    <main class="mx-auto w-full max-w-6xl space-y-4 p-4 sm:p-6">
        <h1 class="text-2xl font-semibold">Notifikasi Cuti Tahunan</h1>
        <p class="text-sm text-muted-foreground">Peti masuk peribadi untuk pembetulan, peringatan, penutupan, rekonsiliasi kalendar dan semakan dokumen EL.</p>
        <section class="overflow-hidden rounded-xl border border-border bg-card">
            <div tabindex="0" role="region" aria-label="Notifikasi Cuti Tahunan" class="overflow-x-auto">
                <table class="w-full min-w-[40rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th class="px-3 py-2">Rujukan</th><th class="px-3 py-2">Notifikasi</th><th class="px-3 py-2">Tarikh MYT</th><th class="px-3 py-2">Tindakan</th></tr></thead><tbody class="divide-y divide-border">
                    <tr v-for="row in notices.data" :key="row.notice_source+':'+row.id"><td class="px-3 py-2">{{ row.request_reference }}</td><td class="px-3 py-2"><span class="block font-semibold">{{ row.event.startsWith('DR:') ? 'Deadline pembetulan dikemas kini' : row.event.startsWith('RM:') ? 'Peringatan deadline baharu' : (labels[row.event] ?? row.event) }}</span><span class="whitespace-pre-wrap break-words">{{ row.message }}</span></td><td class="px-3 py-2">{{ row.created_at }}</td><td class="px-3 py-2"><button type="button" :disabled="form.processing || !!row.read_at" class="text-primary disabled:opacity-50" @click="read(row)">{{ row.read_at ? 'Dibaca' : 'Tandakan dibaca' }}</button></td></tr>
                    <tr v-if="!notices.data.length"><td colspan="4" class="p-4 text-muted-foreground">Tiada notifikasi.</td></tr>
                </tbody></table>
            </div>
            <CompactTablePagination label="Halaman notifikasi" :total="notices.total" :page="notices.current_page" :page-size="notices.per_page" :busy="busy" @change="load" />
        </section>
    </main>
</template>
