<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { getInitials } from '@/composables/useInitials';

const page = usePage();
const user = computed(() => page.props.auth.user);
</script>

<template>
    <div v-if="user" class="ml-auto min-w-0 shrink-0">
        <DropdownMenu>
            <DropdownMenuTrigger as-child>
                <button
                    type="button"
                    :aria-label="'Menu akaun: ' + user.name"
                    data-test="sidebar-menu-button"
                    class="inline-flex min-h-10 max-w-[15rem] items-center gap-2 rounded-lg border border-transparent px-1.5 py-1 text-sm text-foreground transition-colors hover:border-border hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 data-[state=open]:border-border data-[state=open]:bg-accent motion-reduce:transition-none sm:px-2"
                >
                    <Avatar class="size-8 shrink-0 overflow-hidden rounded-md">
                        <AvatarImage v-if="user.avatar" :src="user.avatar" :alt="user.name" />
                        <AvatarFallback class="rounded-md bg-secondary font-semibold text-secondary-foreground">{{ getInitials(user.name) || 'U' }}</AvatarFallback>
                    </Avatar>
                    <span class="hidden min-w-0 truncate text-left font-medium sm:block">{{ user.name }}</span>
                    <ChevronDown class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                class="w-64 max-w-[calc(100vw-1.5rem)] rounded-lg"
                side="bottom"
                align="end"
                :side-offset="8"
            >
                <UserMenuContent :user="user" />
            </DropdownMenuContent>
        </DropdownMenu>
    </div>
</template>
