<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import AnnualLeaveNavigation, {type AnnualAccess} from './AnnualLeaveNavigation.vue';
type Plan={reason:string|null;as_of:string;annual_posted:number|null;tabung_posted:number|null;final_entitlement:number|null;annual_projected:number|null;offset:number|null;residual_deficit:number|null;available_workdays:number|null;annual_plan:number|null;tabung_plan:number|null;remaining_days_units:number|null;leave_start:string|null;leave_start_session:string|null;last_work_date:string|null;last_work_session:string|null;pending_count:number};
defineProps<{officialEnd:string;plan:Plan;access:AnnualAccess}>();
function days(v:number|null){return v===null?'Belum tersedia':v/2+' hari';}
</script>
<template>
 <Head title="Perancangan tamat perkhidmatan"/>
 <div class="@container/leave-module mx-auto w-full max-w-[100rem] px-3 py-4 sm:px-5">
  <div class="grid min-w-0 items-start gap-4 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
   <AnnualLeaveNavigation :access="access" active="exit-planning"/>
   <main class="min-w-0 space-y-4">
    <header class="flex flex-wrap items-start justify-between gap-3"><div><h1 class="text-2xl font-semibold">Perancangan tamat perkhidmatan</h1><p class="text-sm text-muted-foreground">Tarikh tamat rasmi: {{ officialEnd }} · Dikira setakat {{ plan.as_of }}</p></div><button class="rounded-lg border border-input px-3 py-2 text-sm font-medium" type="button" @click="router.reload()">Refresh</button></header>
    <section class="space-y-3 rounded-xl border border-border bg-card p-4"><h2 class="font-semibold">Kelayakan dan baki cuti</h2><dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 text-sm"><div v-for="item in [{label:'Baki AL (lejar)',value:days(plan.annual_posted)},{label:'Baki Tabung (lejar)',value:days(plan.tabung_posted)},{label:'Kelayakan akhir prorata',value:days(plan.final_entitlement)},{label:'AL selepas prorata',value:days(plan.annual_projected)},{label:'Anggaran offset Tabung',value:days(plan.offset)},{label:'Anggaran baki negatif',value:days(plan.residual_deficit)}]" :key="item.label" class="rounded-lg border border-border p-3"><dt class="text-muted-foreground">{{ item.label }}</dt><dd class="mt-1 font-semibold">{{ item.value }}</dd></div></dl><p class="text-sm text-muted-foreground">Permohonan belum selesai: {{ plan.pending_count }}</p><p v-if="plan.reason" role="status" class="rounded-lg border border-border p-3 text-sm">{{ plan.reason }}</p></section>
    <section class="space-y-3 rounded-xl border border-border bg-card p-4"><h2 class="font-semibold">Cadangan penggunaan cuti</h2><dl class="grid gap-3 text-sm sm:grid-cols-2"><div><dt class="text-muted-foreground">Hari bekerja tersedia</dt><dd class="font-semibold">{{ plan.available_workdays??'Belum tersedia' }}</dd></div><div><dt class="text-muted-foreground">Cadangan mula cuti</dt><dd class="font-semibold">{{ plan.leave_start?plan.leave_start+' '+plan.leave_start_session:'Tiada cadangan' }}</dd></div><div><dt class="text-muted-foreground">Cadangan sesi terakhir bekerja</dt><dd>{{ plan.last_work_date?plan.last_work_date+' '+plan.last_work_session:'Tidak dapat ditentukan' }}</dd></div><div><dt class="text-muted-foreground">AL / Tabung dicadangkan</dt><dd>{{ days(plan.annual_plan) }} / {{ days(plan.tabung_plan) }}</dd></div><div><dt class="text-muted-foreground">Anggaran baki hari untuk semakan HR</dt><dd>{{ days(plan.remaining_days_units) }}</dd></div></dl><p class="text-sm text-muted-foreground">Ini ialah cadangan sahaja. Permohonan cuti perlu dihantar dan diluluskan melalui workflow biasa. Tiada bayaran atau potongan gaji automatik.</p><Link href="/leave/annual?section=apply" class="inline-flex rounded-lg bg-primary px-4 py-2 text-sm font-medium text-primary-foreground">Mohon cuti</Link></section>
   </main>
  </div>
 </div>
</template>
