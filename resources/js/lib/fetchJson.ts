export class ApiRequestError extends Error {
    public readonly status: number;
    public readonly errors: Record<string, string[]>;

    constructor(message: string, status: number, errors: Record<string, string[]> = {}) {
        super(message);
        this.name = 'ApiRequestError';
        this.status = status;
        this.errors = errors;
    }
}

function readXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : null;
}

export async function fetchJson<T>(url: string, init: RequestInit = {}): Promise<T> {
    const headers = new Headers(init.headers);
    headers.set('Accept', 'application/json');
    headers.set('X-Requested-With', 'XMLHttpRequest');

    const method = (init.method ?? 'GET').toUpperCase();
    const token = readXsrfToken();
    if (token && method !== 'GET' && method !== 'HEAD') {
        headers.set('X-XSRF-TOKEN', token);
    }

    if (init.body && !headers.has('Content-Type')) {
        headers.set('Content-Type', 'application/json');
    }

    const response = await fetch(url, {
        credentials: 'same-origin',
        ...init,
        method,
        headers,
    });

    const payload = (await response.json().catch(() => null)) as {
        message?: string;
        errors?: Record<string, string[]>;
    } | null;

    if (!response.ok) {
        const errors = payload?.errors ?? {};
        const firstError = Object.values(errors)[0]?.[0];
        const message = firstError ?? payload?.message ?? `Request failed (${response.status})`;
        throw new ApiRequestError(message, response.status, errors);
    }

    return payload as T;
}
