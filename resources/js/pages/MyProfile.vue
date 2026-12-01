<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { AtSign, Mail, ShieldCheck, UserRound, LockKeyhole, Save, CircleCheck } from '@lucide/vue';
import CompactTablePagination from '@/components/CompactTablePagination.vue';
import { useCompactPagination } from '@/composables/useCompactPagination';
import { getInitials } from '@/composables/useInitials';
import { dashboard } from '@/routes';
import InputError from '@/components/InputError.vue';
import Input from '@/components/ui/input/Input.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Papan Pemuka',
                href: dashboard(),
            },
            {
                title: 'Profil Saya',
                href: '/profile',
            },
        ],
    },
});

const props = defineProps<{
    profile: {
        displayName: string;
        username: string;
        email: string | null;
        status: string;
    };
    myAccess: {
        roleNames: string[];
    };
}>();

const form = useForm({ display_name: props.profile.displayName });
const { page: rolePage, total: roleTotal, visible: visibleRoles, pageSize: rolePageSize, setPage: setRolePage } = useCompactPagination(() => props.myAccess.roleNames);

function updateDisplayName() {
    form.patch('/profile', { preserveScroll: true });
}
</script>

<template>
    <Head title="Profil Saya" />
    <main aria-labelledby="profile-heading" class="mx-auto w-full min-w-0 max-w-6xl space-y-5 px-4 py-5 sm:px-6 sm:py-7 lg:px-8">
        <header class="space-y-1.5">
            <p class="text-xs font-semibold tracking-[0.14em] text-primary uppercase">Ruang kerja · Akaun peribadi</p>
            <h1 id="profile-heading" class="text-2xl font-semibold tracking-tight sm:text-3xl">Profil Saya</h1>
            <p class="text-sm leading-6 text-muted-foreground">Semak maklumat identiti, status akaun dan peranan anda dalam sistem.</p>
        </header>

        <section aria-label="Ringkasan akaun" class="relative isolate overflow-hidden rounded-xl border border-sidebar-border bg-sidebar text-sidebar-foreground shadow-sm">
            <div class="pointer-events-none absolute -top-20 -right-16 size-64 rounded-full border border-sidebar-foreground/10 bg-sidebar-foreground/[0.035]" aria-hidden="true"></div>
            <div class="pointer-events-none absolute -top-28 -right-24 size-80 rounded-full border border-sidebar-foreground/10" aria-hidden="true"></div>
            <div class="relative flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6">
                <div class="flex min-w-0 items-center gap-4">
                    <div class="flex size-16 shrink-0 items-center justify-center rounded-xl border border-sidebar-foreground/20 bg-sidebar-foreground/10 text-xl font-semibold sm:size-20 sm:text-2xl" aria-hidden="true">
                        {{ getInitials(profile.displayName) || getInitials(profile.username) || 'U' }}
                    </div>
                    <div class="min-w-0 space-y-1">
                        <p class="text-xs font-medium text-sidebar-foreground/85">Akaun anda</p>
                        <h2 class="break-words text-xl font-semibold tracking-tight sm:text-2xl">{{ profile.displayName }}</h2>
                        <p class="break-all text-sm text-sidebar-foreground/85">@{{ profile.username }}</p>
                    </div>
                </div>
                <div class="flex shrink-0 flex-wrap gap-2 sm:justify-end">
                    <span class="inline-flex items-center gap-1.5 rounded-md border border-sidebar-foreground/20 bg-sidebar-foreground/10 px-3 py-1.5 text-xs font-medium">
                        <ShieldCheck class="size-4" aria-hidden="true" />
                        Status:
                        <span v-if="profile.status === 'ACTIVE'" class="font-semibold text-emerald-300">Aktif</span>
                        <span v-else class="font-semibold">{{ profile.status === 'INACTIVE' ? 'Tidak aktif' : profile.status }}</span>
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-md border border-sidebar-foreground/20 bg-sidebar-foreground/10 px-3 py-1.5 text-xs font-medium">
                        <UserRound class="size-4" aria-hidden="true" /> {{ roleTotal }} peranan
                    </span>
                </div>
            </div>
        </section>

        <div class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
            <section aria-labelledby="identity-heading" class="min-w-0 overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <header class="flex items-start gap-3 border-b border-border px-4 py-4 sm:px-5">
                    <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-secondary-foreground"><UserRound class="size-5" aria-hidden="true" /></div>
                    <div class="min-w-0">
                        <h2 id="identity-heading" class="font-semibold">Maklumat akaun</h2>
                        <p class="mt-0.5 text-xs leading-5 text-muted-foreground">Identiti yang digunakan untuk mengakses KUTMB HR.</p>
                    </div>
                </header>
                <dl class="divide-y divide-border px-4 sm:px-5">
                    <div class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.7fr)_minmax(0,1fr)] sm:gap-4">
                        <dt class="flex items-center gap-2 text-sm text-muted-foreground"><AtSign class="size-4 shrink-0" aria-hidden="true" /> Nama pengguna</dt>
                        <dd class="flex min-w-0 items-center justify-between gap-2 text-sm font-medium"><span class="break-all font-mono">{{ profile.username }}</span><span class="sr-only">Baca sahaja</span><LockKeyhole class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" /></dd>
                    </div>
                    <div v-if="profile.email" class="grid gap-1.5 py-3 sm:grid-cols-[minmax(0,0.7fr)_minmax(0,1fr)] sm:gap-4">
                        <dt class="flex items-center gap-2 text-sm text-muted-foreground"><Mail class="size-4 shrink-0" aria-hidden="true" /> E-mel</dt>
                        <dd class="flex min-w-0 items-center justify-between gap-2 text-sm font-medium"><span class="break-all">{{ profile.email }}</span><span class="sr-only">Baca sahaja</span><LockKeyhole class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" /></dd>
                    </div>
                </dl>
                <form class="space-y-4 border-t border-border p-4 sm:p-5" @submit.prevent="updateDisplayName">
                    <div class="space-y-1">
                        <h3 class="text-sm font-semibold">Kemas kini profil</h3>
                        <p class="text-xs leading-5 text-muted-foreground">Hanya nama paparan boleh dikemas kini di halaman ini.</p>
                    </div>
                    <div class="space-y-2">
                        <label for="display_name" class="text-sm font-medium">Nama paparan</label>
                        <Input id="display_name" v-model="form.display_name" name="display_name" autocomplete="name" maxlength="255" required :aria-invalid="Boolean(form.errors.display_name)" aria-describedby="display_name-help display_name-error" />
                        <p id="display_name-help" class="text-xs leading-5 text-muted-foreground">Nama ini akan dipaparkan pada akaun anda. Nama pengguna tidak berubah.</p>
                        <InputError id="display_name-error" :message="form.errors.display_name" />
                    </div>
                    <div class="flex flex-wrap items-center gap-3 border-t border-border pt-4">
                        <button type="submit" :disabled="form.processing" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground transition-colors hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 motion-reduce:transition-none">
                            <Save class="size-4" aria-hidden="true" /> {{ form.processing ? 'Menyimpan…' : 'Simpan perubahan' }}
                        </button>
                        <p v-if="form.recentlySuccessful" role="status" aria-live="polite" class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700 dark:text-emerald-300"><CircleCheck class="size-4" aria-hidden="true" /> Nama paparan dikemas kini.</p>
                    </div>
                </form>
            </section>
            <section aria-labelledby="my-access-heading" class="min-w-0 overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <header class="flex items-start gap-3 border-b border-border px-4 py-4 sm:px-5">
                    <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-secondary-foreground"><ShieldCheck class="size-5" aria-hidden="true" /></div>
                    <div class="min-w-0 flex-1">
                        <h2 id="my-access-heading" class="font-semibold">Akses Saya</h2>
                        <p class="mt-0.5 text-xs leading-5 text-muted-foreground">Peranan yang ditugaskan kepada akaun anda.</p>
                    </div>
                    <span class="rounded-md bg-secondary px-2 py-1 text-xs font-semibold tabular-nums text-secondary-foreground">{{ roleTotal }}</span>
                </header>
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Jadual peranan ditugaskan">
                    <table class="w-full min-w-[14rem] text-left text-sm">
                        <thead class="bg-table-header text-xs text-table-header-foreground">
                            <tr><th scope="col" class="w-12 px-3 py-2 font-semibold">Bil.</th><th scope="col" class="px-3 py-2 font-semibold">Peranan ditugaskan</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="(roleName, index) in visibleRoles" :key="(rolePage - 1) * rolePageSize + index" class="border-t border-border">
                                <td class="px-3 py-2 text-xs tabular-nums text-muted-foreground">{{ (rolePage - 1) * rolePageSize + index + 1 }}</td>
                                <td class="px-3 py-2 font-medium break-words">{{ roleName }}</td>
                            </tr>
                            <tr v-if="!roleTotal"><td colspan="2" class="px-3 py-6 text-center text-sm text-muted-foreground">Tiada peranan ditugaskan.</td></tr>
                        </tbody>
                    </table>
                </div>
                <CompactTablePagination :total="roleTotal" :page="rolePage" :page-size="rolePageSize" label="Halaman peranan saya" @change="setRolePage" />
                <div class="flex items-start gap-2 border-t border-border bg-muted/35 px-4 py-3 text-xs leading-5 text-muted-foreground">
                    <LockKeyhole class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <p>Senarai ini untuk rujukan sahaja. Peranan dan kebenaran akses tidak boleh diubah melalui profil anda.</p>
                </div>
            </section>
        </div>
    </main>
</template>
