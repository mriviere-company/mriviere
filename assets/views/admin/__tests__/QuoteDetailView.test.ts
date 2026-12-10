import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';

const get = vi.fn();
const post = vi.fn();
vi.mock('@/api/client', () => ({
  apiClient: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
  call: async (fn: () => Promise<{ data: unknown }>) => {
    try {
      return { ok: true, data: (await fn()).data };
    } catch (e) {
      const err = e as { response?: { status: number; data: { error: string } } };
      return { ok: false, status: err.response?.status, error: err.response?.data.error ?? 'x' };
    }
  },
}));
const route = vi.hoisted(() => ({ params: { id: 'q1' }, query: {} as Record<string, string> }));
const replace = vi.hoisted(() => vi.fn());
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => ({ replace }), RouterLink: { template: '<a><slot /></a>' } }));

import QuoteDetailView from '../QuoteDetailView.vue';

const packages = [
  { slug: 'starter', name: 'Starter', oneShotPrice: 39900, monthlyPrice: 2900, maxPages: 5, features: [], highlighted: false },
  { slug: 'standard', name: 'Standard', oneShotPrice: 59900, monthlyPrice: 4900, maxPages: 10, features: [], highlighted: true },
];

function detail(over: Record<string, unknown> = {}) {
  return {
    id: 'q1', package: 'starter', clientName: 'Ada', clientEmail: 'a@b.c', clientPhone: '1',
    projectDescription: 'x', totalOneShot: 39900, totalMonthly: 2900, status: 'pending', createdAt: '2026-11-01T10:00:00+00:00',
    adminMessage: null, acceptedAt: null, paymentLinkExpiresAt: null, paymentLinkExpired: false, signatures: [], ...over,
  };
}

function setup(d: Record<string, unknown>) {
  get.mockImplementation((url: string) =>
    Promise.resolve({ data: url === '/packages' ? { packages: packages } : d }));
  setActivePinia(createPinia());
  const w = mount(QuoteDetailView);
  return flushPromises().then(() => w);
}

describe('QuoteDetailView review panel', () => {
  beforeEach(() => { get.mockReset(); post.mockReset(); });

  it('posts accept with package change and dollar inputs', async () => {
    post.mockResolvedValue({ data: detail({ status: 'accepted', package: 'standard' }) });
    const w = await setup(detail());
    await w.get('select[data-test="package"]').setValue('standard');
    expect((w.get('input[data-test="one-shot"]').element as HTMLInputElement).value).toBe('599');
    await w.get('input[data-test="one-shot"]').setValue('1 299,50');
    await w.get('input[data-test="monthly"]').setValue('49');
    await w.get('textarea').setValue('Bonjour');
    await w.get('form').trigger('submit');
    await flushPromises();
    expect(post).toHaveBeenCalledWith('/admin/quotes/q1/accept', {
      package: 'standard', totalOneShot: 129950, totalMonthly: 4900, message: 'Bonjour',
    });
  });

  it('warns when the acceptance email could not be sent', async () => {
    post.mockResolvedValue({ data: { ...detail({ status: 'accepted' }), mailSent: false } });
    const w = await setup(detail());
    await w.get('form').trigger('submit');
    await flushPromises();
    expect(w.get('[data-test="mail-failed"]').text()).toBe('Courriel non envoyé — re-valider pour renvoyer un lien');
  });

  it('shows no email warning when the acceptance email went out', async () => {
    post.mockResolvedValue({ data: { ...detail({ status: 'accepted' }), mailSent: true } });
    const w = await setup(detail());
    await w.get('form').trigger('submit');
    await flushPromises();
    expect(w.find('[data-test="mail-failed"]').exists()).toBe(false);
  });

  it('declines after confirm', async () => {
    post.mockResolvedValue({ data: detail({ status: 'declined' }) });
    vi.stubGlobal('confirm', vi.fn(() => true));
    const w = await setup(detail());
    await w.get('button[data-test="decline"]').trigger('click');
    await flushPromises();
    expect(post).toHaveBeenCalledWith('/admin/quotes/q1/decline', { message: null });
  });

  it('never sends the acceptance message in the refusal email', async () => {
    post.mockResolvedValue({ data: detail({ status: 'declined' }) });
    vi.stubGlobal('confirm', vi.fn(() => true));
    const w = await setup(detail({ status: 'accepted', adminMessage: 'Bienvenue, voici votre devis.' }));
    await w.get('button[data-test="decline"]').trigger('click');
    await flushPromises();
    expect(post).toHaveBeenCalledWith('/admin/quotes/q1/decline', { message: null });
  });

  it('declines with its own message field, empty by default', async () => {
    post.mockResolvedValue({ data: detail({ status: 'declined' }) });
    vi.stubGlobal('confirm', vi.fn(() => true));
    const w = await setup(detail({ status: 'accepted', adminMessage: 'Bienvenue' }));
    const field = w.get('[data-test="decline-message"] textarea');
    expect((field.element as HTMLTextAreaElement).value).toBe('');
    await field.setValue('Hors périmètre');
    await w.get('button[data-test="decline"]').trigger('click');
    await flushPromises();
    expect(post).toHaveBeenCalledWith('/admin/quotes/q1/decline', { message: 'Hors périmètre' });
  });

  it('does not decline when confirm is cancelled', async () => {
    vi.stubGlobal('confirm', vi.fn(() => false));
    const w = await setup(detail());
    await w.get('button[data-test="decline"]').trigger('click');
    expect(post).not.toHaveBeenCalled();
  });

  it('blocks invalid amounts and shows API errors', async () => {
    post.mockRejectedValue({ response: { status: 409, data: { error: 'Transition impossible depuis le statut signed.' } } });
    const w = await setup(detail());
    await w.get('input[data-test="one-shot"]').setValue('abc');
    await w.get('form').trigger('submit');
    expect(post).not.toHaveBeenCalled();
    await w.get('input[data-test="one-shot"]').setValue('399');
    await w.get('form').trigger('submit');
    await flushPromises();
    expect(w.text()).toContain('Transition impossible');
  });

  it('warns on signed, shows expiry and PDF links; hides panel when paid', async () => {
    const sigs = [{ id: 7, signerName: 'Ada', signedAt: '2026-11-02T10:00:00+00:00', ip: '1.2.3.4', invalidatedAt: null, current: true, hasPdf: true }];
    const w = await setup(detail({ status: 'signed', acceptedAt: '2026-11-01T10:00:00+00:00', paymentLinkExpiresAt: '2026-12-01T10:00:00+00:00', paymentLinkExpired: true, signatures: sigs }));
    expect(w.text()).toContain('annule la signature');
    expect(w.text()).toContain('expiré');
    expect(w.find('a[href="/api/admin/quotes/q1/signatures/7/pdf"]').exists()).toBe(true);
    const paid = await setup(detail({ status: 'deposit_paid', signatures: sigs }));
    expect(paid.find('button[data-test="accept"]').exists()).toBe(false);
    expect(paid.find('a[href="/api/admin/quotes/q1/signatures/7/pdf"]').exists()).toBe(true);
  });

  it('ignores paymentLinkExpired on declined quotes', async () => {
    const w = await setup(detail({ status: 'declined', paymentLinkExpired: true }));
    expect(w.text()).not.toContain('expiré');
  });
});

describe('QuoteDetailView phone quotes and unsubscribed addresses', () => {
  beforeEach(() => {
    get.mockReset();
    post.mockReset();
    route.query = {};
  });

  it('flags a phone quote and an unsubscribed address', async () => {
    const w = await setup(detail({ origin: 'phone', clientUnsubscribedAt: '2026-12-01T10:00:00+00:00' }));

    expect(w.text()).toContain('Téléphone');
    expect(w.text()).toContain('Désabonné le');
  });

  it('says the email did not go out when the creation page reports it', async () => {
    route.query = { courriel: 'echec' };
    const w = await setup(detail({ origin: 'phone', status: 'accepted', clientUnsubscribedAt: null }));

    expect(w.find('[data-test="mail-failed"]').exists()).toBe(true);
  });

  it('drops ?courriel from the address, so a reload does not show the notice again', async () => {
    replace.mockReset();
    route.query = { courriel: 'echec', autre: '1' };
    await setup(detail({ origin: 'phone', status: 'accepted' }));

    expect(replace).toHaveBeenCalledWith({ query: { autre: '1' } });
  });

  it('leaves the address alone without the notice', async () => {
    replace.mockReset();
    await setup(detail());

    expect(replace).not.toHaveBeenCalled();
  });
});

describe('QuoteDetailView closing a phone quote', () => {
  beforeEach(() => {
    get.mockReset();
    post.mockReset();
    route.query = {};
  });

  it('says no email will be sent before closing a phone quote', async () => {
    const confirm = vi.fn(() => false);
    vi.stubGlobal('confirm', confirm);
    const w = await setup(detail({ origin: 'phone', status: 'accepted' }));

    await w.get('button[data-test="decline"]').trigger('click');

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('Aucun courriel'));
    expect(post).not.toHaveBeenCalled();
  });
});
