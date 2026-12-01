<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown, Settings2 } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import {
    administrationNavigation,
    visibleAdministrationNavigation,
    type AdministrationSection,
} from '@/lib/systemAdministrationNavigation';

const props = defineProps<{ active: AdministrationSection }>();
const page = usePage<{ visibleMenuKeys: string[] }>();
const current = computed(() => administrationNavigation.find((item) => item.section === props.active));
const groups = computed(() => {
    const visible = visibleAdministrationNavigation(page.props.visibleMenuKeys);
    return ['Akaun pengguna', 'Kawalan akses']
        .map((label) => ({ label, items: visible.filter((item) => item.group === label) }))
        .filter((group) => group.items.length);
});
const open = ref(false);
const toggle = ref<HTMLButtonElement | null>(null);
watch(() => props.active, () => { open.value = false; });
async function close(event: KeyboardEvent) {
    if (!open.value) return;
    event.stopPropagation();
    open.value = false;
    await nextTick();
    toggle.value?.focus();
}
</script>

<template>
    <div class="@container/admin-module mx-auto flex w-full min-w-0 max-w-[100rem] flex-col bg-background text-foreground">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-border bg-card px-4 py-4 sm:px-6">
            <div>
                <p class="text-xs font-semibold tracking-[0.12em] text-primary uppercase">KUTMB · MOD-001</p>
                <p class="text-sm font-semibold">Pentadbiran Sistem</p>
            </div>
        </header>
        <div class="border-b border-primary/15 bg-primary/[0.045] px-4 py-2.5 text-xs leading-5 text-muted-foreground sm:px-6">
            Urus akaun dan kawalan akses sistem mengikut kebenaran akaun anda.
        </div>
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:gap-5 sm:px-5 @min-[960px]/admin-module:grid-cols-[14rem_minmax(0,1fr)]">
            <aside v-if="groups.length" class="min-w-0 rounded-xl border border-border bg-card shadow-sm @min-[960px]/admin-module:sticky @min-[960px]/admin-module:top-4 @min-[960px]/admin-module:max-h-[calc(100dvh-2rem)] @min-[960px]/admin-module:overflow-y-auto">
                <div class="hidden border-b border-border px-4 py-4 @min-[960px]/admin-module:block">
                    <div class="flex items-center gap-2.5">
                        <div class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-border bg-muted"><Settings2 class="size-4" aria-hidden="true" /></div>
                        <div><p class="text-sm font-semibold">Submodul sistem</p><p class="text-xs text-muted-foreground">Akses akaun anda</p></div>
                    </div>
                </div>
                <button ref="toggle" type="button" class="flex min-h-14 w-full items-center gap-3 rounded-xl px-4 py-3 text-left focus-visible:ring-2 focus-visible:ring-ring @min-[960px]/admin-module:hidden" :aria-expanded="open" aria-controls="system-administration-subnav" @click="open = !open" @keydown.esc="close">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted"><component :is="current?.icon ?? Settings2" class="size-4" aria-hidden="true" /></span>
                    <span class="min-w-0 flex-1"><span class="block text-xs text-muted-foreground">Navigasi submodul</span><span class="block text-sm font-semibold">{{ current?.title ?? 'Pentadbiran Sistem' }}</span></span>
                    <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
                </button>
                <nav id="system-administration-subnav" class="space-y-4 border-t border-border p-2.5 @min-[960px]/admin-module:block @min-[960px]/admin-module:border-t-0" :class="open ? 'block' : 'hidden'" aria-label="Submodul Pentadbiran Sistem" @keydown.esc="close">
                    <div v-for="group in groups" :key="group.label" class="space-y-1">
                        <p class="px-2.5 pt-1 text-xs font-medium text-muted-foreground">{{ group.label }}</p>
                        <Link v-for="item in group.items" :key="item.key" :href="item.href" class="flex min-h-10 w-full items-center gap-2.5 rounded-md border-l-2 px-2.5 py-2 text-left text-sm leading-5 transition-colors focus-visible:ring-2 focus-visible:ring-ring motion-reduce:transition-none" :class="active === item.section ? 'border-primary bg-primary/10 font-semibold text-primary' : 'border-transparent font-medium text-muted-foreground hover:bg-muted hover:text-foreground'" :aria-current="active === item.section ? 'page' : undefined" @click="open = false">
                            <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 flex-1">{{ item.title }}</span>
                        </Link>
                    </div>
                </nav>
            </aside>
            <div class="@container/admin-content min-w-0" :class="!groups.length ? '@min-[960px]/admin-module:col-span-2' : ''">
                <slot />
            </div>
        </div>
    </div>
</template>
