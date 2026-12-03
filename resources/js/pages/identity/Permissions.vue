<script setup lang="ts">
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useCompactPagination } from '@/composables/useCompactPagination';
import SystemAdministrationWorkspace from '@/pages/identity/components/SystemAdministrationWorkspace.vue';
import { Head } from '@inertiajs/vue3';

type Permission = {
    code: string;
    label: string;
    description: string;
    group: string;
    systemOnly: boolean;
};

const props = defineProps<{ permissions: Permission[] }>();
const { page, total, visible, pageSize, setPage } = useCompactPagination(() => props.permissions);
</script>

<template>
    <Head title="Permission catalog" />

    <SystemAdministrationWorkspace active="permissions">
        <main class="mx-auto w-full min-w-0 space-y-6 px-1 py-2 @min-[560px]/admin-content:px-3 @min-[800px]/admin-content:px-5"
            aria-labelledby="permissions-heading"
        >
            <header class="space-y-2">
                <p
                    class="text-xs font-semibold tracking-[0.14em] text-primary uppercase"
                >
                    System administration
                </p>
                <h1
                    id="permissions-heading"
                    class="text-2xl font-semibold tracking-tight @min-[560px]/admin-content:text-3xl"
                >
                    Permission catalog
                </h1>
                <p
                    class="max-w-3xl text-sm leading-6 text-muted-foreground sm:text-base"
                >
                    These stable permission keys are defined alongside protected
                    system actions. Assign them to roles from the role screen;
                    adding an unused key here would not grant a working capability.
                </p>
            </header>

            <section
                class="overflow-hidden rounded-xl border border-border bg-card shadow-sm"
                aria-label="Available permissions"
            >
                <div class="border-b border-border px-5 py-4 sm:px-6">
                    <h2 class="font-semibold">Available permissions</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ permissions.length }}
                        {{
                            permissions.length === 1 ? 'permission' : 'permissions'
                        }}
                        registered
                    </p>
                </div>
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Available permissions table">
    <table class="w-full min-w-[36rem] text-left text-sm">
        <thead class="bg-table-header text-xs text-table-header-foreground"><tr><th scope="col" class="px-3 py-2 font-semibold text-left">Permission / key</th><th scope="col" class="px-3 py-2 font-semibold text-left">Group</th><th scope="col" class="px-3 py-2 font-semibold text-left">Type</th></tr></thead>
        <tbody><tr v-for="permission in visible" :key="permission.code" class="border-t border-border hover:bg-muted/20"><td class="px-3 py-2 align-middle"><p class="font-medium">{{ permission.label }}</p><p class="break-all font-mono text-xs text-muted-foreground">{{ permission.code }}</p><p class="max-w-xl text-xs leading-5 text-muted-foreground">{{ permission.description }}</p></td><td class="px-3 py-2 align-middle">{{ permission.group }}</td><td class="px-3 py-2 align-middle"><span class="rounded bg-muted px-1.5 py-0.5 text-xs whitespace-nowrap">{{ permission.systemOnly ? 'System only' : 'Assignable' }}</span></td></tr><tr v-if="!permissions.length"><td colspan="3" class="px-3 py-8 text-center text-sm text-muted-foreground">No permissions registered.</td></tr></tbody>
    </table>
</div>
<CompactTablePagination :total="total" :page="page" :page-size="pageSize" label="Halaman permission" @change="setPage" />
            </section>
        </main>
    </SystemAdministrationWorkspace>
</template>
