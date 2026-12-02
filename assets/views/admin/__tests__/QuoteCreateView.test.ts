import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';

const get = vi.fn();
const post = vi.fn();
const push = vi.fn();
vi.mock('@/api/client', () => ({
  apiClient: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
  call: async (fn: () => Promise<{ data: unknown }>) => ({ ok: true, data: (await fn()).data }),
}));
vi.mock('vue-router', () => ({ useRouter: () => ({ push }), RouterLink: { template: '<a><slot /></a>' } }));

import QuoteCreateView from '../QuoteCreateView.vue';

const packages = [
  { slug: 'starter', name: 'Starter', oneShotPrice: 119900, monthlyPrice: 2900, maxPages: 3, features: [], highlighted: false },
  { slug: 'standard', name: 'Standard', oneShotPrice: 209900, monthlyPrice: 4900, maxPages: 5, features: [], highlighted: true },
];

function fragment(payload: unknown): string {
  const bytes = new TextEncoder().encode(JSON.stringify(payload));
  return '#prefill=' + btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

async function mountView(hash = '') {
  window.history.replaceState(null, '', `/admin/quotes/new${hash}`);
  get.mockResolvedValue({ data: { packages } });
  setActivePinia(createPinia());
  const w = mount(QuoteCreateView);
  await flushPromises();
  return w;
}

const value = (w: Awaited<ReturnType<typeof mountView>>, test: string) =>
  (w.find(`[data-test="${test}"] input, [data-test="${test}"] textarea, input[data-test="${test}"], select[data-test="${test}"]`).element as HTMLInputElement).value;

describe('QuoteCreateView', () => {
  beforeEach(() => {
    get.mockReset();
    post.mockReset();
    push.mockReset();
    sessionStorage.clear();
  });
  afterEach(() => vi.restoreAllMocks());

  it('prefills from the value the router kept, without touching the history itself', async () => {
    sessionStorage.setItem('mriviere.admin.prefill', fragment({ v: 1, company: 'Salon Exemple', name: 'Marie Test', email: 'marie@exemple.ca', phone: '4505550100', locale: 'en' }));
    window.history.replaceState(null, '', '/admin/quotes/new');
    const replace = vi.spyOn(window.history, 'replaceState');
    get.mockResolvedValue({ data: { packages } });
    setActivePinia(createPinia());
    const w = mount(QuoteCreateView);
    await flushPromises();

    expect(value(w, 'company')).toBe('Salon Exemple');
    expect(value(w, 'name')).toBe('Marie Test');
    expect(value(w, 'email')).toBe('marie@exemple.ca');
    expect(value(w, 'phone')).toBe('4505550100');
    expect(value(w, 'locale')).toBe('en');
    expect(replace).not.toHaveBeenCalled();
    expect(sessionStorage.getItem('mriviere.admin.prefill')).toBeNull();
  });

  it('applies the package, the amounts and the description', async () => {
    post.mockResolvedValue({ data: { id: 'q-offer', mailSent: true } });
    const w = await mountView(fragment({ v: 1, company: 'Salon Exemple', name: 'Marie Test', email: 'marie@exemple.ca',
      phone: '4505550100', package: 'starter', one_shot: '1549', monthly: '29.00',
      description: 'Site STARTER de 2 pages : accueil, contact. Réservation en ligne.' }));

    expect(value(w, 'package')).toBe('starter');
    expect(value(w, 'one-shot')).toBe('1549');
    expect(value(w, 'monthly')).toBe('29'); // affiché comme les prix des forfaits (virgule, sans ,00)
    expect(value(w, 'description')).toBe('Site STARTER de 2 pages : accueil, contact. Réservation en ligne.');

    await w.find('form').trigger('submit');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/admin/quotes', expect.objectContaining({
      package: 'starter', totalOneShot: 154900, totalMonthly: 2900,
      projectDescription: 'Site STARTER de 2 pages : accueil, contact. Réservation en ligne.',
    }));
  });

  it('shows prefilled decimal amounts with a comma', async () => {
    const w = await mountView(fragment({ v: 1, company: 'A', package: 'starter', one_shot: '1549.50', monthly: '29.00' }));

    expect(value(w, 'one-shot')).toBe('1549,50');
    expect(value(w, 'monthly')).toBe('29');
  });

  it('uses the package prices even when the packages were loaded before the page opened', async () => {
    window.history.replaceState(null, '', `/admin/quotes/new${fragment({ v: 1, company: 'A', package: 'starter' })}`);
    get.mockResolvedValue({ data: { packages } });
    setActivePinia(createPinia());
    const { usePackagesStore } = await import('@/stores/packages');
    await usePackagesStore().ensureLoaded();
    const w = mount(QuoteCreateView);
    await flushPromises();

    expect(value(w, 'package')).toBe('starter');
    expect(value(w, 'one-shot')).toBe('1199');
    expect(value(w, 'monthly')).toBe('29');
  });

  it('uses the prefilled package prices when the amounts are missing', async () => {
    const w = await mountView(fragment({ v: 1, company: 'Salon Exemple', package: 'starter' }));

    expect(value(w, 'package')).toBe('starter');
    expect(value(w, 'one-shot')).toBe('1199');
    expect(value(w, 'monthly')).toBe('29');
  });

  it('resets the amounts to the chosen package prices', async () => {
    const w = await mountView();
    expect(value(w, 'one-shot')).toBe('2099');

    await w.find('select[data-test="package"]').setValue('starter');

    expect(value(w, 'one-shot')).toBe('1199');
    expect(value(w, 'monthly')).toBe('29');
  });

  it('shows the server message on a 409', async () => {
    post.mockRejectedValue({ response: { status: 409, data: { error: "Cette adresse s'est désabonnée le 2026-12-01 : aucun devis ne peut lui être envoyé par courriel." } } });
    const w = await mountView(fragment({ v: 1, company: 'Salon Exemple', name: 'Marie Test', email: 'marie@exemple.ca', phone: '4505550100' }));
    await w.find('[data-test="description"] textarea').setValue('Site vitrine de cinq pages.');

    await w.find('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain("Cette adresse s'est désabonnée le 2026-12-01");
    expect(push).not.toHaveBeenCalled();
  });

  it('sends the amounts in cents and opens the new quote', async () => {
    post.mockResolvedValue({ data: { id: 'q-new', mailSent: true } });
    const w = await mountView(fragment({ v: 1, company: 'Salon Exemple', name: 'Marie Test', email: 'marie@exemple.ca', phone: '4505550100' }));
    await w.find('input[data-test="one-shot"]').setValue('1999,50');
    await w.find('[data-test="description"] textarea').setValue('Site vitrine de cinq pages.');

    await w.find('form').trigger('submit');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/admin/quotes', expect.objectContaining({
      package: 'standard', clientCompany: 'Salon Exemple', clientName: 'Marie Test', clientEmail: 'marie@exemple.ca',
      clientPhone: '4505550100', locale: 'fr', projectDescription: 'Site vitrine de cinq pages.', totalOneShot: 199950, totalMonthly: 4900,
    }));
    expect(push).toHaveBeenCalledWith({ name: 'admin-quote', params: { id: 'q-new' } });
  });
});
