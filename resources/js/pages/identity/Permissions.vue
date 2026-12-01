<script setup lang="ts">
import SystemAdministrationWorkspace from '@/pages/identity/components/SystemAdministrationWorkspace.vue';
import { Head } from '@inertiajs/vue3';

type Permission = {
    code: string;
    label: string;
    description: string;
    group: string;
    systemOnly: boolean;
};

defineProps<{ permissions: Permission[] }>();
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
                <div v-if="permissions.length" class="divide-y divide-border">
                    <article
                        v-for="permission in permissions"
                        :key="permission.code"
                        class="grid gap-3 px-5 py-4 @min-[560px]/admin-content:grid-cols-[minmax(0,1fr)_auto] @min-[560px]/admin-content:items-center sm:px-6"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-semibold">
                                    {{ permission.label }}
                                </h3>
                                <span
                                    v-if="permission.systemOnly"
                                    class="rounded-full bg-primary/10 px-2.5 py-1 text-xs font-semibold text-primary"
                                    >System only</span
                                >
                            </div>
                            <p class="font-mono text-xs break-all text-muted-foreground">
                                {{ permission.code }}
                            </p>
                            <p
                                class="max-w-3xl text-sm leading-5 text-muted-foreground"
                            >
                                {{ permission.description }}
                            </p>
                        </div>
                        <span
                            class="w-fit rounded-md bg-muted px-2.5 py-1.5 text-xs font-medium text-muted-foreground"
                            >{{ permission.group }}</span
                        >
                    </article>
                </div>
                <div v-else class="px-6 py-12 text-center">
                    <h3 class="font-semibold">No permissions registered</h3>
                    <p class="mt-2 text-sm text-muted-foreground">
                        Permission definitions appear here when a protected system
                        action is added.
                    </p>
                </div>
            </section>
        </main>
    </SystemAdministrationWorkspace>
</template>
