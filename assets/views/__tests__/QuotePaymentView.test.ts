import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { QuotePaymentView as QuotePaymentData } from '@/types';

const ID = '01938a00-0000-7000-8000-00000000e2f1';

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: ID }, query: { t: 'tok_123' } }),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}));
vi.mock('@/router', () => ({
  localePath: (name: string, id?: string) => (id ? `/${name}/${id}` : `/${name}`),
}));
vi.mock('@/api/quotePayment', async (importOriginal) => {
  const original = await importOriginal<typeof import('@/api/quotePayment')>();
  return { ...original, fetchPayment: vi.fn(), signQuote: vi.fn(), startCheckout: vi.fn() };
});

import { i18n } from '@/i18n';
import { fetchPayment, startCheckout } from '@/api/quotePayment';
import QuotePaymentView from '../QuotePaymentView.vue';

const t = (key: string) => i18n.global.t(key);

function signedQuote(): QuotePaymentData {
  return {
    id: ID, status: 'signed', expired: false, locale: 'fr', clientName: 'Ada',
    package: { slug: 'standard', name: 'Standard', maxPages: 5 },
    totalOneShot: 59900, totalMonthly: 4900, deposit: 29950, dueNow: 34850,
    adminMessage: null, expiresAt: '2026-12-28T10:00:00+00:00', cgvVersion: '2026-11-28',
    signature: { signerName: 'Ada', signedAt: '2026-11-28T10:00:00+00:00' },
  };
}

async function mountSigned() {
  vi.mocked(fetchPayment).mockResolvedValue({ ok: true, data: signedQuote() });
  const wrapper = mount(QuotePaymentView, { global: { plugins: [i18n] } });
  await flushPromises();
  return wrapper;
}

function payButton(wrapper: Awaited<ReturnType<typeof mountSigned>>) {
  return wrapper.findAll('button').find((b) => b.text().includes(t('payment.pay')));
}

describe('QuotePaymentView payment', () => {
  beforeEach(() => {
    vi.mocked(fetchPayment).mockReset();
    vi.mocked(startCheckout).mockReset();
  });

  it('shows the pay button for a signed quote', async () => {
    const wrapper = await mountSigned();

    expect(payButton(wrapper)).toBeDefined();
  });

  it('replaces the pay button with a "being confirmed" notice when a payment is already completing', async () => {
    vi.mocked(startCheckout).mockResolvedValue({ ok: false, error: 'payment_processing', status: 409 });
    const wrapper = await mountSigned();

    await payButton(wrapper)!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain(t('payment.states.processingTitle'));
    expect(wrapper.text()).toContain(t('payment.errors.paymentProcessing'));
    expect(payButton(wrapper)).toBeUndefined();
    expect(wrapper.find(`a[href="/quote-confirmation/${ID}"]`).exists()).toBe(true);
    expect(startCheckout).toHaveBeenCalledTimes(1);
  });
});
