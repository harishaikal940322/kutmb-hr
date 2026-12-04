<script setup lang="ts">
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import VersionCancellationForm from './VersionCancellationForm.vue';
import CalendarCancellationForm from './CalendarCancellationForm.vue';
import CalendarDayEditForm from './CalendarDayEditForm.vue';
import CalendarDayForm from './CalendarDayForm.vue';
import CalendarSimulationForm from './CalendarSimulationForm.vue';
import CalendarImpactPanel from './CalendarImpactPanel.vue';
import CalendarReviewPanel from './CalendarReviewPanel.vue';
type Version = {
    id: number; label: string; effective_from: string; effective_to: string | null;
    confirmed_at: string | null; confirmed_by: number | null; overlapping_ids: number[];
    superseded_by: number | null;
    cancelled_at: string | null; cancelled_by: number | null;
};
type Day = {
    id: number; calendar_version_id: number; date: string; name: string; kind: string;
    original_day_id: number | null; cancelled_at: string | null; cancelled_by: number | null;
};
type History = { id: number; calendar_day_id: number; previous_date: string; previous_name: string; created_at: string };
const props = defineProps<{ access: AnnualAccess; versions: Version[]; days: Day[]; history: History[]; canSimulate: boolean; canViewImpact: boolean; selectedVersionId: number | null }>();
const form = useForm({ label: '', effective_from: '', effective_to: '' });
const showCreate = ref(!props.versions.length);
const selectedId = ref<number | null>(props.versions.find(v => v.id === props.selectedVersionId)?.id ?? props.versions[0]?.id ?? null);
const amendment = useForm({});
const amendmentReason = computed(() => {
    const v = selected.value;
    if (!v || !confirmed(v) || cancelled(v) || !v.effective_to || v.superseded_by) return 'Pilih versi disahkan yang masih berkuat kuasa dengan tempoh lengkap.';
    if (props.versions.some(other => other.id !== v.id && other.effective_from === v.effective_from && other.effective_to === v.effective_to && !confirmed(other) && !cancelled(other))) return 'Draf aktif untuk tempoh ini sudah wujud.';
    return '';
});
function createAmendment() {
    if (!selected.value || amendmentReason.value || amendment.processing) return;
    amendment.post(`/leave/calendar-drafts/${selected.value.id}/amendment`, {
        preserveScroll: true, errorBag: 'calendar-amendment',
        onSuccess: () => {
            if (props.selectedVersionId) selectVersion(props.selectedVersionId);
        },
    });
}
const tabs = [{id:'days',label:'Tarikh cuti'},{id:'impact',label:'Semakan impak'},{id:'review',label:'Kes rekonsiliasi'},{id:'confirmation',label:'Pengesahan & status'},{id:'history',label:'Sejarah perubahan'}] as const;
const tab = ref<(typeof tabs)[number]['id']>('days');
const selectedDayId = ref<number | null>(null);
const showAdd = ref(false);
const versionPage = ref(1);
const dayPage = ref(1);
const historyPage = ref(1);
const query = ref('');
const kind = ref('all');
const status = ref('all');
const pageSize = 10;
const field = 'grid min-w-0 gap-1 text-sm';
const input = 'min-h-10 w-full rounded-lg border border-input bg-background px-3 text-sm';
const primary = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50';
const secondary = 'inline-flex min-h-9 items-center justify-center rounded-lg border border-input px-3 text-sm font-medium hover:bg-muted disabled:cursor-not-allowed disabled:opacity-50';
function cancelled(row: Version | Day) { return !!(row.cancelled_at || row.cancelled_by); }
function confirmed(row: Version) { return !!(row.confirmed_at || row.confirmed_by); }
function versionStatus(row: Version) { return cancelled(row) ? 'Dibatalkan' : row.superseded_by ? 'Diganti · Sejarah' : confirmed(row) ? 'Disahkan (simulasi)' : 'Draf'; }
const selected = computed(() => props.versions.find(row => row.id === selectedId.value));
const versionDays = computed(() => props.days.filter(day => day.calendar_version_id === selectedId.value));
const editable = computed(() => !!selected.value && !confirmed(selected.value) && !cancelled(selected.value));
const filteredDays = computed(() => versionDays.value.filter(day =>
    (kind.value === 'all' || day.kind === kind.value) &&
    (status.value === 'all' || (status.value === 'cancelled') === cancelled(day)) &&
    (!query.value.trim() || (day.name + ' ' + day.date).toLocaleLowerCase().includes(query.value.trim().toLocaleLowerCase()))
));
const selectedDay = computed(() => versionDays.value.find(day => day.id === selectedDayId.value));
const changes = computed(() => props.history.filter(entry => versionDays.value.some(day => day.id === entry.calendar_day_id)));
const activeHolidays = computed(() => versionDays.value.filter(day => day.kind === 'holiday' && !cancelled(day)).length);
const activeReplacements = computed(() => versionDays.value.filter(day => day.kind === 'replacement' && !cancelled(day)).length);
const cancelledDays = computed(() => versionDays.value.filter(cancelled).length);
const createReason = computed(() => form.processing ? 'Draf sedang disimpan.' : !form.label.trim() || !form.effective_from ? 'Isi nama dan tarikh mula versi.' : form.effective_to && form.effective_to < form.effective_from ? 'Tarikh tamat mesti pada atau selepas tarikh mula.' : '');
const confirmReason = computed(() => {
    const v = selected.value;
    if (!v) return 'Pilih versi kalendar.';
    if (confirmed(v)) return 'Versi telah disahkan dan terkunci.';
    if (cancelled(v)) return 'Pulihkan versi draf terlebih dahulu.';
    if (!v.effective_to || v.effective_to < v.effective_from) return 'Pengesahan memerlukan tarikh mula dan tamat yang sah.';
    if (props.versions.some(other => other.id !== v.id && other.effective_from <= v.effective_to! && (!other.effective_to || other.effective_to >= v.effective_from) && (confirmed(other) || (!!other.cancelled_at !== !!other.cancelled_by)))) return 'Tempoh bertindih dengan versi disahkan atau tidak konsisten.';
    return '';
});
function original(day: Day) { return versionDays.value.find(row => row.id === day.original_day_id); }
function cancellationReason(day: Day) {
    if (!editable.value) return 'Versi tidak boleh diubah.';
    if (!cancelled(day) && versionDays.value.some(row => row.original_day_id === day.id && !cancelled(row))) return 'Batalkan cuti gantian yang berkaitan dahulu.';
    if (cancelled(day) && day.kind === 'replacement' && (!original(day) || cancelled(original(day)!))) return 'Pulihkan cuti umum asal dahulu.';
    return '';
}
function slice<T>(rows: T[], page: number) { return rows.slice((page - 1) * pageSize, page * pageSize); }
function clamp(page: number, total: number) { return Math.max(1, Math.min(page, Math.ceil(total / pageSize))); }
function selectVersion(id: number) {
    if (id === selectedId.value) return;
    selectedId.value = id; tab.value = 'days'; selectedDayId.value = null; showAdd.value = false;
    query.value = ''; kind.value = 'all'; status.value = 'all'; dayPage.value = 1; historyPage.value = 1;
}
watch(() => props.versions, rows => {
    versionPage.value = clamp(versionPage.value, rows.length);
    if (!rows.some(row => row.id === selectedId.value)) {
        if (rows[0]) selectVersion(rows[0].id); else selectedId.value = null;
    }
});
watch([query, kind, status], () => { dayPage.value = 1; });
watch(filteredDays, rows => { dayPage.value = clamp(dayPage.value, rows.length); });
watch(changes, rows => { historyPage.value = clamp(historyPage.value, rows.length); });
function submit() {
    if (createReason.value) return;
    const previousIds = new Set(props.versions.map(row => row.id));
    form.post('/leave/calendar-drafts', {
        preserveScroll: true, errorBag: 'calendar-version',
        onSuccess: () => {
            form.reset(); showCreate.value = false;
            const created = props.versions.find(row => !previousIds.has(row.id));
            if (created) {
                selectVersion(created.id);
                versionPage.value = Math.floor(props.versions.indexOf(created) / pageSize) + 1;
            }
        },
    });
}
</script>

<template>
    <Head title="Draf Kalendar Cuti" />
    <div class="@container/leave-module mx-auto w-full max-w-[100rem]">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:gap-5 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" active="calendar" />
            <main class="min-w-0 space-y-4">
                <header class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 class="text-2xl font-semibold tracking-tight">Kalendar &amp; Cuti Umum</h1>
                        <p class="mt-1 text-sm text-muted-foreground">Urus versi kalendar, cuti umum, cuti gantian dan pengesahan simulasi.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Link v-if="canSimulate" href="/leave/session-simulation" :class="secondary">Simulasi sesi</Link>
                        <button type="button" :class="primary" :aria-expanded="showCreate" aria-controls="new-calendar" @click="showCreate = !showCreate">{{ showCreate ? 'Tutup borang' : '+ Versi draf baharu' }}</button>
                    </div>
                </header>
                <p class="rounded-lg border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">Persekitaran pembangunan · Data sintetik. Draf tidak mengubah permohonan cuti. Pengesahan adalah untuk simulasi tempatan sahaja.</p>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div v-for="item in [{label:'Jumlah versi',value:versions.length},{label:'Draf aktif',value:versions.filter(v=>!confirmed(v)&&!cancelled(v)).length},{label:'Disahkan',value:versions.filter(v=>confirmed(v)&&!cancelled(v)).length},{label:'Dibatalkan',value:versions.filter(cancelled).length}]" :key="item.label" class="rounded-lg border border-border bg-card px-3 py-2.5">
                        <p class="text-xs text-muted-foreground">{{ item.label }}</p><p class="mt-1 text-xl font-semibold tabular-nums">{{ item.value }}</p>
                    </div>
                </div>
                <section v-show="showCreate" id="new-calendar" class="space-y-3 rounded-xl border border-border bg-card p-4">
                    <div><h2 class="font-semibold">Cipta versi draf</h2><p class="text-xs text-muted-foreground">Tetapkan tempoh kalendar dahulu, kemudian tambah tarikh cuti.</p></div>
                    <form class="space-y-3" @submit.prevent="submit">
                        <label :class="field">Nama versi<input v-model="form.label" :class="input" maxlength="255" placeholder="Contoh: Kalendar Cuti 2027" required /><span v-if="form.errors.label" class="text-destructive">{{ form.errors.label }}</span></label>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label :class="field">Mula berkuat kuasa<input v-model="form.effective_from" :class="input" type="date" required /><span v-if="form.errors.effective_from" class="text-destructive">{{ form.errors.effective_from }}</span></label>
                            <label :class="field">Tamat berkuat kuasa (pilihan)<input v-model="form.effective_to" :class="input" type="date" :min="form.effective_from || undefined" /><span v-if="form.errors.effective_to" class="text-destructive">{{ form.errors.effective_to }}</span></label>
                        </div>
                        <div class="flex flex-wrap items-center gap-3"><button :class="primary" type="submit" :disabled="!!createReason">Tambah versi draf</button><p v-if="createReason" class="text-xs text-muted-foreground">{{ createReason }}</p></div>
                    </form>
                </section>
                <section class="overflow-hidden rounded-xl border border-border bg-card">
                    <div class="border-b border-border px-3 py-3"><h2 class="font-semibold">Versi kalendar</h2><p class="text-xs text-muted-foreground">Pilih satu versi untuk mengurus tarikhnya.</p></div>
                    <div tabindex="0" role="region" aria-label="Senarai versi kalendar" class="overflow-x-auto">
                        <table class="w-full min-w-[36rem] text-left text-sm">
                            <thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Nama versi</th><th scope="col" class="px-3 py-2">Tempoh</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Tarikh aktif</th><th scope="col" class="px-3 py-2">Tindakan</th></tr></thead>
                            <tbody class="divide-y divide-border">
                                <tr v-for="version in slice(versions, versionPage)" :key="version.id" :class="selectedId === version.id ? 'bg-primary/5' : ''">
                                    <th scope="row" class="px-3 py-2 font-medium">{{ version.label }}<span v-if="version.overlapping_ids.length" class="block text-xs text-destructive">{{ version.overlapping_ids.length }} pertindihan</span></th>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ version.effective_from }}<span class="block text-xs text-muted-foreground">{{ version.effective_to ?? 'Terbuka' }}</span></td>
                                    <td class="px-3 py-2"><span class="rounded bg-muted px-2 py-1 text-xs font-medium">{{ versionStatus(version) }}</span></td>
                                    <td class="px-3 py-2 tabular-nums">{{ days.filter(day => day.calendar_version_id === version.id && !cancelled(day)).length }}</td>
                                    <td class="px-3 py-2"><button type="button" class="min-h-8 rounded-md px-2 text-sm font-medium text-primary hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring" :aria-pressed="selectedId===version.id" @click="selectVersion(version.id)">{{ selectedId === version.id ? 'Dipilih' : 'Lihat versi' }}</button></td>
                                </tr>
                                <tr v-if="!versions.length"><td colspan="5" class="px-3 py-4 text-muted-foreground">Belum ada versi. Cipta versi draf baharu untuk bermula.</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <CompactTablePagination label="Halaman versi kalendar" :total="versions.length" :page="versionPage" :page-size="pageSize" @change="versionPage=$event" />
                </section>

                <section v-if="selected" :key="selected.id" class="space-y-4 rounded-xl border border-border bg-card p-3 sm:p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div><p class="text-xs font-medium text-muted-foreground">Versi dipilih</p><h2 class="text-lg font-semibold">{{ selected.label }}</h2><p class="text-xs text-muted-foreground">{{ selected.effective_from }} hingga {{ selected.effective_to ?? 'terbuka' }}</p></div>
                        <span class="rounded-md bg-muted px-2 py-1 text-xs font-semibold">{{ versionStatus(selected) }}</span>
                    </div>
                    <p v-if="selected.overlapping_ids.length" class="rounded-lg border border-border bg-muted/30 p-2 text-sm text-muted-foreground">Tempoh bertindih dengan {{ selected.overlapping_ids.length }} versi lain. Semak sebelum pengesahan.</p>
                    <nav class="flex flex-wrap gap-1 border-b border-border" aria-label="Butiran versi kalendar">
                        <button v-for="item in tabs.filter(item => (item.id !== 'impact' && item.id !== 'review') || canViewImpact)" :key="item.id" type="button" class="min-h-10 border-b-2 px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring" :class="tab===item.id?'border-primary text-primary':'border-transparent text-muted-foreground hover:text-foreground'" :aria-current="tab===item.id?'page':undefined" @click="tab=item.id">{{ item.label }}</button>
                    </nav>
                    <div v-show="tab==='days'" class="space-y-3">
                        <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm"><span>Cuti umum <strong>{{ activeHolidays }}</strong></span><span>Cuti gantian <strong>{{ activeReplacements }}</strong></span><span class="text-muted-foreground">Dibatalkan <strong>{{ cancelledDays }}</strong></span></div>
                        <div class="flex flex-wrap items-end justify-between gap-2">
                            <div class="flex flex-1 flex-wrap gap-2">
                                <label :class="[field,'min-w-[10rem] flex-1']">Cari tarikh atau nama<input v-model="query" :class="input" type="search" placeholder="Cari cuti..." /></label>
                                <label :class="field">Jenis<select v-model="kind" :class="input"><option value="all">Semua jenis</option><option value="holiday">Cuti umum</option><option value="replacement">Cuti gantian</option></select></label>
                                <label :class="field">Status<select v-model="status" :class="input"><option value="all">Semua</option><option value="active">Aktif</option><option value="cancelled">Dibatalkan</option></select></label>
                            </div>
                            <button type="button" :class="primary" :disabled="!editable" :aria-expanded="showAdd && editable" @click="showAdd=!showAdd">{{ showAdd && editable ? 'Tutup borang' : '+ Tambah tarikh' }}</button>
                        </div>
                        <p v-if="!editable" class="text-xs text-muted-foreground">{{ confirmed(selected) ? 'Versi disahkan dan terkunci; tarikh tidak boleh diubah.' : 'Pulihkan versi draf dahulu untuk mengubah tarikh.' }}</p>
                        <div v-if="editable" v-show="showAdd" class="space-y-2"><h3 class="text-sm font-semibold">Tambah cuti umum atau cuti gantian</h3><CalendarDayForm :version-id="selected.id" :effective-from="selected.effective_from" :effective-to="selected.effective_to" :days="versionDays" /></div>
                        <div class="overflow-hidden rounded-lg border border-border">
                            <div tabindex="0" role="region" aria-label="Senarai tarikh cuti" class="overflow-x-auto">
                                <table class="w-full min-w-[36rem] text-left text-sm">
                                    <thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Tarikh</th><th scope="col" class="px-3 py-2">Nama cuti</th><th scope="col" class="px-3 py-2">Jenis</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Tindakan</th></tr></thead>
                                    <tbody class="divide-y divide-border">
                                        <tr v-for="day in slice(filteredDays,dayPage)" :key="day.id" :class="selectedDayId===day.id?'bg-primary/5':''">
                                            <td class="px-3 py-2 whitespace-nowrap tabular-nums">{{ day.date }}</td><th scope="row" class="px-3 py-2 font-medium">{{ day.name }}<span v-if="day.kind==='replacement'" class="block text-xs text-muted-foreground">Asal: {{ original(day)?.name ?? 'Semak rekod asal' }} · {{ original(day)?.date ?? '—' }}</span></th><td class="px-3 py-2">{{ day.kind==='holiday'?'Cuti umum':'Cuti gantian' }}</td><td class="px-3 py-2">{{ cancelled(day)?'Dibatalkan':'Aktif' }}</td><td class="px-3 py-2"><button type="button" class="min-h-8 rounded-md px-2 text-sm font-medium text-primary hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring" :aria-expanded="selectedDayId===day.id" @click="selectedDayId=selectedDayId===day.id?null:day.id">{{ selectedDayId===day.id?'Tutup':'Butiran' }}</button></td>
                                        </tr>
                                        <tr v-if="!filteredDays.length"><td colspan="5" class="px-3 py-4 text-muted-foreground">{{ versionDays.length?'Tiada tarikh sepadan dengan carian.':'Belum ada tarikh cuti dalam versi ini.' }}</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <CompactTablePagination label="Halaman tarikh cuti" :total="filteredDays.length" :page="dayPage" :page-size="pageSize" @change="dayPage=$event" />
                        </div>
                        <section v-if="selectedDay" :key="selectedDay.id" class="space-y-2 rounded-lg border border-border bg-muted/20 p-3">
                            <div class="flex items-start justify-between gap-2"><div><h3 class="font-semibold">{{ selectedDay.name }}</h3><p class="text-xs text-muted-foreground">{{ selectedDay.date }} · {{ cancelled(selectedDay)?'Dibatalkan':'Aktif' }}</p></div><button type="button" :class="secondary" @click="selectedDayId=null">Tutup</button></div>
                            <p v-if="cancelled(selectedDay)" class="text-xs text-muted-foreground">Tarikh dibatalkan tetapi masih diperuntukkan kepada rekod ini.</p>
                            <CalendarDayEditForm v-if="editable && !cancelled(selectedDay)" :version-id="selected.id" :day="selectedDay" />
                            <template v-else><button type="button" :class="secondary" disabled>Sunting tarikh draf</button><p class="text-xs text-muted-foreground">{{ editable?'Pulihkan tarikh dahulu.':'Versi tidak boleh diubah.' }}</p></template>
                            <CalendarCancellationForm v-if="!cancellationReason(selectedDay)" :version-id="selected.id" :day-id="selectedDay.id" :is-cancelled="cancelled(selectedDay)" />
                            <template v-else><button type="button" :class="secondary" disabled>{{ cancelled(selectedDay)?'Pulihkan tarikh':'Batalkan tarikh' }}</button><p class="text-xs text-muted-foreground">{{ cancellationReason(selectedDay) }}</p></template>
                        </section>
                    </div>
                    <CalendarImpactPanel v-if="canViewImpact && tab==='impact'" :key="selected.id" :version-id="selected.id" />
                    <CalendarReviewPanel v-if="canViewImpact && tab==='review'" :key="selected.id" :version-id="selected.id" />
                    <div v-show="tab==='confirmation'" class="space-y-3">
                        <h3 class="font-semibold">Semak dan sahkan versi</h3>
                        <ol class="space-y-2 rounded-lg border border-border p-3 text-sm">
                            <li>1. Versi draf direkodkan.</li><li>2. Semak semua cuti umum dan rujukan cuti gantian kepada cuti asal.</li><li>3. {{ confirmed(selected)?'Pengesahan simulasi direkodkan; versi terkunci.':'Sahkan kelengkapan data dan jalankan pengesahan simulasi.' }}</li>
                        </ol>
                        <p v-if="selected.confirmed_at" class="text-sm text-muted-foreground">Disahkan: {{ selected.confirmed_at }} · ID pegawai {{ selected.confirmed_by }}</p>
                        <p v-if="selected.superseded_by" class="text-sm text-muted-foreground">Versi ini diganti oleh kalendar #{{ selected.superseded_by }}. Rekod asal kekal sebagai sejarah.</p>
                        <div v-if="confirmed(selected)" class="space-y-2 rounded-lg border border-border p-3">
                            <h4 class="font-semibold">Pinda kalendar disahkan</h4>
                            <p class="text-xs text-muted-foreground">Cipta salinan draf untuk menyunting tarikh. Versi asal dan semua rekod cuti kekal tanpa perubahan.</p>
                            <button type="button" :class="primary" :disabled="!!amendmentReason || amendment.processing" @click="createAmendment">{{ amendment.processing ? 'Mencipta…' : 'Cipta draf pindaan' }}</button>
                            <p v-if="amendmentReason" class="text-xs text-muted-foreground">{{ amendmentReason }}</p>
                            <p v-for="error in amendment.errors" :key="error" class="text-xs text-destructive" role="alert">{{ error }}</p>
                        </div>
                        <CalendarSimulationForm v-if="!confirmReason" :version-id="selected.id" />
                        <template v-else><button :class="primary" type="button" disabled>Sahkan untuk simulasi</button><p class="text-xs text-muted-foreground">{{ confirmReason }}</p></template>
                        <div class="border-t border-border pt-3">
                            <h3 class="text-sm font-semibold">Status versi</h3>
                            <VersionCancellationForm v-if="!confirmed(selected)" kind="calendar" :version-id="selected.id" :is-cancelled="cancelled(selected)" />
                            <template v-else><button type="button" :class="secondary" disabled>Batalkan versi draf</button><p class="mt-1 text-xs text-muted-foreground">Versi yang disahkan tidak boleh dibatalkan.</p></template>
                            <p v-if="cancelled(selected)" class="mt-2 text-xs text-muted-foreground">Versi dibatalkan dan dikecualikan daripada semakan pertindihan.</p>
                        </div>
                    </div>
                    <div v-show="tab==='history'" class="space-y-2">
                        <h3 class="font-semibold">Sejarah suntingan tarikh</h3>
                        <div class="overflow-hidden rounded-lg border border-border">
                            <div tabindex="0" role="region" aria-label="Sejarah perubahan tarikh" class="overflow-x-auto">
                                <table class="w-full min-w-[34rem] text-left text-sm"><thead class="bg-secondary text-secondary-foreground"><tr><th scope="col" class="px-3 py-2">Rekod cuti</th><th scope="col" class="px-3 py-2">Tarikh sebelumnya</th><th scope="col" class="px-3 py-2">Nama sebelumnya</th><th scope="col" class="px-3 py-2">Direkod pada</th></tr></thead><tbody class="divide-y divide-border">
                                    <tr v-for="change in slice(changes,historyPage)" :key="change.id"><td class="px-3 py-2">{{ versionDays.find(day=>day.id===change.calendar_day_id)?.name ?? ('#'+change.calendar_day_id) }}</td><td class="px-3 py-2">{{ change.previous_date }}</td><td class="px-3 py-2">{{ change.previous_name }}</td><td class="px-3 py-2">{{ change.created_at }}</td></tr>
                                    <tr v-if="!changes.length"><td colspan="4" class="px-3 py-4 text-muted-foreground">Tiada sejarah suntingan tarikh untuk versi ini.</td></tr>
                                </tbody></table>
                            </div>
                            <CompactTablePagination label="Halaman sejarah perubahan" :total="changes.length" :page="historyPage" :page-size="pageSize" @change="historyPage=$event" />
                        </div>
                    </div>
                </section>
            </main>
        </div>
    </div>
</template>
