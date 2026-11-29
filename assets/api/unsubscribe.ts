import { apiClient, call, type ApiResult } from '@/api/client';
import type { UnsubscribeState } from '@/types';

/** Public unsubscribe page API: the signed link (id + signature) is the only credential. */

export function fetchUnsubscribe(id: string, signature: string): Promise<ApiResult<UnsubscribeState>> {
  return call<UnsubscribeState>(() => apiClient.get(`/unsubscribe/${id}/${signature}`));
}

export function confirmUnsubscribe(id: string, signature: string): Promise<ApiResult<UnsubscribeState>> {
  return call<UnsubscribeState>(() => apiClient.post(`/unsubscribe/${id}/${signature}`));
}
