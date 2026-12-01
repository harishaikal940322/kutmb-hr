import { KeyRound, Menu as MenuIcon, ShieldCheck, UsersRound } from '@lucide/vue';

export type AdministrationSection = 'users' | 'roles' | 'permissions' | 'menus';

export const administrationNavigation = [
    { section: 'users', key: 'users.index', title: 'Pengguna', href: '/users', icon: UsersRound, group: 'Akaun pengguna' },
    { section: 'roles', key: 'iam.roles.index', title: 'Peranan', href: '/administration/access/roles', icon: ShieldCheck, group: 'Kawalan akses' },
    { section: 'permissions', key: 'iam.permissions.index', title: 'Kebenaran', href: '/administration/access/permissions', icon: KeyRound, group: 'Kawalan akses' },
    { section: 'menus', key: 'iam.menus.index', title: 'Akses Menu', href: '/administration/access/menus', icon: MenuIcon, group: 'Kawalan akses' },
] as const satisfies readonly { section: AdministrationSection; key: string; title: string; href: string; icon: typeof UsersRound; group: string }[];

export function visibleAdministrationNavigation(keys: readonly string[]) {
    return administrationNavigation.filter((item) => keys.includes(item.key));
}
