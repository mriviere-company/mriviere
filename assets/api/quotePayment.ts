import { apiClient, call, type ApiResult } from '@/api/client';
import type { QuoteCheckoutResponse, QuotePaymentView, QuoteSignPayload } from '@/types';

/** Public "Votre devis" page API — every call carries the payment-link token `t`. */

export function fetchPayment(id: string, token: string): Promise<ApiResult<QuotePaymentView>> {
  return call<QuotePaymentView>(() => apiClient.get(`/quotes/${id}/payment`, { params: { t: token } }));
}

export function signQuote(id: string, token: string, payload: QuoteSignPayload): Promise<ApiResult<QuotePaymentView>> {
  return call<QuotePaymentView>(() => apiClient.post(`/quotes/${id}/sign`, { t: token, ...payload }));
}

export function startCheckout(id: string, token: string): Promise<ApiResult<QuoteCheckoutResponse>> {
  return call<QuoteCheckoutResponse>(() => apiClient.post(`/quotes/${id}/checkout`, { t: token }));
}

const KEY_BY_ERROR = new Map<string, string>([
  ['link_invalid', 'linkInvalid'],
  ['link_expired', 'linkExpired'],
  ['not_signable', 'notSignable'],
  ['not_payable', 'notPayable'],
  ['invalid_signature', 'invalidSignature'],
  // A previous Checkout session was paid; the webhook has not confirmed it yet.
  ['payment_processing', 'paymentProcessing'],
]);

// Used when the body carries no known code (e.g. a framework 404 for a malformed id).
const KEY_BY_STATUS = new Map<number, string>([
  [404, 'linkInvalid'],
  [410, 'linkExpired'],
]);

/** i18n key (`payment.errors.*`) for an API error code and/or HTTP status. */
export function paymentErrorKey(error: string | undefined, status?: number): string {
  const byError = error === undefined ? undefined : KEY_BY_ERROR.get(error);
  const byStatus = status === undefined ? undefined : KEY_BY_STATUS.get(status);
  return `payment.errors.${byError ?? byStatus ?? 'generic'}`;
}
