import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

type VisitOptions = NonNullable<Parameters<typeof router.post>[2]>;

/**
 * Posts an action to a server endpoint, or, when no endpoint is configured (preview mode), runs the local
 * fallback and announces that nothing was sent. Never logs payloads: they contain patient data.
 */
export function useAction() {
    const notice = ref<string | null>(null);
    const busy = ref(false);
    const errors = ref<Record<string, string>>({});

    function post(url: string | undefined, data: Record<string, unknown>, label: string, local?: () => void, options: VisitOptions = {}) {
        if (!url) {
            local?.();
            notice.value = `Preview only: "${label}" has no backend endpoint yet, so nothing was saved.`;
            return;
        }
        notice.value = null;
        errors.value = {};
        router.post(url, data as any, {
            preserveScroll: true,
            preserveState: true,
            ...options,
            onStart: (v) => {
                busy.value = true;
                options.onStart?.(v);
            },
            onFinish: (v) => {
                busy.value = false;
                options.onFinish?.(v);
            },
            onError: (errorsFromServer) => {
                errors.value = errorsFromServer;
                options.onError?.(errorsFromServer);
            },
        });
    }

    function visit(url: string | undefined, label: string) {
        if (!url) {
            notice.value = `Preview only: "${label}" has no destination yet.`;
            return;
        }
        notice.value = null;
        router.visit(url);
    }

    return { notice, busy, errors, post, visit };
}
