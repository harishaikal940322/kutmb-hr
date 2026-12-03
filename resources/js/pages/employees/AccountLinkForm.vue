<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';

type Account = { id: number; username: string };

const props = defineProps<{
    employeeId: number;
    linkedUserId: number | null;
    accounts: Account[];
}>();
const form = useForm({ user_id: '', reason: '' });

const inputClass = 'min-h-10 rounded-lg border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
const buttonClass = 'inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function submit() {
    form.transform((data) => ({
        ...data,
        user_id: props.linkedUserId ? null : data.user_id || null,
    })).put('/employees/' + props.employeeId + '/account', {
        preserveScroll: true,
        errorBag: 'account-' + props.employeeId,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <p v-if="linkedUserId" class="rounded-lg bg-muted/50 px-3 py-2.5 text-sm leading-5 text-muted-foreground sm:col-span-2">
            Akaun linked: <strong class="font-semibold text-foreground">{{ accounts.find((account) => account.id === linkedUserId)?.username ?? 'Tidak tersedia' }}</strong>. Unlink akaun ini sebelum memilih akaun lain.
        </p>
        <label v-else class="grid gap-1.5 text-sm font-medium">
            Akaun aktif
            <select v-model="form.user_id" :class="inputClass" required>
                <option value="">Pilih akaun</option>
                <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.username }}</option>
            </select>
            <span v-if="form.errors.user_id" class="text-xs font-normal text-destructive">{{ form.errors.user_id }}</span>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            Sebab
            <input v-model="form.reason" :class="inputClass" required maxlength="1000" />
            <span v-if="form.errors.reason" class="text-xs font-normal text-destructive">{{ form.errors.reason }}</span>
        </label>
        <div class="flex items-end sm:col-span-2">
            <button type="submit" :disabled="form.processing" :class="buttonClass">
                {{ form.processing ? 'Menyimpan…' : linkedUserId ? 'Unlink akaun' : 'Link akaun' }}
            </button>
        </div>
    </form>
</template>
