<script setup lang="ts">
import { watch } from 'vue';
import { usePackagesStore } from '@/stores/packages';
import { centsToDollarsInput } from '@/utils/money';
import type { PackageSlug } from '@/types';

/**
 * Package and amounts of a quote, shared by the admin pages « Nouveau devis » and the quote
 * review. Admin only, hence French like every /admin view. Picking a package resets the
 * amounts to its prices; empty amounts take them as soon as the packages are loaded.
 */
type PricingField = 'package' | 'totalOneShot' | 'totalMonthly';

defineProps<{ errors?: Partial<Record<PricingField, string>> }>();
const pkg = defineModel<PackageSlug>('package', { required: true });
const oneShot = defineModel<string>('oneShot', { required: true });
const monthly = defineModel<string>('monthly', { required: true });

const packages = usePackagesStore();

function usePackagePrices(slug: string): void {
  const std = packages.bySlug(slug);
  if (!std) return;
  oneShot.value = centsToDollarsInput(std.oneShotPrice);
  monthly.value = centsToDollarsInput(std.monthlyPrice);
}

/** Reads the select itself: the parent's v-model only hands the new package back on its next render. */
function onPick(event: Event): void {
  usePackagePrices((event.target as HTMLSelectElement).value);
}

watch(
  () => packages.items,
  () => {
    if (oneShot.value === '' && monthly.value === '') usePackagePrices(pkg.value);
  },
  { immediate: true },
);
</script>

<template>
  <div class="quote-pricing">
    <label class="quote-pricing__field">
      <span>Forfait</span>
      <select v-model="pkg" data-test="package" @change="onPick">
        <option v-for="p in packages.items" :key="p.slug" :value="p.slug">{{ p.name }}</option>
      </select>
      <small v-if="errors?.package" class="quote-pricing__error">{{ errors.package }}</small>
    </label>
    <label class="quote-pricing__field">
      <span>Création ($ CAD)</span>
      <input v-model="oneShot" data-test="one-shot" type="text" inputmode="decimal" />
      <small v-if="errors?.totalOneShot" class="quote-pricing__error">{{ errors.totalOneShot }}</small>
    </label>
    <label class="quote-pricing__field">
      <span>Mensuel ($ CAD)</span>
      <input v-model="monthly" data-test="monthly" type="text" inputmode="decimal" />
      <small v-if="errors?.totalMonthly" class="quote-pricing__error">{{ errors.totalMonthly }}</small>
    </label>
  </div>
</template>

<style scoped lang="scss">
.quote-pricing {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);

  &__field {
    display: flex;
    flex-direction: column;
    gap: var(--space-1);
    font-size: var(--fs-sm);

    select,
    input {
      padding: var(--space-2) var(--space-3);
      border: 1px solid var(--color-border-strong);
      border-radius: var(--radius-sm);
      background: var(--color-bg);
      color: var(--color-text);

      &:focus {
        outline: none;
        border-color: var(--color-accent);
      }
    }
  }

  &__error {
    color: var(--color-danger);
  }
}
</style>
