<script setup lang="ts">
import { computed, useId } from 'vue';
import { button, muted } from './promotionDisplay';

const props = defineProps<{
    action?: { enabled: boolean; reason: string | null };
    label: string;
    busy: boolean;
    missing?: string;
    secondary?: boolean;
}>();
const emit = defineEmits<{ act: [] }>();
const reasonId = useId();
const reason = computed(() => props.busy ? 'Tindakan sedang diproses.' : props.action?.reason ?? props.missing ?? '');
</script>

<template>
    <div v-if="action" class="space-y-1">
        <button
            :class="[button, secondary && 'border border-input bg-background text-foreground']"
            type="button"
            :disabled="!action.enabled || !!reason"
            :aria-describedby="reason ? reasonId : undefined"
            @click="emit('act')"
        >{{ label }}</button>
        <p v-if="reason" :id="reasonId" :class="muted">{{ reason }}</p>
    </div>
</template>
