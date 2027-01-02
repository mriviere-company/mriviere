import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import type { Component } from 'vue';

const get = vi.fn();
vi.mock('@/api/client', () => ({
  apiClient: { get: (...a: unknown[]) => get(...a) },
  call: async (fn: () => Promise<{ data: unknown }>) => ({ ok: true, data: (await fn()).data }),
}));
vi.mock('vue-router', async (original) => ({
  ...(await original<typeof import('vue-router')>()),
  useRoute: () => ({ params: { slug: 'standard' }, query: {} }),
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
}));

import { i18n, setLocale } from '@/i18n';
import HomeView from '../HomeView.vue';
import PackageDetailView from '../PackageDetailView.vue';
import PricingView from '../PricingView.vue';

const packages = [{
  slug: 'standard', name: 'Standard', oneShotPrice: 209900, monthlyPrice: 7900, maxPages: 5, highlighted: true,
  features: [
    { label: 'Galerie photos', labelEn: 'Photo gallery', included: true },
    { label: 'Boutique en ligne', included: true },
  ],
}];

const views: [string, Component][] = [['HomeView', HomeView], ['PricingView', PricingView], ['PackageDetailView', PackageDetailView]];

describe.each(views)('%s: plan features', (_name, view) => {
  afterEach(() => setLocale('fr'));

  it('follows the language, and keeps the French label when there is no English one', async () => {
    get.mockResolvedValue({ data: { packages } });
    await setLocale('en');
    const w = mount(view, { global: { plugins: [i18n, createPinia()] } });
    await flushPromises();

    expect(w.text()).toContain('Photo gallery');
    expect(w.text()).not.toContain('Galerie photos');
    expect(w.text()).toContain('Boutique en ligne');

    await setLocale('fr');
    await flushPromises();
    expect(w.text()).toContain('Galerie photos');
    expect(w.text()).not.toContain('Photo gallery');
  });
});
