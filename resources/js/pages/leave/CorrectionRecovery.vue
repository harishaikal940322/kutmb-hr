<script setup lang="ts">
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';
type Row = { id:number; enforced:boolean|number; proposed_due_at:string|null; proposed_reminder_on:string|null; review_opened_at:string|null; review_reason:string|null; finding:string|null; finding_evidence:string|null; reviewed_at:string|null; reviewed_by:number|null; closed_at:string|null; recovered_by:number|null; resubmitted_at:string|null; status:string; request_key:string; display_name:string; starts_on:string|null; ends_on:string|null };
const props = defineProps<{ rows:{ data:Row[]; total:number; current_page:number; per_page:number }; now:string; access:AnnualAccess }>();
const selected = ref<number|null>(null);
const busy = ref(false);
const form = useForm({ finding:'', evidence:'' });
function select(row:Row) { selected.value = row.id; form.reset(); form.clearErrors(); }
function reason(row:Row) {
    if (form.processing) return 'Sedang diproses.';
    if (row.closed_at || row.resubmitted_at || row.status !== 'DRAFT') return 'Versi ini tidak lagi aktif.';
    if (!row.enforced || !row.proposed_due_at) return 'Polisi atau kalendar belum sedia.';
    if (props.now <= row.proposed_due_at && (!row.proposed_reminder_on || props.now.slice(0,10) < row.proposed_reminder_on)) return 'Belum tiba masa peringatan atau penutupan.';
    if (form.finding === 'NOT_USED' && (!row.ends_on || row.ends_on >= props.now.slice(0,10))) return 'Semua tarikh cuti mesti berlalu sebelum mengesahkan tiada penggunaan.';
    if (form.finding && !form.evidence.trim()) return 'Masukkan bukti semakan HR.';
    if (row.finding === 'USED') return 'Cuti digunakan; penyelesaian berasingan diperlukan.';
    return '';
}
function save(row:Row) { if (!reason(row)) form.transform(data => ({finding:data.finding || null,evidence:data.evidence || null})).post('/leave/annual/corrections/'+row.id+'/recover',{preserveScroll:true,onSuccess:()=>form.reset()}); }
function load(page:number) { router.get('/leave/annual/corrections',{page},{preserveScroll:true,onStart:()=>busy.value=true,onFinish:()=>busy.value=false}); }
function state(row:Row) { return row.closed_at ? 'Dibatalkan oleh Sistem' : row.resubmitted_at ? 'Dihantar semula' : row.review_opened_at ? 'Semakan penggunaan HR' : !row.enforced ? 'Cadangan sahaja' : 'Pemantauan aktif'; }
</script>
<template>
    <Head title="Semakan pembetulan cuti" />
    <div class="@container/leave-module mx-auto w-full max-w-[100rem]">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" active="corrections" />
            <main class="min-w-0 space-y-4">
                <Link href="/leave/annual/reports" class="text-sm text-primary hover:underline">Kembali ke laporan HR</Link>
                <h1 class="text-2xl font-semibold">Semakan &amp; pemulihan pembetulan</h1>
                <p class="text-sm text-muted-foreground">Proses semula peringatan atau penutupan yang layak. Jika tarikh cuti telah bermula, rekod dapatan sebenar berdasarkan bukti HR. Tiada pemotongan atau pelepasan baki kedua.</p>
                <section class="overflow-hidden rounded-xl border border-border bg-card">
                    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Senarai semakan pembetulan">
                        <table class="w-full min-w-[44rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th class="px-3 py-2">Rujukan</th><th class="px-3 py-2">Pekerja</th><th class="px-3 py-2">Tarikh akhir MYT</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Tindakan</th></tr></thead><tbody class="divide-y divide-border">
                            <template v-for="row in rows.data" :key="row.id">
                                <tr><td class="px-3 py-2">{{ row.request_key }}</td><td class="px-3 py-2">{{ row.display_name }}</td><td class="px-3 py-2">{{ row.proposed_due_at ?? 'Belum tersedia' }}</td><td class="px-3 py-2">{{ state(row) }}</td><td class="px-3 py-2"><button type="button" class="text-primary hover:underline" @click="select(row)">Lihat &amp; proses</button></td></tr>
                                <tr v-if="selected===row.id"><td colspan="5" class="p-4">
                                    <form class="max-w-xl space-y-3" @submit.prevent="save(row)">
                                        <p class="text-sm">Tarikh asal cuti: {{ row.starts_on ?? "Tidak diketahui" }} hingga {{ row.ends_on ?? "Tidak diketahui" }}</p>
                                        <p v-if="row.review_reason" class="text-sm text-muted-foreground">{{ row.review_reason }}</p>
                                        <p v-if="row.finding" class="text-sm">Dapatan: {{ row.finding==='USED'?'Cuti digunakan':'Cuti tidak digunakan' }} · {{ row.reviewed_at }} · ID pegawai {{ row.reviewed_by }}<span class="block whitespace-pre-wrap">{{ row.finding_evidence }}</span></p>
                                        <template v-if="row.review_opened_at && !row.finding && !row.closed_at && !row.resubmitted_at && row.status==='DRAFT'">
                                            <label class="block space-y-1">Dapatan HR<select v-model="form.finding" class="block h-10 w-full rounded-lg border border-input bg-background px-3"><option value="">Belum disahkan / proses semula</option><option value="USED">Cuti telah digunakan</option><option value="NOT_USED">Cuti tidak digunakan (semua tarikh berlalu)</option></select></label>
                                            <label v-if="form.finding" class="block space-y-1">Bukti rekod kehadiran / rujukan HR<textarea v-model="form.evidence" rows="3" maxlength="2000" required class="block w-full rounded-lg border border-input bg-background p-2" /></label>
                                        </template>
                                        <p v-for="(error,key) in form.errors" :key="key" role="alert" class="text-destructive">{{ error }}</p>
                                        <button type="submit" :disabled="!!reason(row)" class="min-h-10 rounded-lg bg-primary px-4 font-semibold text-primary-foreground disabled:opacity-50">Proses / rekod dapatan</button>
                                        <p v-if="reason(row)" class="text-xs text-muted-foreground">{{ reason(row) }}</p>
                                        <p v-if="row.closed_at" class="text-xs text-muted-foreground">Ditutup: {{ row.closed_at }} · {{ row.recovered_by ? 'Pemulihan HR ID '+row.recovered_by : 'Scheduler Sistem' }}</p>
                                    </form>
                                </td></tr>
                            </template>
                            <tr v-if="!rows.data.length"><td colspan="5" class="p-4 text-muted-foreground">Tiada rekod pembetulan.</td></tr>
                        </tbody></table>
                    </div>
                    <CompactTablePagination label="Halaman pemulihan pembetulan" :total="rows.total" :page="rows.current_page" :page-size="rows.per_page" :busy="busy" @change="load" />
                </section>
            </main>
        </div>
    </div>
</template>
