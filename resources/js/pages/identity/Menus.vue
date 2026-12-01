<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useCompactPagination } from '@/composables/useCompactPagination';
import SystemAdministrationWorkspace from '@/pages/identity/components/SystemAdministrationWorkspace.vue';
import { Head, useForm } from '@inertiajs/vue3';

type Permission = {
    code: string;
    label: string;
    description: string;
    group: string;
    systemOnly: boolean;
};
type MenuEntry = {
    key: string;
    label: string;
    href: string;
    permission: string;
    editable: boolean;
};

const props = defineProps<{ menus: MenuEntry[]; permissions: Permission[] }>();
const { page, total, visible, pageSize, setPage } = useCompactPagination(() => props.menus);
const form = useForm({
    mappings: Object.fromEntries(
        props.menus.map((menu) => [menu.key, menu.permission]),
    ) as Record<string, string>,
});
</script>

<template>
    <Head title="Menu access" />

    <SystemAdministrationWorkspace active="menus">
        <main class="mx-auto w-full min-w-0 space-y-6 px-1 py-2 @min-[560px]/admin-content:px-3 @min-[800px]/admin-content:px-5"
            aria-labelledby="menus-heading"
        >
            <header class="space-y-2">
                <p
                    class="text-xs font-semibold tracking-[0.14em] text-primary uppercase"
                >
                    System administration
                </p>
                <h1
                    id="menus-heading"
                    class="text-2xl font-semibold tracking-tight @min-[560px]/admin-content:text-3xl"
                >
                    Menu access
                </h1>
                <p
                    class="max-w-3xl text-sm leading-6 text-muted-foreground sm:text-base"
                >
                    Choose which permission makes each registered navigation item
                    visible. Menu visibility is a convenience; protected pages still
                    enforce their own server-side authorization.
                </p>
            </header>

            <form
                class="space-y-4"
                @submit.prevent="
                    form.put('/administration/access/menus', {
                        preserveScroll: true,
                    })
                "
            >
                <section
                    class="overflow-hidden rounded-xl border border-border bg-card shadow-sm"
                    aria-label="Registered menu items"
                    :aria-busy="form.processing"
                >
                    <div class="border-b border-border px-5 py-4 sm:px-6">
                        <h2 class="font-semibold">Registered navigation</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Menu names, links, and order remain code-managed.
                        </p>
                    </div>
                    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Registered navigation table">
    <table class="w-full min-w-[36rem] text-left text-sm">
        <thead class="bg-table-header text-xs text-table-header-foreground"><tr><th scope="col" class="px-3 py-2 font-semibold text-left">Navigation / key</th><th scope="col" class="px-3 py-2 font-semibold text-left">Required permission</th><th scope="col" class="px-3 py-2 font-semibold text-left">Type</th></tr></thead>
        <tbody><tr v-for="menu in visible" :key="menu.key" class="border-t border-border hover:bg-muted/20"><td class="px-3 py-2 align-middle"><p class="font-medium">{{ menu.label }}</p><p class="break-all font-mono text-xs text-muted-foreground">{{ menu.key }}</p><p class="break-all text-xs text-muted-foreground">{{ menu.href }}</p></td><td class="px-3 py-2 align-middle"><label :for="'menu-permission-' + menu.key" class="sr-only">Required permission for {{ menu.label }}</label><select :id="'menu-permission-' + menu.key" v-model="form.mappings[menu.key]" :name="'mappings[' + menu.key + ']'" :disabled="!menu.editable" required class="h-9 w-full min-w-[14rem] max-w-[26rem] rounded-md border border-input bg-background px-2 text-xs outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60"><option v-for="permission in permissions" :key="permission.code" :value="permission.code">{{ permission.label }} — {{ permission.code }}</option></select></td><td class="px-3 py-2 align-middle"><span class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ menu.editable ? 'Editable' : 'Protected' }}</span></td></tr><tr v-if="!menus.length"><td colspan="3" class="px-3 py-8 text-center text-sm text-muted-foreground">No navigation items registered.</td></tr></tbody>
    </table>
</div>
<CompactTablePagination :total="total" :page="page" :page-size="pageSize" label="Halaman akses menu" @change="setPage" />
                </section>
                <p
                    v-if="form.errors.mappings"
                    role="alert"
                    class="rounded-md bg-destructive/10 p-3 text-sm text-destructive"
                >
                    {{ form.errors.mappings }}
                </p>
                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="form.processing || !menus.length"
                        class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-primary px-5 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:opacity-60 sm:w-auto"
                    >
                        {{ form.processing ? 'Saving…' : 'Save menu access' }}
                    </button>
                </div>
            </form>
        </main>
    </SystemAdministrationWorkspace>
</template>
