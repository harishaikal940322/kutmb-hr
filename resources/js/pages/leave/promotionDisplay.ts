export const promotionPath = '/leave/annual/promotions';

export const field = 'block space-y-1 text-sm font-medium';
export const input = 'min-h-9 w-full rounded-md border border-input bg-background px-2.5 py-1.5 text-sm focus-visible:ring-2 focus-visible:ring-ring';
export const button = 'inline-flex min-h-9 items-center justify-center rounded-md bg-primary px-3 py-1.5 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';
export const back = 'inline-flex min-h-9 items-center text-sm font-semibold text-primary underline underline-offset-2 focus-visible:ring-2 focus-visible:ring-ring';
export const muted = 'text-sm text-muted-foreground';

export type Page<T> = { data: T[]; current_page: number; per_page: number; total: number };
export type Employee = { id: number; employee_no: string; display_name: string };
export type Employment = {
    assignment_id: number;
    old_position: string | null;
    new_position: string | null;
    old_category: string;
    new_category: string;
    effective_on: string;
};

export const reference = (id: number) => 'KP-' + String(id).padStart(5, '0');
export const days = (units: number) => new Intl.NumberFormat('ms-MY').format(units / 2) + ' hari';
export const date = (value: string) => value.split('-').reverse().join('/');
export const moment = (value: string) => new Intl.DateTimeFormat('ms-MY', {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kuala_Lumpur',
}).format(new Date(value.replace(' ', 'T') + 'Z'));
