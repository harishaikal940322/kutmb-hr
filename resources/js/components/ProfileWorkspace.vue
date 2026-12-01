<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Briefcase, UserRound } from '@lucide/vue';
import { computed } from 'vue';

const props = defineProps<{ active: 'account' | 'employee' }>();
const page = usePage<{ visibleMenuKeys: string[] }>();
const showEmployee = computed(() => props.active === 'employee' || (page.props.visibleMenuKeys ?? []).includes('employees.self'));
const tabClass = 'inline-flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-md px-3 py-2 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring motion-reduce:transition-none';
const activeClass = 'bg-primary/10 text-primary font-semibold';
const inactiveClass = 'text-muted-foreground hover:bg-muted hover:text-foreground';
</script>

<template>
    <section aria-labelledby="profile-heading" class="mx-auto w-full min-w-0 max-w-6xl space-y-5 px-4 py-5 sm:px-6 sm:py-7 lg:px-8">
        <header class="space-y-1.5">
            <p class="text-xs font-semibold tracking-[0.14em] text-primary uppercase">Ruang kerja · Profil peribadi</p>
            <h1 id="profile-heading" class="text-2xl font-semibold tracking-tight sm:text-3xl">Profil Saya</h1>
            <p class="text-sm leading-6 text-muted-foreground">Semak maklumat akaun dan rekod peribadi yang tersedia mengikut akses anda.</p>
        </header>
        <nav v-if="showEmployee" aria-label="Bahagian Profil Saya" class="flex flex-wrap items-center gap-1 rounded-xl border border-border bg-card p-1.5 shadow-sm">
            <Link href="/profile" :class="[tabClass, active === 'account' ? activeClass : inactiveClass]" :aria-current="active === 'account' ? 'page' : undefined">
                <UserRound class="size-4" aria-hidden="true" /> Akaun &amp; Akses
            </Link>
            <Link href="/employee-profile" :class="[tabClass, active === 'employee' ? activeClass : inactiveClass]" :aria-current="active === 'employee' ? 'page' : undefined">
                <Briefcase class="size-4" aria-hidden="true" /> Maklumat Pekerja
            </Link>
        </nav>
        <slot />
    </section>
</template>
