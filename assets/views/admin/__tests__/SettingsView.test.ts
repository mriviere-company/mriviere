import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const get = vi.fn();
const put = vi.fn();
vi.mock('@/api/client', () => ({
  apiClient: { get: (...a: unknown[]) => get(...a), put: (...a: unknown[]) => put(...a) },
  call: async (fn: () => Promise<{ data: unknown }>) => ({ ok: true, data: (await fn()).data }),
}));

import SettingsView from '../SettingsView.vue';

describe('SettingsView', () => {
  it('edits the two biographies separately', async () => {
    get.mockResolvedValue({ data: { bio: 'Biographie française.', bioEn: 'English biography.', stack: ['PHP'], links: {}, photoUrl: null } });
    put.mockResolvedValue({ data: { ok: true } });
    const w = mount(SettingsView);
    await flushPromises();

    const [fr, en] = w.findAll('textarea');
    expect(fr.element.value).toBe('Biographie française.');
    expect(en.element.value).toBe('English biography.');
    expect(fr.attributes('required')).toBeDefined();
    expect(en.attributes('required')).toBeUndefined();

    await en.setValue('New English biography.');
    await w.find('form').trigger('submit');
    await flushPromises();

    expect(put).toHaveBeenCalledWith('/admin/profile', expect.objectContaining({ bio: 'Biographie française.', bioEn: 'New English biography.' }));
  });

  it('shows an empty field when there is no English biography', async () => {
    get.mockResolvedValue({ data: { bio: 'Biographie française.', bioEn: null, stack: [], links: {}, photoUrl: null } });
    const w = mount(SettingsView);
    await flushPromises();

    expect(w.findAll('textarea')[1].element.value).toBe('');
  });
});
