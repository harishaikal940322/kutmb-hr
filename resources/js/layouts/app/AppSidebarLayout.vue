<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import StaffWorkspace from '@/components/StaffWorkspace.vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { activeStaffNavigation } from '@/lib/staffNavigation';
import { computed } from 'vue';
import { Toaster } from '@/components/ui/sonner';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

const { currentUrl } = useCurrentUrl();
const isStaffPage = computed(() => !!activeStaffNavigation(currentUrl.value));
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <StaffWorkspace v-if="isStaffPage"><slot /></StaffWorkspace>
            <slot v-else />
        </AppContent>
        <Toaster />
    </AppShell>
</template>
