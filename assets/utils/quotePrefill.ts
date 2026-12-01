/**
 * Prefill of the admin « Nouveau devis » page by the local prospecting tool (spec §7):
 * `/admin/quotes/new#prefill=<base64url without "=" of the UTF-8 JSON>`. The fragment never
 * reaches the server; this module decodes it, keeps only valid fields, and carries it across
 * the login page without ever copying it into `?redirect=`.
 */

import type { PackageSlug } from '@/types';
import { dollarsToCents } from '@/utils/money';

/** Offer keys (prospecting project 5, spec §9): package, amounts in dollars as typed, description. */
export type QuotePrefill = {
  company?: string;
  name?: string;
  email?: string;
  phone?: string;
  locale?: 'fr' | 'en';
  package?: PackageSlug;
  oneShot?: string;
  monthly?: string;
  description?: string;
};

export const PREFILL_STORAGE_KEY = 'mriviere.admin.prefill';
const PREFIX = '#prefill=';
const EMAIL_RE = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
const PACKAGES: readonly PackageSlug[] = ['starter', 'standard', 'premium'];
const AMOUNT_RE = /^\d{1,6}(\.\d{2})?$/;
const MAX_CENTS = 99_999_999;

/** A dollar amount string from the tool ("2449" or "2449.00"), strictly positive and at most 999 999,99 $. */
function amount(value: unknown): string | undefined {
  if (typeof value !== 'string' || !AMOUNT_RE.test(value)) return undefined;
  const cents = dollarsToCents(value);
  return cents !== null && cents <= MAX_CENTS ? value : undefined;
}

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
  if (typeof data.package === 'string' && (PACKAGES as readonly string[]).includes(data.package)) out.package = data.package as PackageSlug;
  const oneShot = amount(data.one_shot);
  const monthly = amount(data.monthly);
  const description = text(data.description, 10, 5000);
  if (oneShot) out.oneShot = oneShot;
  if (monthly) out.monthly = monthly;
  if (description) out.description = description;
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
