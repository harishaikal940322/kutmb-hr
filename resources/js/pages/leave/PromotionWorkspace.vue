<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AnnualLeaveNavigation, { type AnnualAccess } from './AnnualLeaveNavigation.vue';

defineProps<{ access: AnnualAccess; title: string }>();
</script>

<template>
    <Head :title="title" />
    <div class="@container/leave-module mx-auto w-full min-w-0 max-w-[100rem] bg-background text-foreground">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/leave-module:grid-cols-[14rem_minmax(0,1fr)]">
            <AnnualLeaveNavigation :access="access" active="promotions" />
            <section data-promotion-workspace class="min-w-0 space-y-4 px-1 py-2">
                <slot />
            </section>
        </div>
    </div>
</template>
