<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';

type Reference = { id: number; code: string; name: string };

const props = defineProps<{
    employeeId: number;
    units: Reference[];
    categories: Reference[];
}>();
const form = useForm({ unit_id: '', category_id: '', effective_from: '', transfer_reference: '', transfer_confirmed: false });

const inputClass = 'min-h-10 rounded-lg border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
const buttonClass = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function submit() {
    form.post('/employees/' + props.employeeId + '/assignments', {
        preserveScroll: true,
        errorBag: 'assignment-' + props.employeeId,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <p class="rounded-lg bg-muted/50 px-3 py-2.5 text-xs leading-5 text-muted-foreground sm:col-span-2">
            Penempatan baharu akan menamatkan penempatan terbuka sebelumnya sehari sebelum tarikh mula.
        </p>
        <label class="grid gap-1.5 text-sm font-medium">
            Tarikh mula
            <input v-model="form.effective_from" :class="inputClass" required type="date" />
            <span v-if="form.errors.effective_from" class="text-xs font-normal text-destructive">{{ form.errors.effective_from }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Unit
            <select v-model="form.unit_id" :class="inputClass" required>
                <option value="">Pilih unit</option>
                <option v-for="unit in units" :key="unit.id" :value="unit.id">{{ unit.code }} — {{ unit.name }}</option>
            </select>
            <span v-if="form.errors.unit_id" class="text-xs font-normal text-destructive">{{ form.errors.unit_id }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Kategori
            <select v-model="form.category_id" :class="inputClass" required>
                <option value="">Pilih kategori</option>
                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.code }} — {{ category.name }}</option>
            </select>
            <span v-if="form.errors.category_id" class="text-xs font-normal text-destructive">{{ form.errors.category_id }}</span>
        </label>
        <fieldset class="space-y-2 rounded-lg border border-border p-3 sm:col-span-2">
            <legend class="px-1 text-sm font-semibold">Pengesahan HR jika bertukar unit</legend>
            <p class="text-xs text-muted-foreground">Isi untuk pertukaran unit sahaja. Kekalkan kategori asal; rekonsiliasi sokongan tertakluk tarikh kuat kuasa.</p>
            <input v-model="form.transfer_reference" :class="inputClass" class="w-full" maxlength="120" placeholder="Rujukan pengesahan pertukaran unit" />
            <label class="flex items-center gap-2 text-sm"><input v-model="form.transfer_confirmed" type="checkbox" /> Saya mengesahkan pertukaran unit ini.</label>
            <p v-if="form.errors.transfer_reference" class="text-xs text-destructive">{{ form.errors.transfer_reference }}</p>
        </fieldset>
        <div class="flex items-end sm:col-span-2">
            <button type="submit" :disabled="form.processing || !units.length || !categories.length" :class="buttonClass">
                {{ form.processing ? 'Menyimpan…' : 'Rekod penempatan' }}
            </button>
        </div>
    </form>
</template>
