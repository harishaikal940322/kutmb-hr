<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    CalendarDays,
    LayoutGrid,
    Menu as MenuIcon,
} from '@lucide/vue';
import { computed } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { staffMenuKeys, staffModuleNavigation } from '@/lib/staffNavigation';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';
import { administrationNavigation, visibleAdministrationNavigation } from '@/lib/systemAdministrationNavigation';

const mainNavItems: NavItem[] = [
    {
        title: 'Papan Pemuka',
        href: dashboard(),
        icon: LayoutGrid,
    },
];
const menuCatalog: Record<string, NavItem> = {
    'leave.annual.index': {
        title: 'Cuti Tahunan',
        href: '/leave/annual',
        icon: CalendarDays,
    },
    'leave.policy.drafts.index': {
        title: 'Draf Dasar Cuti',
        href: '/leave/policy-drafts',
        icon: MenuIcon,
    },
    'leave.calendar.drafts.index': {
        title: 'Draf Kalendar Cuti',
        href: '/leave/calendar-drafts',
        icon: MenuIcon,
    },

};
const page = usePage<{ visibleMenuKeys: string[] }>();
const moduleKeys = new Set(['leave.annual.index', 'leave.annual.entitlements', 'leave.annual.year-end', 'leave.annual.promotions', 'leave.calendar.drafts.index', 'leave.policy.drafts.index']);
const { currentUrl } = useCurrentUrl();
const moduleItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];
    const keys = page.props.visibleMenuKeys ?? [];
    const staff = staffModuleNavigation(keys, currentUrl.value);
    if (staff) items.push(staff);
    if (keys.some((key) => moduleKeys.has(key))) items.push(menuCatalog['leave.annual.index']);
    return items;
});
const systemAdministrationKeys = new Set<string>(administrationNavigation.map((item) => item.key));
const systemAdministrationItems = computed(() =>
    visibleAdministrationNavigation(page.props.visibleMenuKeys),
);
const workspaceItems = computed(() => [
    ...mainNavItems,
    ...page.props.visibleMenuKeys
        .filter((key) => !moduleKeys.has(key) && !staffMenuKeys.has(key) && !systemAdministrationKeys.has(key))
        .map((key) => menuCatalog[key])
        .filter((item): item is NavItem => item !== undefined),
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain
                :items="workspaceItems"
                :module-items="moduleItems"
                :admin-items="systemAdministrationItems"
            />
        </SidebarContent>

    </Sidebar>
    <slot />
</template>
