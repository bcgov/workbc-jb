/** Thin fetch wrapper for the PHP JSON API: same-origin cookies, CSRF header on writes, typed errors. */

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public fieldErrors: Record<string, string> = {},
  ) {
    super(message);
  }
}

let csrfToken = '';
export const setCsrfToken = (token: string) => {
  csrfToken = token;
};

type Params = Record<string, string | number | boolean | null | undefined>;

export function queryString(params: Params = {}): string {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== null && value !== undefined && value !== '') search.set(key, String(value));
  }
  const text = search.toString();
  return text ? `?${text}` : '';
}

async function send(method: string, path: string, body?: unknown, keepalive = false): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (method !== 'GET') headers['X-CSRF-Token'] = csrfToken;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const response = await fetch(path, {
    method,
    headers,
    credentials: 'same-origin',
    keepalive,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  if (response.ok) return response;

  let message = `Request failed (${response.status})`;
  let fieldErrors: Record<string, string> = {};
  try {
    const data = await response.json();
    if (typeof data?.error === 'string') message = data.error;
    if (data?.fieldErrors && typeof data.fieldErrors === 'object') fieldErrors = data.fieldErrors;
  } catch {
    /* not JSON */
  }
  if (response.status === 401 && !window.location.pathname.startsWith('/login')) {
    // Session ended: come back to this page after signing in again.
    window.location.assign(`/login?returnTo=${encodeURIComponent(window.location.pathname + window.location.search)}`);
  }
  throw new ApiError(response.status, message, fieldErrors);
}

async function json<T>(method: string, path: string, body?: unknown): Promise<T> {
  return (await send(method, path, body)).json() as Promise<T>;
}

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function filenameFrom(response: Response, fallback: string): string {
  return /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? fallback;
}

export const api = {
  get: <T>(path: string, params?: Params) => json<T>('GET', path + queryString(params)),
  post: <T>(path: string, body: unknown = {}) => json<T>('POST', path, body),
  put: <T>(path: string, body: unknown = {}) => json<T>('PUT', path, body),
  delete: <T>(path: string) => json<T>('DELETE', path),
  /** Fire-and-forget write that survives the page being left (used to release edit locks). */
  beacon: (path: string) => {
    send('POST', path, {}, true).catch(() => undefined);
  },
  async download(path: string, params?: Params) {
    const response = await send('GET', path + queryString(params));
    saveBlob(await response.blob(), filenameFrom(response, 'download.xlsx'));
  },
  async downloadPost(path: string, body: unknown, fallbackName: string) {
    const response = await send('POST', path, body);
    saveBlob(await response.blob(), filenameFrom(response, fallbackName));
  },
};

export { saveBlob };
