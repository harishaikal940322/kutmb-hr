<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
const props = defineProps<{ versionId: number; disabledReason: string | null }>();
const form = useForm({ reference: '', acknowledged: false });
function submit() {
    if (props.disabledReason || !form.reference.trim() || !form.acknowledged || form.processing) return;
    form.post('/leave/policy-drafts/' + props.versionId + '/confirm-entitlements', { preserveScroll: true, onSuccess: () => form.reset() });
}
</script>
<template>
    <form class="mt-3 space-y-2 rounded-lg border border-border bg-muted/20 p-3" @submit.prevent="submit">
        <h3 class="text-sm font-semibold">Sahkan versi kadar kelayakan</h3>
        <p class="text-xs text-muted-foreground">Versi dan band dikunci selepas pengesahan. Ini hanya mengaktifkan cadangan kadar dalam development, bukan kredit baki atau kelulusan HR rasmi.</p>
        <label class="block space-y-1 text-xs font-medium">Rujukan polisi / pengesahan<input v-model="form.reference" :disabled="!!disabledReason" maxlength="120" required class="block min-h-9 w-full rounded-md border border-input bg-background px-3 text-sm disabled:opacity-50" /></label>
        <label class="flex items-start gap-2 text-xs"><input v-model="form.acknowledged" :disabled="!!disabledReason" type="checkbox" class="mt-0.5 accent-primary" required /> Saya menyemak kategori, kadar, sempadan dan tempoh versi.</label>
        <p v-if="form.errors.reference" role="alert" class="text-xs text-destructive">{{ form.errors.reference }}</p>
        <p v-if="form.errors.acknowledged" role="alert" class="text-xs text-destructive">{{ form.errors.acknowledged }}</p>
        <div class="flex flex-wrap items-center gap-2"><button type="submit" class="min-h-9 rounded-md bg-primary px-3 text-sm font-medium text-primary-foreground disabled:opacity-50" :disabled="!!disabledReason || form.processing || !form.reference.trim() || !form.acknowledged">Sahkan kadar</button><p class="text-xs text-muted-foreground">{{ disabledReason ?? (!form.reference.trim() || !form.acknowledged ? 'Lengkapkan rujukan dan pengesahan.' : '') }}</p></div>
    </form>
</template>
