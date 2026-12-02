<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
type Category = { id: number; code: string; name: string };
type Rule = {
    id: number;
    category_id: number;
    band_description: string;
    annual_half_day_units: number | null;
    min_service_years: number | null; max_service_years: number | null;
    min_inclusive: boolean | number | null; max_inclusive: boolean | number | null;
};
const props = defineProps<{
    versionId: number;
    rule: Rule;
    categories: Category[];
}>();
const form = useForm({
    category_id: props.rule.category_id,
    min_service_years: props.rule.min_service_years == null ? '' : String(props.rule.min_service_years),
    max_service_years: props.rule.max_service_years == null ? '' : String(props.rule.max_service_years),
    min_inclusive: Boolean(props.rule.min_inclusive ?? true),
    max_inclusive: Boolean(props.rule.max_inclusive ?? false),
    band_description: props.rule.band_description,
    annual_half_day_units:
        props.rule.annual_half_day_units === null
            ? ''
            : String(props.rule.annual_half_day_units),
});
function submit() {
    form.transform((data) => ({
        ...data,
        min_service_years: data.min_service_years === '' ? null : data.min_service_years,
        max_service_years: data.max_service_years === '' ? null : data.max_service_years,
        annual_half_day_units:
            data.annual_half_day_units === ''
                ? null
                : data.annual_half_day_units,
    })).patch(
        `/leave/policy-drafts/${props.versionId}/entitlements/${props.rule.id}`,
        { preserveScroll: true, errorBag: `entitlement-edit-${props.rule.id}` },
    );
}
</script>
<template>
    <details class="mt-2 rounded-md border p-3">
        <summary class="cursor-pointer text-sm">Sunting cadangan</summary>
        <form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="submit">
            <label class="grid gap-1 text-sm"
                >Kategori aktif<select
                    v-model="form.category_id"
                    required
                    class="min-h-10 rounded-md border bg-background px-3"
                >
                    <option
                        v-for="category in categories"
                        :key="category.id"
                        :value="category.id"
                    >
                        {{ category.code }} — {{ category.name }}
                    </option></select
                ><span class="text-destructive">{{
                    form.errors.category_id
                }}</span></label
            >
            <label class="grid gap-1 text-sm"
                >Label tempoh (catatan)<input
                    v-model="form.band_description"
                    required
                    maxlength="255"
                    class="min-h-10 rounded-md border bg-background px-3"
                /><span class="text-destructive">{{
                    form.errors.band_description
                }}</span></label
            >
            <label class="grid gap-1 text-sm"
                >Unit separuh hari setahun (pilihan)<input
                    v-model="form.annual_half_day_units"
                    type="number"
                    min="0"
                    max="100000"
                    step="1"
                    class="min-h-10 rounded-md border bg-background px-3"
                /><span class="text-destructive">{{
                    form.errors.annual_half_day_units
                }}</span></label
            >
            <fieldset class="grid gap-2 rounded-md border border-border p-3 sm:col-span-2 sm:grid-cols-2">
                <legend class="px-1 text-xs font-semibold">Sempadan perkhidmatan</legend>
                <label class="grid gap-1 text-sm">Minimum (tahun)<input v-model="form.min_service_years" type="number" min="0" max="100" step="1" class="min-h-10 rounded-md border border-input bg-background px-3" /><span class="text-xs text-destructive">{{ form.errors.min_service_years }}</span></label>
                <label class="grid gap-1 text-sm">Maksimum (tahun, kosong = tiada had)<input v-model="form.max_service_years" type="number" min="0" max="100" step="1" class="min-h-10 rounded-md border border-input bg-background px-3" /><span class="text-xs text-destructive">{{ form.errors.max_service_years }}</span></label>
                <label class="flex items-center gap-2 text-xs"><input v-model="form.min_inclusive" type="checkbox" class="accent-primary" /> Termasuk tarikh ulang tahun minimum</label>
                <label class="flex items-center gap-2 text-xs"><input v-model="form.max_inclusive" type="checkbox" class="accent-primary" :disabled="form.max_service_years === ''" /> Termasuk tarikh ulang tahun maksimum</label>
                <p class="text-xs text-muted-foreground sm:col-span-2">Contoh bentuk band: lebih 2 tahun hingga kurang 5 tahun, minimum 2 dan maksimum 5 tanpa tanda termasuk. Ini contoh konfigurasi, bukan polisi baharu.</p>
            </fieldset>
            <button
                type="submit"
                :disabled="form.processing || !categories.length || !form.category_id || !form.band_description.trim()"
                class="min-h-10 rounded-md bg-primary px-4 text-primary-foreground disabled:opacity-50"
            >
                Simpan cadangan
            </button>
        </form>
    </details>
</template>
