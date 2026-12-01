<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    Building2,
    CalendarDays,
    UsersRound,
    Settings2,
} from '@lucide/vue';
import { computed } from 'vue';
import type { LucideIcon } from '@lucide/vue';
import { administrationNavigation } from '@/lib/systemAdministrationNavigation';
import { dashboard } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Papan Pemuka',
                href: dashboard(),
            },
        ],
    },
});

type DashboardModule = {
    title: string;
    description: string;
    href: string;
    icon: LucideIcon;
};

const page = usePage<{ visibleMenuKeys?: string[] }>();
const displayName = computed(() => page.props.auth.user?.name?.trim() || 'anda');
const moduleCards = computed<DashboardModule[]>(() => {
    const keys = new Set(page.props.visibleMenuKeys ?? []);
    const cards: DashboardModule[] = [];

    if (
        [
            'leave.annual.index',
            'leave.annual.entitlements',
            'leave.calendar.drafts.index',
            'leave.policy.drafts.index',
        ].some((key) => keys.has(key))
    ) {
        cards.push({
            title: 'Cuti Tahunan',
            description: 'Akses permohonan, kelayakan dan pengurusan cuti tahunan.',
            href: '/leave/annual',
            icon: CalendarDays,
        });
    }

    if (keys.has('employees.index')) {
        cards.push({
            title: 'Pengurusan Pekerja',
            description: 'Lihat dan urus rekod pekerja yang berada dalam skop akses anda.',
            href: '/employees',
            icon: UsersRound,
        });
    }

    const organizationHref = keys.has('organization.references.index')
        ? '/organization/references'
        : keys.has('organization.offices.index')
          ? '/organization/offices'
          : null;

    if (organizationHref) {
        cards.push({
            title: 'Pengurusan Organisasi',
            description: 'Akses maklumat unit, kategori dan penetapan pegawai.',
            href: organizationHref,
            icon: Building2,
        });
    }

    const administrationEntry = administrationNavigation.find((item) =>
        keys.has(item.key),
    );

    if (administrationEntry) {
        cards.push({
            title: 'Pentadbiran Sistem',
            description: 'Urus akaun pengguna, peranan dan kawalan akses sistem.',
            href: administrationEntry.href,
            icon: Settings2,
        });
    }

    return cards;
});
</script>

<template>
    <Head title="Papan Pemuka" />

    <section
        class="mx-auto w-full max-w-6xl space-y-7 px-4 py-6 sm:px-6 sm:py-8 lg:px-8"
    >
        <header
            class="relative isolate overflow-hidden rounded-2xl border border-sidebar-border bg-sidebar px-5 py-6 text-sidebar-foreground shadow-sm sm:px-7 sm:py-7"
        >
            <div
                class="pointer-events-none absolute -top-24 -right-12 size-64 rounded-full border border-sidebar-foreground/10 bg-sidebar-foreground/[0.035]"
                aria-hidden="true"
            />
            <div
                class="pointer-events-none absolute -right-4 -bottom-28 size-56 rounded-full border border-sidebar-foreground/10"
                aria-hidden="true"
            />
            <div class="relative flex items-center justify-between gap-5">
                <div class="min-w-0 space-y-2">
                    <p
                        class="text-xs font-semibold tracking-[0.16em] text-sidebar-foreground/75 uppercase"
                    >
                        KUTMB HR · Ruang Kerja
                    </p>
                    <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">
                        Selamat kembali, {{ displayName }}
                    </h1>
                    <p
                        class="max-w-2xl text-sm leading-6 text-sidebar-foreground/80 sm:text-base"
                    >
                        Akses modul dan fungsi yang tersedia untuk akaun anda.
                    </p>
                </div>
                <div
                    class="hidden size-14 shrink-0 items-center justify-center rounded-xl border border-sidebar-foreground/15 bg-sidebar-foreground/[0.07] sm:flex"
                    aria-hidden="true"
                >
                    <Building2 class="size-7 text-sidebar-foreground/90" />
                </div>
            </div>
        </header>

        <section aria-labelledby="available-modules-heading" class="space-y-4">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                <div class="space-y-1">
                    <h2
                        id="available-modules-heading"
                        class="text-lg font-semibold tracking-tight"
                    >
                        Modul dan fungsi
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        Pilih modul untuk meneruskan urusan anda.
                    </p>
                </div>
                <p class="text-xs text-muted-foreground">
                    {{ moduleCards.length }} modul tersedia
                </p>
            </div>

            <div
                v-if="moduleCards.length"
                class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3"
            >
                <Link
                    v-for="item in moduleCards"
                    :key="item.title"
                    :href="item.href"
                    class="group flex min-h-44 flex-col justify-between gap-6 rounded-xl border border-border bg-card p-5 shadow-sm transition-[border-color,box-shadow,transform] hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 motion-reduce:transform-none motion-reduce:transition-none"
                >
                    <div class="flex items-start gap-3">
                        <div
                            class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-secondary text-secondary-foreground"
                        >
                            <component :is="item.icon" class="size-5" aria-hidden="true" />
                        </div>
                        <div class="min-w-0 space-y-1.5">
                            <h3 class="font-semibold tracking-tight">
                                {{ item.title }}
                            </h3>
                            <p class="text-sm leading-5 text-muted-foreground">
                                {{ item.description }}
                            </p>
                        </div>
                    </div>
                    <div
                        class="flex items-center justify-between border-t border-border pt-3 text-sm font-medium"
                    >
                        <span class="text-primary">Buka modul</span>
                        <ArrowUpRight
                            class="size-4 text-muted-foreground transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-primary motion-reduce:transition-none"
                            aria-hidden="true"
                        />
                    </div>
                </Link>
            </div>

            <div
                v-else
                class="rounded-xl border border-dashed border-border bg-card px-5 py-8 text-center"
            >
                <div
                    class="mx-auto flex size-10 items-center justify-center rounded-full bg-muted text-muted-foreground"
                >
                    <Settings2 class="size-5" aria-hidden="true" />
                </div>
                <h3 class="mt-3 text-sm font-semibold">
                    Tiada modul tersedia
                </h3>
                <p class="mx-auto mt-1 max-w-md text-sm leading-5 text-muted-foreground">
                    Tiada modul yang diberikan kepada akaun anda buat masa ini.
                    Hubungi pentadbir sistem jika anda memerlukan akses.
                </p>
            </div>
        </section>

        <div
            class="flex items-start gap-3 rounded-lg border border-border bg-muted/35 px-4 py-3"
        >
            <Settings2
                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <p class="text-xs leading-5 text-muted-foreground">
                Senarai modul dipaparkan berdasarkan kebenaran akses akaun anda.
                Hubungi pentadbir sistem sekiranya terdapat modul yang diperlukan
                tetapi tidak dipaparkan.
            </p>
        </div>
    </section>
</template>
