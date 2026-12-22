export type ApiUser = {
  id: number;
  name: string;
  email: string;
  roles: string[];
  permissions: string[];
  employee_id: number | null;
  default_company_id?: number | null;
};

export class ApiError extends Error {
  constructor(message: string, readonly status: number, readonly errors: Record<string, string[]> = {}) {
    super(message);
  }
}

export type ApiPagination = {
  current_page?: number;
  last_page: number;
  per_page?: number;
  total?: number;
};

export type ApiResult<T> = {
  data: T;
  meta?: {
    pagination?: ApiPagination;
    last_page?: number;
  };
};

type ApiOptions = Omit<RequestInit, "body"> & { body?: unknown };

export async function api<T>(path: string, { body, ...options }: ApiOptions = {}): Promise<ApiResult<T>> {
  const headers = new Headers(options.headers);
  const multipart = body instanceof FormData;
  if (body !== undefined && !multipart) headers.set("Content-Type", "application/json");
  const response = await fetch(`/api/${path}`, { ...options, headers, body: multipart ? body : JSON.stringify(body) });
  if (response.status === 204) return { data: null as T };
  const payload = await response.json().catch(() => null);
  if (!response.ok) {
    if (response.status === 401 && path !== "auth/login") window.location.replace("/login");
    const fields = Object.values(payload?.errors ?? {}).flat().filter(value => typeof value === "string");
    const message = fields.length ? fields.join(" ") : payload?.message || `Permintaan gagal (${response.status}).`;
    const errors = Object.fromEntries(Object.entries(payload?.errors ?? {}).map(([key, value]) =>
      [key, (Array.isArray(value) ? value : [value]).filter((entry): entry is string => typeof entry === "string")]));
    throw new ApiError(message, response.status, errors);
  }
  return payload as ApiResult<T>;
}

export async function apiList<T>(path: string, signal?: AbortSignal): Promise<T[]> {
  const [resource, query] = path.split("?", 2);
  const params = new URLSearchParams(query);
  params.set("per_page", "100");
  const rows: T[] = [];
  let lastPage = 1;
  for (let page = 1; page <= lastPage; page++) {
    params.set("page", String(page));
    const result = await api<T[]>(`${resource}?${params}`, { signal });
    rows.push(...result.data);
    lastPage = result.meta?.pagination?.last_page ?? 1;
  }
  return rows;
}


const pendingLists = new Map<string, Promise<unknown[]>>();

export function apiListShared<T>(
  path: string,
  userId: number,
  signal?: AbortSignal,
): Promise<T[]> {
  if (signal?.aborted) {
    return Promise.reject(
      new DOMException("Request dibatalkan.", "AbortError"),
    );
  }

  const key = `${userId}:${path}`;

  let pending = pendingLists.get(key);

  if (!pending) {
    pending = apiList<unknown>(path);

    pendingLists.set(key, pending);

    const cleanup = () => {
      if (pendingLists.get(key) === pending) {
        pendingLists.delete(key);
      }
    };

    void pending.then(cleanup, cleanup);
  }

  const request = pending as Promise<T[]>;

  if (!signal) {
    return request;
  }

  return new Promise<T[]>((resolve, reject) => {
    const abort = () => {
      reject(
        new DOMException("Request dibatalkan.", "AbortError"),
      );
    };

    signal.addEventListener("abort", abort, { once: true });

    request.then(
      data => {
        signal.removeEventListener("abort", abort);

        if (!signal.aborted) {
          resolve(data);
        }
      },
      error => {
        signal.removeEventListener("abort", abort);
        reject(error);
      },
    );
  });
}

