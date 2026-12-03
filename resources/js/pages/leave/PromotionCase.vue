<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import type { AnnualAccess } from './AnnualLeaveNavigation.vue';
import PromotionAction from './PromotionAction.vue';
import { back, date, days, field, input, moment, muted, promotionPath, reference, type Employee, type Employment } from './promotionDisplay';
import PromotionWorkspace from './PromotionWorkspace.vue';

type Step = 'validate' | 'calculate' | 'cap' | 'prepare' | 'approve' | 'reject';
type Actor = { actor: string; at: string };
type Details = {
    id: number;
    effective_on: string;
    employee: Omit<Employee, 'id'>;
    record: Actor;
    employment: Employment | null;
    employment_reference: string | null;
    validation: (Actor & { reference: string }) | null;
    calculation: { at: string; actor: string | null; old_rate_units: number; new_rate_units: number; prorated_units: number; adjustment_units: number } | null;
    balances: { annual_half_day_units: number; tabung_half_day_units: number; pending_units: number } | null;
    cap: (Actor & { units: number; reference: string }) | null;
    existingCap: boolean;
    adjustment: (Actor & {
        id: number; units: number; before: number; pending: number; reference: string; reason: string;
        status: 'PENDING' | 'APPROVED' | 'REJECTED';
        decision: (Actor & { reason: string }) | null;
        posting: { at: string; entry: number; before: number; after: number } | null;
    }) | null;
};
const props = defineProps<{ access: AnnualAccess; case: Details; actions: Partial<Record<Step, { enabled: boolean; reason: string | null }>> }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Cuti Tahunan', href: '/leave/annual' }, { title: 'Pelarasan Kenaikan Pangkat', href: promotionPath }] } });

const evidence = ref(props.case.employment_reference ?? '');
const capDocument = ref('');
const capNotes = ref('');
const decisionReason = ref('');
const errorStep = ref<Step | null>(null);
const lastDecision = ref<{ step: Step; reason: string; key: string }>();
const form = useForm({ reference: '', document_reference: '', confirmation_notes: '', reason: '', key: '' });
const capTooLong = computed(() => {
    const document = capDocument.value.trim();
    return new TextEncoder().encode('Kenaikan pangkat' + (document ? ' | Ruj: ' + document : '') + ' | Catatan: ' + capNotes.value.trim()).length > 120;
});
const evidenceTooLong = computed(() => new TextEncoder().encode(evidence.value.trim()).length > 120);
const approval = computed(() => props.case.adjustment?.decision);

function submit(step: Step) {
    if (form.processing || !props.actions[step]?.enabled) return;
    errorStep.value = step;
    form.clearErrors();
    form.reference = step === 'validate' ? evidence.value.trim() : '';
    form.document_reference = step === 'cap' ? capDocument.value.trim() : '';
    form.confirmation_notes = step === 'cap' ? capNotes.value.trim() : '';
    form.reason = '';
    form.key = '';
    if (step === 'approve' || step === 'reject') {
        form.reason = decisionReason.value.trim();
        if (lastDecision.value?.step !== step || lastDecision.value.reason !== form.reason) {
            lastDecision.value = { step, reason: form.reason, key: crypto.randomUUID() };
        }
        form.key = lastDecision.value.key;
    }
    form.post(promotionPath + '/' + props.case.id + '/' + step, {
        preserveScroll: true,
        onSuccess: () => { evidence.value = ''; capDocument.value = ''; capNotes.value = ''; decisionReason.value = ''; errorStep.value = null; },
    });
}

const panels = computed(() => [
    { title: 'Rekod kes', role: 'Eksekutif HR / Pengurus HR', status: 'Direkodkan', action: null },
    { title: 'Semak rekod pekerjaan dan tarikh', role: 'Pengurus HR', status: props.case.validation ? 'Disemak' : 'Belum disemak', action: 'validate' },
    { title: 'Kira impak kelayakan', role: 'Sistem · dimulakan oleh Pengurus HR', status: props.case.calculation ? 'Dikira' : 'Belum dikira', action: 'calculate' },
    { title: 'Sahkan had penuh Tabung', role: 'Pengurus HR', status: props.case.cap ? 'Disahkan' : 'Belum disahkan', action: 'cap' },
    { title: 'Sediakan top-up AL', role: 'Eksekutif HR / Pengurus HR', status: props.case.adjustment ? 'Disediakan' : 'Belum disediakan', action: 'prepare' },
    { title: 'Semak dan putuskan top-up AL', role: 'Pengurus HR bebas', status: props.case.adjustment?.status === 'APPROVED' ? 'Diluluskan' : props.case.adjustment?.status === 'REJECTED' ? 'Ditolak' : 'Belum diputuskan', action: 'approve' },
    { title: 'Pos dan rekod audit', role: 'Sistem', status: props.case.adjustment?.posting ? 'Direkodkan' : props.case.adjustment?.status === 'REJECTED' ? 'Top-up ditolak' : 'Belum direkodkan', action: null },
] as const);
</script>

<template>
    <PromotionWorkspace :access="access" :title="reference(props.case.id) + ' · Pelarasan Kenaikan Pangkat'">
        <header class="space-y-2">
            <Link :href="promotionPath" :class="back">Kembali ke senarai kes</Link>
            <h1 class="text-2xl font-semibold tracking-tight">Kes {{ reference(props.case.id) }}</h1>
            <p class="font-medium">{{ props.case.employee.display_name }} <span :class="muted">· {{ props.case.employee.employee_no }}</span></p>
            <p :class="muted">{{ props.case.employment ? 'Tarikh kuat kuasa direkod' : 'Tarikh kuat kuasa cadangan' }} {{ date(props.case.effective_on) }} · {{ props.case.validation ? 'Rekod pekerjaan telah dilink' : props.case.employment ? 'Rekod pekerjaan ditemui, menunggu semakan HR' : 'Menunggu rekod pekerjaan' }}</p>
        </header>

        <ol aria-label="Langkah pelarasan" class="space-y-3">
            <li v-for="(panel, index) in panels" :key="panel.title" class="space-y-3 rounded-xl border border-border bg-card p-3.5 sm:p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">{{ index + 1 }}. {{ panel.title }}</h2>
                        <p class="text-xs text-muted-foreground">{{ panel.role }}</p>
                    </div>
                    <span class="rounded-md bg-secondary px-2 py-1 text-xs font-semibold text-secondary-foreground">{{ panel.status }}</span>
                </div>
                <template v-if="index === 0">
                    <p :class="muted">{{ props.case.record.actor }} · {{ moment(props.case.record.at) }}</p>
                    <p :class="muted">Kes ini mengurus impak cuti. HR mengesahkan kenaikan pangkat melalui urusan pekerjaan.</p>
                </template>
                <template v-else-if="index === 1">
                    <dl v-if="props.case.employment" class="grid gap-3 rounded-md bg-muted/50 p-3 text-sm sm:grid-cols-2">
                        <div><dt class="font-medium">Jawatan / kategori asal</dt><dd :class="muted">{{ props.case.employment.old_position ?? 'Jawatan tidak direkod' }} / {{ props.case.employment.old_category }}</dd></div>
                        <div><dt class="font-medium">Jawatan / kategori baharu</dt><dd :class="muted">{{ props.case.employment.new_position ?? 'Jawatan tidak direkod' }} / {{ props.case.employment.new_category }}</dd></div>
                    </dl>
                    <p v-else :class="muted">Tiada rekod pekerjaan yang sepadan dengan pekerja dan tarikh ini.</p>
                    <p v-if="props.case.validation" :class="[muted, 'wrap-anywhere']">{{ props.case.validation.actor }} · {{ moment(props.case.validation.at) }} · Rujukan {{ props.case.validation.reference }}</p>
                    <label v-if="actions.validate?.enabled" :class="[field, 'max-w-lg']"><span>Rujukan pengesahan pekerjaan HR</span><input v-model="evidence" :disabled="form.processing" :class="input" maxlength="120" placeholder="Contoh: HR/KP/2026/001" /></label>
                    <PromotionAction :action="actions.validate" label="Sahkan padanan rekod pekerjaan" :busy="form.processing" :missing="evidenceTooLong ? 'Ringkaskan rujukan kepada 120 bait.' : evidence.trim() ? '' : 'Masukkan rujukan pengesahan HR.'" @act="submit('validate')" />
                </template>
                <template v-else-if="index === 2">
                    <template v-if="props.case.calculation">
                        <p :class="muted">Sistem · {{ moment(props.case.calculation.at) }}<span v-if="props.case.calculation.actor"> · Dimulakan oleh {{ props.case.calculation.actor }}</span></p>
                        <dl class="grid grid-cols-2 gap-3 rounded-md bg-muted/50 p-3 text-sm lg:grid-cols-4">
                            <div><dt :class="muted">Kelayakan asal</dt><dd class="font-semibold">{{ days(props.case.calculation.old_rate_units) }}</dd></div>
                            <div><dt :class="muted">Kadar penuh baharu</dt><dd class="font-semibold">{{ days(props.case.calculation.new_rate_units) }}</dd></div>
                            <div><dt :class="muted">Kelayakan selepas prorata</dt><dd class="font-semibold">{{ days(props.case.calculation.prorated_units) }}</dd></div>
                            <div><dt :class="muted">Top-up AL</dt><dd class="font-semibold">+{{ days(props.case.calculation.adjustment_units) }}</dd></div>
                        </dl>
                    </template>
                    <p :class="muted">Kiraan menggunakan kadar kategori yang disahkan dan bilangan hari kalendar sebelum dan selepas kenaikan pangkat.</p>
                    <PromotionAction :action="actions.calculate" :label="props.case.calculation ? 'Kira semula impak' : 'Kira impak'" :busy="form.processing" @act="submit('calculate')" />
                </template>
                <template v-else-if="index === 3">
                    <p v-if="props.case.cap" :class="[muted, 'wrap-anywhere']">{{ days(props.case.cap.units) }} berkuat kuasa {{ date(props.case.effective_on) }} · {{ props.case.cap.actor }} · {{ moment(props.case.cap.at) }} · Rujukan {{ props.case.cap.reference }}</p>
                    <p v-else-if="props.case.calculation" :class="muted">Had penuh {{ days(props.case.calculation.new_rate_units) }} pada {{ date(props.case.effective_on) }}. Baki sebenar Tabung kekal.</p>
                    <p v-if="props.case.existingCap" :class="muted">Had yang sepadan telah direkodkan. Link pengesahan tersebut kepada kes ini.</p>
                    <div v-else-if="actions.cap?.enabled" class="grid max-w-3xl gap-3 sm:grid-cols-2">
                        <label :class="field"><span>Nombor dokumen (pilihan)</span><input v-model="capDocument" :disabled="form.processing" :class="input" maxlength="40" /></label>
                        <label :class="field"><span>Catatan pengesahan had</span><input v-model="capNotes" :disabled="form.processing" :class="input" maxlength="100" /></label>
                    </div>
                    <PromotionAction :action="actions.cap" :label="props.case.existingCap ? 'Link pengesahan had' : 'Sahkan had Tabung'" :busy="form.processing" :missing="props.case.existingCap ? '' : capTooLong ? 'Ringkaskan rujukan kepada 120 bait.' : capNotes.trim() ? '' : 'Masukkan catatan pengesahan had.'" @act="submit('cap')" />
                </template>
                <template v-else-if="index === 4">
                    <template v-if="props.case.adjustment">
                        <p :class="[muted, 'wrap-anywhere']">Pelarasan #{{ props.case.adjustment.id }} · {{ props.case.adjustment.actor }} · {{ moment(props.case.adjustment.at) }} · Rujukan {{ props.case.adjustment.reference }}</p>
                        <p :class="[muted, 'wrap-anywhere']">{{ props.case.adjustment.reason }}</p>
                        <dl class="grid grid-cols-2 gap-3 rounded-md bg-muted/50 p-3 text-sm lg:grid-cols-4">
                            <div><dt :class="muted">AL sebelum</dt><dd class="font-semibold">{{ days(props.case.adjustment.before) }}</dd></div>
                            <div><dt :class="muted">AL jika diluluskan</dt><dd class="font-semibold">{{ days(props.case.adjustment.before + props.case.adjustment.units) }}</dd></div>
                            <div><dt :class="muted">Tempahan menunggu</dt><dd class="font-semibold">{{ days(props.case.adjustment.pending) }}</dd></div>
                            <div><dt :class="muted">AL tersedia jika diluluskan</dt><dd class="font-semibold">{{ days(props.case.adjustment.before + props.case.adjustment.units - props.case.adjustment.pending) }}</dd></div>
                        </dl>
                    </template>
                    <PromotionAction :action="actions.prepare" label="Sediakan atau link top-up AL" :busy="form.processing" @act="submit('prepare')" />
                </template>
                <template v-else-if="index === 5">
                    <p v-if="approval" :class="[muted, 'wrap-anywhere']">{{ approval.actor }} · {{ moment(approval.at) }} · {{ approval.reason }}</p>
                    <label v-if="actions.approve?.enabled || actions.reject?.enabled" :class="[field, 'max-w-lg']"><span>Sebab keputusan</span><textarea v-model="decisionReason" :disabled="form.processing" :class="input" rows="2" maxlength="500" /></label>
                    <div class="flex flex-wrap gap-x-4 gap-y-2">
                        <PromotionAction :action="actions.approve" label="Lulus dan pos top-up" :busy="form.processing" :missing="decisionReason.trim() ? '' : 'Masukkan sebab keputusan.'" @act="submit('approve')" />
                        <PromotionAction :action="actions.reject" label="Tolak top-up" :busy="form.processing" :missing="decisionReason.trim() ? '' : 'Masukkan sebab keputusan.'" secondary @act="submit('reject')" />
                    </div>
                </template>
                <template v-else>
                    <p v-if="props.case.adjustment?.posting" :class="muted">
                        Lejar #{{ props.case.adjustment.posting.entry }} · {{ moment(props.case.adjustment.posting.at) }} · Baki AL {{ days(props.case.adjustment.posting.before) }} → {{ days(props.case.adjustment.posting.after) }}
                    </p>
                    <p v-else :class="muted">Sistem mempos top-up sekali semasa kelulusan dan menyimpan jejak audit.</p>
                    <dl v-if="props.case.balances" class="grid grid-cols-2 gap-3 rounded-md bg-muted/50 p-3 text-sm lg:grid-cols-4">
                        <div><dt :class="muted">Baki AL semasa</dt><dd class="font-semibold">{{ days(props.case.balances.annual_half_day_units) }}</dd></div>
                        <div><dt :class="muted">Tempahan AL menunggu</dt><dd class="font-semibold">{{ days(props.case.balances.pending_units) }}</dd></div>
                        <div><dt :class="muted">AL tersedia</dt><dd class="font-semibold">{{ days(props.case.balances.annual_half_day_units - props.case.balances.pending_units) }}</dd></div>
                        <div><dt :class="muted">Baki sebenar Tabung</dt><dd class="font-semibold">{{ days(props.case.balances.tabung_half_day_units) }}</dd></div>
                    </dl>
                    <p :class="muted">Cuti yang telah diluluskan kekal. Baki tersedia mengambil kira tempahan cuti yang masih menunggu.</p>
                </template>
                <template v-if="errorStep && (panel.action === errorStep || (index === 5 && errorStep === 'reject'))">
                    <p v-for="(error, key) in form.errors" :key="key" role="alert" class="text-sm text-destructive">{{ error }}</p>
                </template>
            </li>
        </ol>
    </PromotionWorkspace>
</template>
