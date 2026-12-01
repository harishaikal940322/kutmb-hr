<script setup lang="ts">
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import NavUser from '@/components/NavUser.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);
</script>

<template>
    <header
        class="flex h-16 min-w-0 shrink-0 items-center justify-between gap-3 border-b border-border bg-card px-3 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 sm:px-4"
    >
        <div class="flex min-w-0 flex-1 items-center gap-2">
            <SidebarTrigger class="shrink-0" />
            <div v-if="breadcrumbs && breadcrumbs.length > 0" class="hidden min-w-0 sm:block">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </div>
        </div>
        <NavUser />
    </header>
</template>
