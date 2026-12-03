<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Briefcase, Building2, LockKeyhole } from '@lucide/vue';
import PromotionSummary, { type PromotionDetails } from '@/components/leave/PromotionSummary.vue';
import ProfileWorkspace from '@/components/ProfileWorkspace.vue';
import { getInitials } from '@/composables/useInitials';
import { dashboard } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Papan Pemuka', href: dashboard() },
            { title: 'Profil Saya', href: '/profile' },
            { title: 'Maklumat Pekerja', href: '/employee-profile' },
        ],
    },
});
defineProps<{
    employee: {
        employee_no: string;
        display_name: string;
        service_start: string;
        confirmation_date: string | null;
        service_end: string | null;
    };
    promotion: PromotionDetails | null;
    assignment: {
        unit: string;
        category: string;
        effective_from: string;
    } | null;
}>();
</script>
<template>
    <Head title="Profil Saya - Maklumat Pekerja" />
    <ProfileWorkspace active="employee">
        <section aria-label="Ringkasan pekerja" class="relative isolate overflow-hidden rounded-xl border border-sidebar-border bg-sidebar p-5 text-sidebar-foreground shadow-sm sm:p-6">
            <div class="pointer-events-none absolute -top-20 -right-16 size-64 rounded-full border border-sidebar-foreground/10 bg-sidebar-foreground/[0.035]" aria-hidden="true"></div>
            <div class="relative flex flex-wrap items-center justify-between gap-4">
                <div class="flex min-w-0 items-center gap-4">
                    <div class="flex size-16 shrink-0 items-center justify-center rounded-xl border border-sidebar-foreground/20 bg-sidebar-foreground/10 text-xl font-semibold sm:size-20 sm:text-2xl" aria-hidden="true">{{ getInitials(employee.display_name) || 'P' }}</div>
                    <div class="min-w-0 space-y-1">
                        <p class="text-xs font-medium text-sidebar-foreground/85">Rekod pekerja</p>
                        <h2 class="break-words text-xl font-semibold tracking-tight sm:text-2xl">{{ employee.display_name }}</h2>
                        <p class="break-all font-mono text-sm text-sidebar-foreground/85">{{ employee.employee_no }}</p>
                    </div>
                </div>
                <span class="inline-flex items-center gap-1.5 rounded-md border border-sidebar-foreground/20 bg-sidebar-foreground/10 px-3 py-1.5 text-xs font-medium"><LockKeyhole class="size-4" aria-hidden="true" /> Baca sahaja</span>
            </div>
        </section>
        <div class="grid min-w-0 items-start gap-5 xl:grid-cols-2">
            <section aria-labelledby="employment-heading" class="min-w-0 overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <header class="flex items-start gap-3 border-b border-border p-4 sm:px-5">
                    <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-secondary-foreground"><Briefcase class="size-5" aria-hidden="true" /></div>
                    <div><h2 id="employment-heading" class="font-semibold">Maklumat perkhidmatan</h2><p class="mt-0.5 text-xs leading-5 text-muted-foreground">Butiran daripada rekod pekerja anda.</p></div>
                </header>
                <dl class="divide-y divide-border px-4 sm:px-5">
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Nombor pekerja</dt><dd class="break-all font-mono text-sm font-medium">{{ employee.employee_no }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Nama penuh</dt><dd class="break-words text-sm font-medium">{{ employee.display_name }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Mula perkhidmatan</dt><dd class="text-sm font-medium">{{ employee.service_start }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Pengesahan</dt><dd class="text-sm font-medium">{{ employee.confirmation_date ?? 'Belum ditetapkan' }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Tamat perkhidmatan</dt><dd class="text-sm font-medium">{{ employee.service_end ?? 'Belum ditetapkan' }}</dd></div>
                </dl>
            </section>
            <section aria-labelledby="assignment-heading" class="min-w-0 overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <header class="flex items-start gap-3 border-b border-border p-4 sm:px-5">
                    <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-secondary-foreground"><Building2 class="size-5" aria-hidden="true" /></div>
                    <div><h2 id="assignment-heading" class="font-semibold">Penempatan semasa</h2><p class="mt-0.5 text-xs leading-5 text-muted-foreground">Unit dan kategori perkhidmatan.</p></div>
                </header>
                <dl v-if="assignment" class="divide-y divide-border px-4 sm:px-5">
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Unit</dt><dd class="break-words text-sm font-medium">{{ assignment.unit }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Kategori</dt><dd class="break-words text-sm font-medium">{{ assignment.category }}</dd></div>
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1fr)] sm:gap-4"><dt class="text-sm text-muted-foreground">Mula penempatan</dt><dd class="text-sm font-medium">{{ assignment.effective_from }}</dd></div>
                </dl>
                <p v-else class="px-4 py-6 text-sm text-muted-foreground sm:px-5">Tiada penempatan semasa yang boleh dipaparkan.</p>
                <div class="flex items-start gap-2 border-t border-border bg-muted/35 px-4 py-3 text-xs leading-5 text-muted-foreground">
                    <LockKeyhole class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <p>Maklumat pekerja adalah untuk rujukan sahaja. Hubungi HR jika terdapat maklumat yang perlu disemak.</p>
                </div>
            </section>
        </div>
        <section v-if="promotion" aria-labelledby="promotion-heading" class="space-y-3 rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5">
            <h2 id="promotion-heading" class="font-semibold">Pelarasan kelayakan kenaikan pangkat</h2>
            <PromotionSummary :details="promotion" />
        </section>
        <p class="text-xs text-muted-foreground">Paparan pembangunan tempatan.</p>
    </ProfileWorkspace>
</template>
