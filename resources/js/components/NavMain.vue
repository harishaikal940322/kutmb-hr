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

const props = defineProps<{
    items: NavItem[];
    moduleItems?: NavItem[];
    adminItems: NavItem[];
}>();

const { currentUrl, isCurrentUrl } = useCurrentUrl();
const isAnnualLeavePath = computed(() =>
    currentUrl.value === '/leave/annual' ||
    currentUrl.value.startsWith('/leave/annual/'),
);
function isModuleItemActive(item: NavItem) {
    return item.href === '/leave/annual'
        ? isAnnualLeavePath.value
        : isCurrentUrl(item.href);
}
const adminEntry = computed(() => props.adminItems[0]);
const isAdminActive = computed(() => administrationNavigation.some((item) => isCurrentUrl(item.href) || (item.section === 'roles' && isCurrentUrl('/administration/access/roles/create'))));
</script>

<template>
    <SidebarGroup class="px-2 py-0">
        <SidebarGroupLabel>Ruang Kerja</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="isModuleItemActive(item)"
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
                    :is-active="isCurrentUrl(item.href)"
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
