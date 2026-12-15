import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Interval polling via Inertia partial reloads (no websockets: the host has no daemons).
 * Pauses while the tab is hidden and refreshes immediately when it becomes visible again.
 */
export function usePolling(options: { intervalSeconds: () => number; only: string[] }) {
    const refreshing = ref(false);
    const lastRefreshedAt = ref<Date>(new Date());
    const enabled = computed(() => options.intervalSeconds() > 0);
    let timer: ReturnType<typeof setInterval> | null = null;

    function refresh() {
        if (refreshing.value) return;
        refreshing.value = true;
        router.reload({
            only: options.only,
            onFinish: () => {
                refreshing.value = false;
                lastRefreshedAt.value = new Date();
            },
        });
    }

    function start() {
        if (!enabled.value || timer) return;
        timer = setInterval(refresh, options.intervalSeconds() * 1000);
    }

    function stop() {
        if (timer) clearInterval(timer);
        timer = null;
    }

    function onVisibility() {
        if (document.hidden) {
            stop();
        } else if (enabled.value) {
            refresh();
            start();
        }
    }

    onMounted(() => {
        start();
        document.addEventListener('visibilitychange', onVisibility);
    });
    onBeforeUnmount(() => {
        stop();
        document.removeEventListener('visibilitychange', onVisibility);
    });

    return { refreshing, lastRefreshedAt, enabled, refresh };
}
