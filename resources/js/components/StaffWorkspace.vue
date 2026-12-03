<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown, UsersRound } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { activeStaffNavigation, visibleStaffNavigation } from '@/lib/staffNavigation';

const page = usePage<{ visibleMenuKeys: string[] }>();
const { currentUrl } = useCurrentUrl();
const items = computed(() => visibleStaffNavigation(page.props.visibleMenuKeys ?? []));
const active = computed(() => activeStaffNavigation(currentUrl.value));
const open = ref(false);
const toggle = ref<HTMLButtonElement | null>(null);
watch(currentUrl, () => { open.value = false; });
async function close(event: KeyboardEvent) {
    if (!open.value) return;
    event.stopPropagation();
    open.value = false;
    await nextTick();
    toggle.value?.focus();
}
</script>

<template>
    <div class="@container/staff-module mx-auto w-full min-w-0 max-w-[100rem] bg-background text-foreground">
        <div class="grid min-w-0 items-start gap-4 px-3 py-4 sm:px-5 @min-[960px]/staff-module:grid-cols-[14rem_minmax(0,1fr)]">
            <aside class="min-w-0 rounded-xl border border-border bg-card shadow-sm @min-[960px]/staff-module:sticky @min-[960px]/staff-module:top-4 @min-[960px]/staff-module:max-h-[calc(100dvh-2rem)] @min-[960px]/staff-module:overflow-y-auto">
                <div class="hidden border-b border-border px-4 py-4 @min-[960px]/staff-module:block">
                    <div class="flex items-center gap-2.5">
                        <div class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-border bg-muted"><UsersRound class="size-4" aria-hidden="true" /></div>
                        <div><p class="text-sm font-semibold">Pengurusan Staf</p><p class="text-xs text-muted-foreground">Akses akaun anda</p></div>
                    </div>
                </div>
                <button ref="toggle" type="button" class="flex min-h-14 w-full items-center gap-3 rounded-xl px-4 py-3 text-left focus-visible:ring-2 focus-visible:ring-ring @min-[960px]/staff-module:hidden" :aria-expanded="open" aria-controls="staff-subnav" @click="open = !open" @keydown.esc="close">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted"><component :is="active?.icon ?? UsersRound" class="size-4" aria-hidden="true" /></span>
                    <span class="min-w-0 flex-1"><span class="block text-xs text-muted-foreground">Pengurusan Staf</span><span class="block text-sm font-semibold">{{ active?.title ?? 'Navigasi submodul' }}</span></span>
                    <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
                </button>
                <nav id="staff-subnav" class="space-y-1 border-t border-border p-2.5 @min-[960px]/staff-module:block @min-[960px]/staff-module:border-t-0" :class="open ? 'block' : 'hidden'" aria-label="Submodul Pengurusan Staf" @keydown.esc="close">
                    <p class="px-2.5 pt-1 text-xs font-medium text-muted-foreground">Pengurusan staf</p>
                    <Link v-for="item in items" :key="item.key" :href="item.href" class="flex min-h-10 w-full items-center gap-2.5 rounded-md border-l-2 px-2.5 py-2 text-left text-sm leading-5 transition-colors focus-visible:ring-2 focus-visible:ring-ring motion-reduce:transition-none" :class="active?.key === item.key ? 'border-primary bg-primary/10 font-semibold text-primary' : 'border-transparent font-medium text-muted-foreground hover:bg-muted hover:text-foreground'" :aria-current="active?.key === item.key ? 'page' : undefined" @click="open = false">
                        <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                        <span class="min-w-0 flex-1">{{ item.title }}</span>
                    </Link>
                    <p v-if="!items.length" class="px-2.5 py-2 text-xs text-muted-foreground">Tiada submodul yang tersedia untuk akaun ini.</p>
                </nav>
            </aside>
            <section class="min-w-0 px-1 py-2"><slot /></section>
        </div>
    </div>
</template>
