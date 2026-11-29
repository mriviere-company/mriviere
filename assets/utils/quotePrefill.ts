/**
 * Prefill of the admin « Nouveau devis » page by the local prospecting tool (spec §7):
 * `/admin/quotes/new#prefill=<base64url without "=" of the UTF-8 JSON>`. The fragment never
 * reaches the server; this module decodes it, keeps only valid fields, and carries it across
 * the login page without ever copying it into `?redirect=`.
 */

export type QuotePrefill = { company?: string; name?: string; email?: string; phone?: string; locale?: 'fr' | 'en' };

export const PREFILL_STORAGE_KEY = 'mriviere.admin.prefill';
const PREFIX = '#prefill=';
const EMAIL_RE = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;

function text(value: unknown, min: number, max: number): string | undefined {
  if (typeof value !== 'string') return undefined;
  const trimmed = value.trim();
  return trimmed.length >= min && trimmed.length <= max ? trimmed : undefined;
}

export function parsePrefill(hash: string): QuotePrefill {
  if (!hash.startsWith(PREFIX)) return {};
  let data: Record<string, unknown>;
  try {
    let b64 = hash.slice(PREFIX.length).replace(/-/g, '+').replace(/_/g, '/');
    b64 += '='.repeat((4 - (b64.length % 4)) % 4);
    const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
    const parsed: unknown = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes));
    if (typeof parsed !== 'object' || parsed === null) return {};
    data = parsed as Record<string, unknown>;
  } catch {
    return {};
  }
  if (data.v !== 1) return {};

  const out: QuotePrefill = {};
  const company = text(data.company, 1, 128);
  const name = text(data.name, 2, 128);
  const email = text(data.email, 3, 180);
  const phone = text(data.phone, 6, 32);
  if (company) out.company = company;
  if (name) out.name = name;
  if (email && EMAIL_RE.test(email)) out.email = email;
  if (phone) out.phone = phone;
  if (data.locale === 'fr' || data.locale === 'en') out.locale = data.locale;
  return out;
}

/** The live fragment, else the one kept while Matthieu logged in; the kept copy is always cleared. */
export function takePendingPrefill(location: Pick<Location, 'hash'>, storage: Storage): string {
  let stored = '';
  try {
    stored = storage.getItem(PREFILL_STORAGE_KEY) ?? '';
    storage.removeItem(PREFILL_STORAGE_KEY);
  } catch {
    /* storage unavailable */
  }
  return location.hash.startsWith(PREFIX) ? location.hash : stored;
}

/** Login redirect of the admin guard: the prefill fragment is kept in session storage, never in the URL. */
export function loginRedirect(to: { fullPath: string; hash: string }, storage: Storage | null): { name: 'admin-login'; query: { redirect: string } } {
  if (to.hash.startsWith(PREFIX)) {
    try {
      storage?.setItem(PREFILL_STORAGE_KEY, to.hash);
    } catch {
      /* storage unavailable: the form simply opens empty */
    }
  }
  return { name: 'admin-login', query: { redirect: to.fullPath.split('#')[0] } };
}

/**
 * Logged-in path of the admin guard: a URL carrying `#prefill=` is re-navigated without it
 * (`replace: true`, so neither the address bar nor the history entry keeps the contact
 * details), the fragment being handed to the page through session storage. Done in the
 * router rather than with history.replaceState, which Vue Router would overwrite later.
 */
export function stripPrefill<Q>(to: { path: string; query: Q; hash: string }, storage: Storage | null): { path: string; query: Q; hash: ''; replace: true } | null {
  if (!to.hash.startsWith(PREFIX)) return null;
  try {
    storage?.setItem(PREFILL_STORAGE_KEY, to.hash);
  } catch {
    /* storage unavailable: the form opens empty, the fragment is still dropped */
  }
  return { path: to.path, query: to.query, hash: '', replace: true };
}

/** `window.sessionStorage`, or null when the browser refuses access to it. */
export function sessionStore(): Storage | null {
  try {
    return window.sessionStorage;
  } catch {
    return null;
  }
}
