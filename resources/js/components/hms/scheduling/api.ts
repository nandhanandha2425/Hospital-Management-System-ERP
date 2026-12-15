/** GET helper for the JSON endpoints. Never logs responses: they can hold patient data. */
export async function getJson<T>(url: string, params: Record<string, string>, signal?: AbortSignal): Promise<T> {
    const query = new URLSearchParams(params).toString();
    const response = await fetch(query ? `${url}${url.includes('?') ? '&' : '?'}${query}` : url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });

    if (!response.ok) {
        throw new Error(`Request failed (${response.status})`);
    }

    return (await response.json()) as T;
}

/** Fill a "{name}" placeholder in an endpoint template. */
export function fillTemplate(template: string, name: string, id: string | number): string {
    return template.replace(`{${name}}`, encodeURIComponent(String(id)));
}
