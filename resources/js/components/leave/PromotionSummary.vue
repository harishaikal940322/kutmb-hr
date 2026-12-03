<script setup lang="ts">
import { computed } from 'vue';

export type PromotionDetails = {
    old_position: string | null;
    new_position: string | null;
    old_category: string;
    new_category: string;
    effective_on: string;
    old_entitlement_units: number;
    prorated_units: number;
    adjustment_units: number;
    annual_balance_units: number;
    annual_available_units: number;
    tabung_balance_units: number;
    new_cap_units: number;
};

const props = defineProps<{ details: PromotionDetails }>();
const days = (units: number) => `${units / 2} hari`;
const position = (office: string | null, category: string) =>
    `${office ?? 'Jawatan khusus tidak direkodkan'} · ${category}`;

const fields = computed(() => {
    const d = props.details;
    return [
        ['Jawatan dan kategori asal', position(d.old_position, d.old_category)],
        ['Jawatan dan kategori baharu', position(d.new_position, d.new_category)],
        ['Tarikh kuat kuasa', d.effective_on],
        ['Kelayakan AL asal', days(d.old_entitlement_units)],
        ['Kelayakan AL selepas prorata', days(d.prorated_units)],
        ['Pelarasan kelayakan', days(d.adjustment_units)],
        ['Baki AL semasa', days(d.annual_balance_units)],
        ['Baki Tabung Cuti semasa', days(d.tabung_balance_units)],
        ['Had baharu Tabung Cuti', days(d.new_cap_units)],
    ];
});
</script>

<template>
    <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <div v-for="[label, value] in fields" :key="label">
            <dt class="text-sm text-muted-foreground">{{ label }}</dt>
            <dd class="mt-1 break-words text-sm font-medium">{{ value }}</dd>
        </div>
    </dl>
    <p class="mt-3 text-sm text-muted-foreground">
        AL tersedia selepas tempahan pending: {{ days(details.annual_available_units) }}
    </p>
</template>
