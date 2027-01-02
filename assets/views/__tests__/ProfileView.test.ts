import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const get = vi.fn();
vi.mock('@/api/client', () => ({
  apiClient: { get: (...a: unknown[]) => get(...a) },
  call: async (fn: () => Promise<{ data: unknown }>) => ({ ok: true, data: (await fn()).data }),
}));
vi.mock('vue-router', async (original) => ({
  ...(await original<typeof import('vue-router')>()),
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
}));

import { i18n, setLocale } from '@/i18n';
import ProfileView from '../ProfileView.vue';

async function mountWith(bioEn: string | null) {
  get.mockResolvedValue({ data: { bio: 'Biographie française.', bioEn, stack: [], links: {}, photoUrl: null } });
  const w = mount(ProfileView, { global: { plugins: [i18n] } });
  await flushPromises();
  return w;
}

describe('ProfileView', () => {
  afterEach(() => setLocale('fr'));

  it('shows the biography in the language of the page', async () => {
    await setLocale('en');
    const w = await mountWith('English biography.');
    expect(w.text()).toContain('English biography.');

    await setLocale('fr');
    await flushPromises();
    expect(w.text()).toContain('Biographie française.');
  });

  it('shows the French biography when the English one is empty', async () => {
    await setLocale('en');
    expect((await mountWith(null)).text()).toContain('Biographie française.');
  });
});
