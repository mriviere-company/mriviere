import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const ID = '0192f0c4-7c1e-7d55-9a3b-3c1f2e4d5a6b';
const SIG = '0123456789abcdef0123456789abcdef';

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: ID, signature: SIG }, query: { locale: 'fr' } }),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}));
vi.mock('@/api/unsubscribe', () => ({ fetchUnsubscribe: vi.fn(), confirmUnsubscribe: vi.fn() }));

import { i18n } from '@/i18n';
import { confirmUnsubscribe, fetchUnsubscribe } from '@/api/unsubscribe';
import UnsubscribeView from '../UnsubscribeView.vue';

const t = (key: string, values?: Record<string, unknown>) => (values ? i18n.global.t(key, values) : i18n.global.t(key));

async function mountView() {
  const wrapper = mount(UnsubscribeView, { global: { plugins: [i18n] } });
  await flushPromises();
  return wrapper;
}

describe('UnsubscribeView', () => {
  beforeEach(() => {
    vi.mocked(fetchUnsubscribe).mockReset();
    vi.mocked(confirmUnsubscribe).mockReset();
  });

  it('shows the masked address, then the done message after Confirmer', async () => {
    vi.mocked(fetchUnsubscribe).mockResolvedValue({ ok: true, data: { maskedEmail: 'm***@exemple.ca', unsubscribed: false } });
    vi.mocked(confirmUnsubscribe).mockResolvedValue({ ok: true, data: { maskedEmail: 'm***@exemple.ca', unsubscribed: true } });
    const wrapper = await mountView();

    expect(fetchUnsubscribe).toHaveBeenCalledWith(ID, SIG);
    expect(wrapper.text()).toContain(t('unsubscribe.lead', { email: 'm***@exemple.ca' }));
    expect(confirmUnsubscribe).not.toHaveBeenCalled();

    await wrapper.findAll('button').find((b) => b.text().includes(t('unsubscribe.confirm')))!.trigger('click');
    await flushPromises();

    expect(confirmUnsubscribe).toHaveBeenCalledWith(ID, SIG);
    expect(wrapper.text()).toContain(t('unsubscribe.done'));
  });

  it('shows the done message straight away when already unsubscribed', async () => {
    vi.mocked(fetchUnsubscribe).mockResolvedValue({ ok: true, data: { maskedEmail: 'm***@exemple.ca', unsubscribed: true } });
    const wrapper = await mountView();

    expect(wrapper.text()).toContain(t('unsubscribe.done'));
    expect(wrapper.findAll('button')).toHaveLength(0);
  });

  it('shows the invalid-link message on a 404', async () => {
    vi.mocked(fetchUnsubscribe).mockResolvedValue({ ok: false, error: 'link_invalid', status: 404 });
    const wrapper = await mountView();

    expect(wrapper.text()).toContain(t('unsubscribe.invalid'));
  });

  it('shows a generic error when the server cannot be reached', async () => {
    vi.mocked(fetchUnsubscribe).mockResolvedValue({ ok: false, error: 'Network Error' });
    const wrapper = await mountView();

    expect(wrapper.text()).toContain(t('unsubscribe.error'));
  });

  it('offers to try again after a network error, then shows the page', async () => {
    vi.mocked(fetchUnsubscribe)
      .mockResolvedValueOnce({ ok: false, error: 'Network Error' })
      .mockResolvedValueOnce({ ok: true, data: { maskedEmail: 'm•••@exemple.ca', unsubscribed: false } });
    const wrapper = await mountView();

    await wrapper.findAll('button').find((b) => b.text().includes(t('unsubscribe.retry')))!.trigger('click');
    await flushPromises();

    expect(fetchUnsubscribe).toHaveBeenCalledTimes(2);
    expect(wrapper.text()).toContain(t('unsubscribe.lead', { email: 'm•••@exemple.ca' }));
  });

  it('re-reads the state when Confirmer failed, so a recorded opt-out shows as done', async () => {
    vi.mocked(fetchUnsubscribe)
      .mockResolvedValueOnce({ ok: true, data: { maskedEmail: 'm•••@exemple.ca', unsubscribed: false } })
      .mockResolvedValueOnce({ ok: true, data: { maskedEmail: 'm•••@exemple.ca', unsubscribed: true } });
    vi.mocked(confirmUnsubscribe).mockResolvedValue({ ok: false, error: 'Network Error' });
    const wrapper = await mountView();
    await wrapper.findAll('button').find((b) => b.text().includes(t('unsubscribe.confirm')))!.trigger('click');
    await flushPromises();

    await wrapper.findAll('button').find((b) => b.text().includes(t('unsubscribe.retry')))!.trigger('click');
    await flushPromises();

    expect(confirmUnsubscribe).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).toContain(t('unsubscribe.done'));
  });
});
