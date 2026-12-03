import { BriefcaseBusiness, Building2, ShieldCheck, UsersRound } from '@lucide/vue';
import type { NavItem } from '@/types';

export const staffNavigation = [
    { key: 'employees.index', title: 'Direktori Pekerja', href: '/employees', icon: UsersRound },
    { key: 'employees.promotions.index', title: 'Urusan Perkhidmatan', href: '/employees/promotions', icon: BriefcaseBusiness },
    { key: 'organization.offices.index', title: 'Penetapan Pegawai', href: '/organization/offices', icon: ShieldCheck },
    { key: 'organization.references.index', title: 'Unit dan Kategori', href: '/organization/references', icon: Building2 },
] as const;

export const staffMenuKeys = new Set<string>(staffNavigation.map((item) => item.key));

export function visibleStaffNavigation(keys: readonly string[]) {
    return staffNavigation.filter((item) => keys.includes(item.key));
}

export function activeStaffNavigation(url: string) {
    const path = url.split('?')[0].split('#')[0].replace(/\/+$/, '') || '/';
    // The longest matching path wins: service cases are not directory details.
    return [...staffNavigation].sort((a, b) => b.href.length - a.href.length)
        .find((item) => path === item.href || path.startsWith(item.href + '/'));
}

export function staffModuleNavigation(keys: readonly string[], url: string): NavItem | undefined {
    const first = visibleStaffNavigation(keys)[0];
    if (!first) return undefined;

    return { title: 'Pengurusan Staf', href: first.href, icon: UsersRound, isActive: !!activeStaffNavigation(url) };
}
