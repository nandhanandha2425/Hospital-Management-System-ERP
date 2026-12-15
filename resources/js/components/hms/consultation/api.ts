function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export interface JsonResult<T = any> {
    ok: boolean;
    status: number;
    data: T | null;
}

/**
 * JSON request for endpoints that answer with JSON (autosave), where an Inertia visit would show an error modal.
 * Never logs the body: it holds clinical text.
 */
export async function jsonRequest<T = any>(method: 'PUT' | 'POST', url: string, body: Record<string, unknown>): Promise<JsonResult<T>> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(body),
    });

    let data: T | null = null;
    try {
        data = (await response.json()) as T;
    } catch {
        data = null;
    }

    return { ok: response.ok, status: response.status, data };
}
