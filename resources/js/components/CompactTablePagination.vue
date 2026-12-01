<script setup lang="ts">
import { computed } from 'vue';
const props = withDefaults(defineProps<{ total: number; page: number; pageSize: number; label: string; busy?: boolean }>(), { busy: false });
const emit = defineEmits<{ change: [page: number] }>();
const lastPage = computed(() => Math.max(1, Math.ceil(props.total / props.pageSize)));
const first = computed(() => props.total && props.page <= lastPage.value ? (props.page - 1) * props.pageSize + 1 : 0);
const last = computed(() => first.value ? Math.min(props.page * props.pageSize, props.total) : 0);
const pages = computed(() => {
    const start = Math.max(1, Math.min(props.page - 2, lastPage.value - 4));
    return Array.from({ length: Math.min(lastPage.value, 5) }, (_, i) => start + i);
});
const buttonClass = 'inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-input px-2 text-xs font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-40';
function go(page: number) {
    if (!props.busy && page >= 1 && page <= lastPage.value && page !== props.page) emit('change', page);
}
</script>
<template>
    <nav :aria-label="label" class="flex flex-wrap items-center justify-between gap-2 border-t border-border px-3 py-2">
        <p class="text-xs text-muted-foreground" aria-live="polite">{{ first }}–{{ last }} daripada {{ total }} rekod · Halaman {{ page }} / {{ lastPage }}</p>
        <div class="flex flex-wrap items-center gap-1">
            <button type="button" :class="buttonClass" :disabled="busy || page <= 1" @click="go(page - 1)">Sebelum</button>
            <button v-for="number in pages" :key="number" type="button" :class="[buttonClass, number === page ? 'border-primary bg-primary text-primary-foreground hover:bg-primary/90' : '']" :aria-current="number === page ? 'page' : undefined" :aria-label="'Halaman ' + number" :disabled="busy" @click="go(number)">{{ number }}</button>
            <button type="button" :class="buttonClass" :disabled="busy || page >= lastPage" @click="go(page + 1)">Seterusnya</button>
        </div>
    </nav>
</template>
