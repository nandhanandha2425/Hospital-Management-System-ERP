import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { formatTime } from '../format';
import { jsonRequest } from './api';
import type { ConsultationNoteEx } from './types';

export interface DraftFields {
    chief_complaint: string;
    clinical_notes: string;
    diagnosis: string;
}

export type SaveState = 'idle' | 'dirty' | 'saving' | 'saved' | 'error' | 'conflict';

interface Options {
    /** PUT URL for the draft. Absent in preview mode: saving is simulated locally. */
    url: () => string | undefined;
    fields: DraftFields;
    initialVersion: string | null;
    initialSavedAt: string | null;
    /** True once signed or when the viewer may not edit: no saving happens. */
    locked: () => boolean;
}

/**
 * Debounced autosave with a "saved at" indicator and conflict handling.
 *
 * The server hands out a `version` token with the note; every save sends the token it last saw. If the draft was
 * saved from another window meanwhile the server answers 409 with the stored draft, and the doctor chooses between
 * "keep what I typed" (re-send on top of the stored version) and "load the saved version".
 */
export function useDraftAutosave(options: Options) {
    const state = ref<SaveState>('idle');
    const savedAt = ref<string | null>(options.initialSavedAt);
    const version = ref<string | null>(options.initialVersion);
    const conflict = ref<ConsultationNoteEx | null>(null);
    const errorMessage = ref<string | null>(null);

    let timer: ReturnType<typeof setTimeout> | undefined;
    let previewTimer: ReturnType<typeof setTimeout> | undefined;
    let inflight: Promise<void> | null = null;
    let changedWhileSaving = false;
    let skipSchedule = false;

    const payload = () => ({ version: version.value, ...options.fields });

    function schedule() {
        if (skipSchedule) return;
        if (options.locked() || state.value === 'conflict') return;
        state.value = inflight ? state.value : 'dirty';
        changedWhileSaving = true;
        clearTimeout(timer);
        timer = setTimeout(save, 1500);
    }

    watch(options.fields, schedule);

    function save(): Promise<void> {
        clearTimeout(timer);
        if (options.locked() || state.value === 'conflict') return Promise.resolve();
        if (inflight) return inflight;

        const url = options.url();
        state.value = 'saving';
        changedWhileSaving = false;

        if (!url) {
            // Preview mode: nothing is sent.
            return new Promise<void>((resolve) => {
                previewTimer = setTimeout(() => {
                    savedAt.value = new Date().toISOString();
                    state.value = 'saved';
                    resolve();
                }, 400);
            });
        }

        inflight = jsonRequest('PUT', url, payload())
            .then((result) => {
                if (result.ok && result.data) {
                    version.value = result.data.version ?? version.value;
                    savedAt.value = result.data.saved_at ?? new Date().toISOString();
                    errorMessage.value = null;
                    state.value = changedWhileSaving ? 'dirty' : 'saved';
                } else if (result.status === 409 && result.data?.current) {
                    conflict.value = result.data.current as ConsultationNoteEx;
                    state.value = 'conflict';
                } else {
                    errorMessage.value = result.status === 429 ? 'Too many saves. Wait a moment.' : null;
                    state.value = 'error';
                }
            })
            .catch(() => {
                state.value = 'error';
            })
            .finally(() => {
                inflight = null;
                if (changedWhileSaving && state.value === 'dirty') {
                    clearTimeout(timer);
                    timer = setTimeout(save, 500);
                }
            });

        return inflight;
    }

    /** Wait for any pending or running save (call before signing so the version token is current). */
    async function settle() {
        if (state.value === 'dirty') await save();
        else if (inflight) await inflight;
    }

    /** Conflict: keep my text and save it on top of the stored version. */
    function keepMine() {
        if (!conflict.value) return;
        version.value = conflict.value.version ?? null;
        conflict.value = null;
        state.value = 'dirty';
        void save();
    }

    /** Conflict: replace my text with the stored draft. */
    function loadSaved() {
        const stored = conflict.value;
        if (!stored) return;
        conflict.value = null;
        version.value = stored.version ?? null;
        savedAt.value = stored.draft_saved_at;
        // Assigning the fields triggers the watcher; the stored text needs no save.
        skipSchedule = true;
        Object.assign(options.fields, {
            chief_complaint: stored.chief_complaint,
            clinical_notes: stored.clinical_notes,
            diagnosis: stored.diagnosis,
        });
        void nextTick(() => {
            skipSchedule = false;
            clearTimeout(timer);
            state.value = 'saved';
        });
    }

    onBeforeUnmount(() => {
        clearTimeout(timer);
        clearTimeout(previewTimer);
    });

    const statusText = computed(() => {
        switch (state.value) {
            case 'dirty':
                return 'Unsaved changes: draft will save automatically';
            case 'saving':
                return 'Saving draft…';
            case 'conflict':
                return 'This note was changed somewhere else. Choose which version to keep.';
            case 'error':
                return errorMessage.value ?? 'Draft could not be saved. Check the connection and try again.';
            default:
                return savedAt.value ? `Draft saved at ${formatTime(savedAt.value)}` : 'Draft not saved yet';
        }
    });

    function cancelPending() {
        clearTimeout(timer);
    }

    return { state, savedAt, version, conflict, statusText, save, settle, keepMine, loadSaved, cancelPending };
}
