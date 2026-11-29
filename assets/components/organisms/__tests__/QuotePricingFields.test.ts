import { beforeEach, describe, expect, it } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { nextTick } from 'vue';
import { usePackagesStore } from '@/stores/packages';
import type { PackageDto, PackageSlug } from '@/types';
import QuotePricingFields from '../QuotePricingFields.vue';

const packages = [
  { slug: 'starter', name: 'Starter', oneShotPrice: 119900, monthlyPrice: 2900, maxPages: 3, features: [], highlighted: false },
  { slug: 'standard', name: 'Standard', oneShotPrice: 209950, monthlyPrice: 4900, maxPages: 5, features: [], highlighted: true },
] as PackageDto[];

function mountFields(props: { package: PackageSlug; oneShot: string; monthly: string; errors?: Record<string, string> }) {
  const w: VueWrapper = mount(QuotePricingFields, {
    props: {
      ...props,
      'onUpdate:package': (v: PackageSlug) => w.setProps({ package: v }),
      'onUpdate:oneShot': (v: string) => w.setProps({ oneShot: v }),
      'onUpdate:monthly': (v: string) => w.setProps({ monthly: v }),
    },
  });
  return w;
}

const value = (w: VueWrapper, test: string) => (w.get(`[data-test="${test}"]`).element as HTMLInputElement).value;

describe('QuotePricingFields', () => {
  beforeEach(() => setActivePinia(createPinia()));

  it('fills empty amounts with the package prices once the packages arrive', async () => {
    const w = mountFields({ package: 'standard', oneShot: '', monthly: '' });
    expect(value(w, 'one-shot')).toBe('');

    usePackagesStore().items = packages;
    await nextTick();
    await nextTick();

    expect(value(w, 'one-shot')).toBe('2099,50');
    expect(value(w, 'monthly')).toBe('49');
    expect(w.findAll('option').map((o) => o.text())).toEqual(['Starter', 'Standard']);
  });

  it('resets the amounts to the prices of the package picked', async () => {
    usePackagesStore().items = packages;
    const w = mountFields({ package: 'standard', oneShot: '1500', monthly: '40' });

    await w.get('select[data-test="package"]').setValue('starter');

    expect(w.emitted('update:package')).toEqual([['starter']]);
    expect(value(w, 'one-shot')).toBe('1199');
    expect(value(w, 'monthly')).toBe('29');
  });

  it('keeps amounts already typed or saved on the quote', async () => {
    usePackagesStore().items = packages;
    const w = mountFields({ package: 'standard', oneShot: '1500', monthly: '40' });
    await nextTick();

    expect(value(w, 'one-shot')).toBe('1500');
    expect(value(w, 'monthly')).toBe('40');
  });

  it('shows the field errors from the server', () => {
    const w = mountFields({ package: 'standard', oneShot: '', monthly: '', errors: { totalOneShot: 'Montant invalide.', package: 'Forfait inactif ou introuvable.' } });

    expect(w.text()).toContain('Montant invalide.');
    expect(w.text()).toContain('Forfait inactif ou introuvable.');
  });
});
