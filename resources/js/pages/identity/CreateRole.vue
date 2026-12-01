<script setup lang="ts">
import SystemAdministrationWorkspace from '@/pages/identity/components/SystemAdministrationWorkspace.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import PermissionSelector from './components/PermissionSelector.vue';

type Permission = {
    code: string;
    label: string;
    description: string;
    group: string;
    systemOnly: boolean;
    submodule: string;
    action: string;
};

type RoleTemplate = {
    key: string;
    label: string;
    description: string;
    permissions: string[];
    available: boolean;
};
const props = defineProps<{ permissions: Permission[]; templates: RoleTemplate[] }>();
const createForm = useForm({
    code: '',
    label: '',
    permission_codes: [] as string[],
});
const selectedTemplate = ref('');
const pendingTemplate = ref<RoleTemplate | null>(null);
const templateSelect = ref<HTMLSelectElement | null>(null);
const cancelTemplateButton = ref<HTMLButtonElement | null>(null);
function closeTemplateDialog() {
    pendingTemplate.value = null;
}
function confirmTemplate() {
    if (!pendingTemplate.value) return;
    createForm.permission_codes = [...pendingTemplate.value.permissions];
    selectedTemplate.value = pendingTemplate.value.key;
    closeTemplateDialog();
}
function applyTemplate(event: Event) {
    const select = event.target as HTMLSelectElement;
    if (!select.value) {
        selectedTemplate.value = '';
        return;
    }
    const template = props.templates.find((item) => item.key === select.value);
    if (!template || !template.available) {
        select.value = selectedTemplate.value;
        return;
    }
    if (createForm.permission_codes.length) {
        select.value = selectedTemplate.value;
        pendingTemplate.value = template;
        return;
    }
    createForm.permission_codes = [...template.permissions];
    selectedTemplate.value = template.key;
}
</script>

<template>
    <Head title="Create role" />
    <SystemAdministrationWorkspace active="roles">
        <main class="mx-auto w-full min-w-0 space-y-6 px-1 py-2 @min-[560px]/admin-content:px-3 @min-[800px]/admin-content:px-5" aria-labelledby="new-role-heading">
            <header class="space-y-2">
                <Link href="/administration/access/roles" class="inline-flex min-h-9 items-center gap-2 rounded-md text-sm font-medium text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"><ArrowLeft class="size-4" aria-hidden="true" /> Back to roles</Link>
                <h1 id="new-role-heading" class="text-2xl font-semibold tracking-tight @min-[560px]/admin-content:text-3xl">Create role</h1>
                <p class="text-sm leading-6 text-muted-foreground">Set the role details, optionally apply a template, then review its permissions before saving.</p>
            </header>
            <section
                class="rounded-xl border border-border bg-card p-5 shadow-sm sm:p-6"
                aria-labelledby="create-role-heading"
            >
                <div class="mb-5 space-y-1">
                    <h2 id="create-role-heading" class="text-lg font-semibold">
                        Create a role
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        Role keys are permanent identifiers. Use a short lowercase
                        name with hyphens.
                    </p>
                </div>
                <form
                    class="grid min-w-0 gap-5 @min-[640px]/admin-content:grid-cols-2"
                    @submit.prevent="
                        createForm.post('/administration/access/roles', {
                            preserveScroll: true,
                            onSuccess: () => {
                                createForm.reset();
                                selectedTemplate = '';
                            },
                        })
                    "
                >
                    <div class="space-y-2">
                        <label for="role-code" class="text-sm font-medium"
                            >Role key</label
                        >
                        <input
                            id="role-code"
                            v-model="createForm.code"
                            name="code"
                            required
                            maxlength="80"
                            pattern="[a-z][a-z0-9-]*"
                            placeholder="account-reviewer"
                            class="h-11 w-full rounded-md border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        />
                        <p
                            v-if="createForm.errors.code"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ createForm.errors.code }}
                        </p>
                    </div>
                    <div class="space-y-2">
                        <label for="role-label" class="text-sm font-medium"
                            >Display name</label
                        >
                        <input
                            id="role-label"
                            v-model="createForm.label"
                            name="label"
                            required
                            maxlength="160"
                            placeholder="Account Reviewer"
                            class="h-11 w-full rounded-md border border-input bg-background px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        />
                        <p
                            v-if="createForm.errors.label"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ createForm.errors.label }}
                        </p>
                    </div>
                    <div class="min-w-0 space-y-3 @min-[640px]/admin-content:col-span-2">
                        <label for="role-template" class="block text-sm font-medium"
                            >Optional role template</label
                        >
                        <select
                            id="role-template"
                            ref="templateSelect"
                            :value="selectedTemplate"
                            class="h-11 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring"
                            @change="applyTemplate"
                        >
                            <option value="">Choose a template</option>
                            <option
                                v-for="template in templates"
                                :key="template.key"
                                :value="template.key"
                                :disabled="!template.available"
                            >
                                {{ template.label
                                }}{{ template.available ? '' : ' (unavailable)' }}
                            </option>
                        </select>
                        <details class="rounded-md border border-border p-3 text-xs text-muted-foreground">
                            <summary class="cursor-pointer font-medium text-foreground">Role template details</summary>
                            <div class="mt-2 space-y-2">
                                <p v-for="template in templates" :key="template.key" class="break-words">
                                    <strong>{{ template.label }}</strong>: {{ template.description }}
                                    <span v-if="!template.available">Required permissions are unavailable.</span>
                                    <span v-else>Includes {{ template.permissions.join(', ') }}.</span>
                                </p>
                            </div>
                        </details>
                        <PermissionSelector
                            v-model="createForm.permission_codes"
                            :permissions="permissions"
                        />
                        <p
                            v-if="createForm.errors.permission_codes"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ createForm.errors.permission_codes }}
                        </p>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2 border-t border-border pt-4 @min-[640px]/admin-content:col-span-2">
                        <Link href="/administration/access/roles" class="inline-flex min-h-10 items-center justify-center rounded-md border border-input px-4 text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring">Cancel</Link>
                        <button
                            type="submit"
                            :disabled="createForm.processing"
                            class="inline-flex min-h-10 items-center justify-center rounded-md bg-primary px-5 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:opacity-60"
                        >
                            {{
                                createForm.processing ? 'Creating…' : 'Create role'
                            }}
                        </button>
                    </div>
                </form>
            </section>
        </main>
    </SystemAdministrationWorkspace>
    <Dialog
        :open="pendingTemplate !== null"
        @update:open="
            (open) => {
                if (!open) closeTemplateDialog();
            }
        "
    >
        <DialogContent
            :show-close-button="false"
            @open-auto-focus="
                (event) => {
                    event.preventDefault();
                    cancelTemplateButton?.focus();
                }
            "
            @close-auto-focus="
                (event) => {
                    event.preventDefault();
                    templateSelect?.focus();
                }
            "
        >
            <DialogHeader>
                <DialogTitle>Replace permission selection?</DialogTitle>
                <DialogDescription
                    >Applying {{ pendingTemplate?.label }} replaces the current
                    permission selection. You can review and edit it before
                    saving the role.</DialogDescription
                >
            </DialogHeader>
            <DialogFooter>
                <button
                    ref="cancelTemplateButton"
                    type="button"
                    class="min-h-11 rounded-md border border-input px-4 text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                    @click="closeTemplateDialog"
                >
                    Cancel
                </button>
                <button
                    type="button"
                    class="min-h-11 rounded-md bg-primary px-4 text-sm font-semibold text-primary-foreground hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring"
                    @click="confirmTemplate"
                >
                    Replace selection
                </button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
