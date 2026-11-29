import { beforeEach, describe, expect, it, vi } from 'vitest';
import fr from '@/locales/fr.json';
import en from '@/locales/en.json';

vi.mock('@/api/client', async (importOriginal) => {
  const original = await importOriginal<typeof import('@/api/client')>();
  return { ...original, apiClient: { get: vi.fn(), post: vi.fn() } };
});

import { apiClient } from '@/api/client';
import { fetchPayment, paymentErrorKey, signQuote, startCheckout } from '../quotePayment';

const ID = '01938a00-0000-7000-8000-00000000e2f1';
const TOKEN = 'tok_123';

function httpError(status: number, error?: string): unknown {
  return { message: `Request failed with status code ${status}`, response: { status, data: error ? { error } : {} } };
}

function hasKey(messages: unknown, key: string): boolean {
  return typeof key.split('.').reduce<unknown>(
    (node, part) => (node !== null && typeof node === 'object' ? (node as Record<string, unknown>)[part] : undefined),
    messages,
  ) === 'string';
}

describe('quotePayment API', () => {
  beforeEach(() => {
    vi.mocked(apiClient.get).mockReset();
    vi.mocked(apiClient.post).mockReset();
  });

  it('fetches the payment view with the token as query parameter', async () => {
    vi.mocked(apiClient.get).mockResolvedValueOnce({ data: { id: ID, status: 'accepted' } });

    const res = await fetchPayment(ID, TOKEN);

    expect(apiClient.get).toHaveBeenCalledWith(`/quotes/${ID}/payment`, { params: { t: TOKEN } });
    expect(res).toEqual({ ok: true, data: { id: ID, status: 'accepted' } });
  });

  it('posts the token, signer name, consent and drawn signature to sign', async () => {
    vi.mocked(apiClient.post).mockResolvedValueOnce({ data: { id: ID, status: 'signed' } });

    const res = await signQuote(ID, TOKEN, { signerName: 'Élodie', accepted: true, signature: 'data:image/png;base64,AAAA' });

    expect(apiClient.post).toHaveBeenCalledWith(`/quotes/${ID}/sign`, {
      t: TOKEN,
      signerName: 'Élodie',
      accepted: true,
      signature: 'data:image/png;base64,AAAA',
    });
    expect(res.ok).toBe(true);
  });

  it('posts the token to start the checkout and returns the Stripe URL', async () => {
    vi.mocked(apiClient.post).mockResolvedValueOnce({ data: { checkoutUrl: 'https://checkout.stripe.com/c/pay/cs_test' } });

    const res = await startCheckout(ID, TOKEN);

    expect(apiClient.post).toHaveBeenCalledWith(`/quotes/${ID}/checkout`, { t: TOKEN });
    expect(res).toEqual({ ok: true, data: { checkoutUrl: 'https://checkout.stripe.com/c/pay/cs_test' } });
  });

  it('returns the API error code and HTTP status on failure', async () => {
    vi.mocked(apiClient.post).mockRejectedValueOnce(httpError(410, 'link_expired'));

    const res = await startCheckout(ID, TOKEN);

    expect(res).toEqual({ ok: false, error: 'link_expired', status: 410 });
  });
});

describe('paymentErrorKey', () => {
  it('maps 410 to linkExpired', () => {
    expect(paymentErrorKey('link_expired', 410)).toBe('payment.errors.linkExpired');
  });

  it.each([
    ['link_invalid', 404, 'payment.errors.linkInvalid'],
    ['not_signable', 409, 'payment.errors.notSignable'],
    ['not_payable', 409, 'payment.errors.notPayable'],
    ['invalid_signature', 400, 'payment.errors.invalidSignature'],
    ['payment_processing', 409, 'payment.errors.paymentProcessing'],
  ])('maps %s (%i) to %s', (error, status, key) => {
    expect(paymentErrorKey(error, status)).toBe(key);
  });

  it('falls back on the HTTP status when the body has no known error code', () => {
    expect(paymentErrorKey('Request failed with status code 404', 404)).toBe('payment.errors.linkInvalid');
    expect(paymentErrorKey(undefined, 410)).toBe('payment.errors.linkExpired');
  });

  it('maps unknown errors to generic', () => {
    expect(paymentErrorKey('rate_limited', 429)).toBe('payment.errors.generic');
    expect(paymentErrorKey('Network Error')).toBe('payment.errors.generic');
    expect(paymentErrorKey(undefined)).toBe('payment.errors.generic');
  });

  it('only returns keys that exist in both locales', () => {
    const keys = ['link_invalid', 'link_expired', 'not_signable', 'not_payable', 'invalid_signature', 'payment_processing', 'boom'].map((e) => paymentErrorKey(e));
    for (const key of keys) {
      expect(hasKey(fr, key), `fr: ${key}`).toBe(true);
      expect(hasKey(en, key), `en: ${key}`).toBe(true);
    }
  });
});
