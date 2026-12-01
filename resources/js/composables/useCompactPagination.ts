import { computed, ref, watch } from 'vue';
export function useCompactPagination<T>(items: () => readonly T[], pageSize = 10) {
    const page = ref(1);
    const total = computed(() => items().length);
    const lastPage = computed(() => Math.max(1, Math.ceil(total.value / pageSize)));
    watch(lastPage, (last) => { if (page.value > last) page.value = last; });
    const visible = computed(() => items().slice((page.value - 1) * pageSize, page.value * pageSize));
    function setPage(next: number) { page.value = Math.max(1, Math.min(next, lastPage.value)); }
    return { page, total, visible, pageSize, setPage };
}
