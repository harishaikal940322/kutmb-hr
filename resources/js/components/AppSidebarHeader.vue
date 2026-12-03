<script setup lang="ts">
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import NavUser from '@/components/NavUser.vue';
import { Link, usePage } from '@inertiajs/vue3';
import { Bell } from '@lucide/vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem } from '@/types';

const page = usePage<{ correctionNoticeCount?: number | null }>();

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
        <div class="flex shrink-0 items-center gap-2">
            <Link v-if="page.props.correctionNoticeCount != null" href="/leave/annual/correction-notices" class="relative flex size-10 items-center justify-center rounded-lg hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring" :aria-label="'Notifikasi Cuti Tahunan, '+page.props.correctionNoticeCount+' belum dibaca'" title="Notifikasi Cuti Tahunan">
                <Bell class="size-5" aria-hidden="true" />
                <span v-if="page.props.correctionNoticeCount > 0" class="absolute -right-1 -top-1 min-w-5 rounded-full bg-primary px-1 text-center text-xs text-primary-foreground">{{ Math.min(page.props.correctionNoticeCount,99) }}{{ page.props.correctionNoticeCount>99?'+':'' }}</span>
            </Link>
            <NavUser />
        </div>
    </header>
</template>
