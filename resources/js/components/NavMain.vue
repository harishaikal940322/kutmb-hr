<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Settings2 } from '@lucide/vue';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { NavItem } from '@/types';
import { computed } from 'vue';
import { administrationNavigation } from '@/lib/systemAdministrationNavigation';
import { toUrl } from '@/lib/utils';

const props = defineProps<{
    items: NavItem[];
    moduleItems?: NavItem[];
    adminItems: NavItem[];
}>();

const { currentUrl } = useCurrentUrl();
function normalizePath(path: string) {
    let normalized = path.split('?')[0].split('#')[0];
    while (normalized.length > 1 && normalized.endsWith('/')) {
        normalized = normalized.slice(0, -1);
    }
    return normalized || '/';
}
function isNavigationItemActive(href: NavItem['href']) {
    const hrefValue = toUrl(href);

    if (!hrefValue) {
        return false;
    }

    const targetPath = normalizePath(hrefValue);
    const currentPath = normalizePath(currentUrl.value);

    if (targetPath === '/employees' && (currentPath === '/employees/promotions' || currentPath.startsWith('/employees/promotions/'))) {
        return false;
    }

    return targetPath === '/'
        ? currentPath === '/'
        : currentPath === targetPath || currentPath.startsWith(targetPath + '/');
}
const adminEntry = computed(() => props.adminItems[0]);
const isAdminActive = computed(() =>
    administrationNavigation.some((item) => isNavigationItemActive(item.href)),
);
</script>

<template>
    <SidebarGroup class="px-2 py-0">
        <SidebarGroupLabel>Ruang Kerja</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="isNavigationItemActive(item.href)"
                    :tooltip="item.title"
                >
                    <Link :href="item.href">
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
    <SidebarGroup v-if="moduleItems?.length" class="px-2 py-0">
        <SidebarGroupLabel>Modul Utama</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in moduleItems" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="isNavigationItemActive(item.href)"
                    :tooltip="item.title"
                >
                    <Link :href="item.href">
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
    <SidebarGroup v-if="adminEntry" class="px-2 py-0">
        <SidebarMenu>
            <SidebarMenuItem>
                <SidebarMenuButton as-child :is-active="isAdminActive" tooltip="Pentadbiran Sistem">
                    <Link :href="adminEntry.href">
                        <Settings2 />
                        <span>Pentadbiran Sistem</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
