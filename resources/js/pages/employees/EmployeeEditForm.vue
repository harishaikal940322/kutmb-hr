<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';

type Employee = {
    id: number;
    employee_no: string;
    display_name: string;
    service_start: string;
    confirmation_date: string | null;
    service_end: string | null;
};

const props = defineProps<{ employee: Employee }>();
const form = useForm({
    employee_no: props.employee.employee_no,
    display_name: props.employee.display_name,
    service_start: props.employee.service_start,
    confirmation_date: props.employee.confirmation_date ?? '',
    service_end: props.employee.service_end ?? '',
});

const inputClass = 'min-h-10 rounded-lg border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
const buttonClass = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function submit() {
    form.patch('/employees/' + props.employee.id, {
        preserveScroll: true,
        errorBag: 'employee-' + props.employee.id,
    });
}
</script>

<template>
    <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <label class="grid gap-1.5 text-sm font-medium">
            Nombor pekerja
            <input v-model="form.employee_no" :class="inputClass" required maxlength="64" />
            <span v-if="form.errors.employee_no" class="text-xs font-normal text-destructive">{{ form.errors.employee_no }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Nama penuh
            <input v-model="form.display_name" :class="inputClass" required maxlength="255" />
            <span v-if="form.errors.display_name" class="text-xs font-normal text-destructive">{{ form.errors.display_name }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Tarikh mula perkhidmatan
            <input v-model="form.service_start" :class="inputClass" type="date" required />
            <span v-if="form.errors.service_start" class="text-xs font-normal text-destructive">{{ form.errors.service_start }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Tarikh pengesahan
            <input v-model="form.confirmation_date" :class="inputClass" type="date" />
            <span v-if="form.errors.confirmation_date" class="text-xs font-normal text-destructive">{{ form.errors.confirmation_date }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Tarikh tamat perkhidmatan
            <input v-model="form.service_end" :class="inputClass" type="date" readonly />
            <span class="text-xs font-normal text-muted-foreground">Tetapkan melalui <Link :href="'/employees/promotions/exits?q='+encodeURIComponent(employee.employee_no)" class="font-medium text-primary">Tamat Perkhidmatan</Link>.</span>
            <span v-if="form.errors.service_end" class="text-xs font-normal text-destructive">{{ form.errors.service_end }}</span>
        </label>
        <div class="flex items-end sm:col-span-2">
            <button type="submit" :disabled="form.processing" :class="buttonClass">
                {{ form.processing ? 'Menyimpan…' : 'Simpan perubahan' }}
            </button>
        </div>
    </form>
</template>
