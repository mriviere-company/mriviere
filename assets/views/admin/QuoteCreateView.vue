<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import type { AxiosError } from 'axios';
import UiButton from '@/components/atoms/UiButton.vue';
import UiField from '@/components/atoms/UiField.vue';
import { apiClient } from '@/api/client';
import { usePackagesStore } from '@/stores/packages';
import { centsToDollarsInput, dollarsToCents } from '@/utils/money';
import { parsePrefill, takePendingPrefill } from '@/utils/quotePrefill';
import type { PackageSlug } from '@/types';

/** Phone quote: created already validated, emailed with the sign-and-pay link (spec §6.1–6.2). */
const router = useRouter();
const packages = usePackagesStore();

const company = ref('');
const name = ref('');
const email = ref('');
const phone = ref('');
const locale = ref<'fr' | 'en'>('fr');
const pkg = ref<PackageSlug>('standard');
const oneShot = ref('');
const monthly = ref('');
const description = ref('');
const message = ref('');

const fieldErrors = ref<Record<string, string>>({});
const error = ref('');
const submitting = ref(false);

function onPackageChange(): void {
  const std = packages.bySlug(pkg.value);
  if (!std) return;
  oneShot.value = centsToDollarsInput(std.oneShotPrice);
  monthly.value = centsToDollarsInput(std.monthlyPrice);
}

function sessionStore(): Storage | null {
  try {
    return window.sessionStorage;
  } catch {
    return null;
  }
}

onMounted(async () => {
  const storage = sessionStore();
  const hash = storage ? takePendingPrefill(window.location, storage) : window.location.hash;
  // The contact details must not stay in the address bar nor in the history entry.
  if (window.location.hash) window.history.replaceState(null, '', window.location.pathname + window.location.search);
  const prefill = parsePrefill(hash);
  company.value = prefill.company ?? '';
  name.value = prefill.name ?? '';
  email.value = prefill.email ?? '';
  phone.value = prefill.phone ?? '';
  locale.value = prefill.locale ?? 'fr';

  await packages.ensureLoaded();
  onPackageChange();
});

async function submit(): Promise<void> {
  error.value = '';
  fieldErrors.value = {};
  const totalOneShot = dollarsToCents(oneShot.value);
  const totalMonthly = dollarsToCents(monthly.value);
  if (totalOneShot === null || totalMonthly === null) {
    error.value = 'Les montants doivent être des nombres strictement positifs.';
    return;
  }
  submitting.value = true;
  try {
    const { data } = await apiClient.post<{ id: string; mailSent: boolean }>('/admin/quotes', {
      package: pkg.value,
      clientCompany: company.value.trim(),
      clientName: name.value.trim(),
      clientEmail: email.value.trim(),
      clientPhone: phone.value.trim(),
      locale: locale.value,
      projectDescription: description.value.trim(),
      totalOneShot,
      totalMonthly,
      message: message.value.trim() || null,
    });
    await router.push(data.mailSent
      ? { name: 'admin-quote', params: { id: data.id } }
      : { name: 'admin-quote', params: { id: data.id }, query: { courriel: 'echec' } });
  } catch (e) {
    const ax = e as AxiosError<{ error?: string; fields?: Record<string, string> }>;
    error.value = ax.response?.data?.error ?? 'Le serveur ne répond pas. Réessaie dans un instant.';
    fieldErrors.value = ax.response?.data?.fields ?? {};
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="quote-create">
    <header>
      <h1 class="heading-section">Nouveau devis</h1>
      <p class="text-muted">Devis par téléphone : il est validé et part au client dès l'envoi, avec le lien pour le signer et le payer.</p>
    </header>

    <form class="quote-create__form" @submit.prevent="submit">
      <UiField v-model="company" data-test="company" label="Entreprise" required :error="fieldErrors.clientCompany" />
      <UiField v-model="name" data-test="name" label="Nom du contact" required :error="fieldErrors.clientName" />
      <UiField v-model="email" data-test="email" type="email" label="Courriel" required :error="fieldErrors.clientEmail" />
      <UiField v-model="phone" data-test="phone" type="tel" label="Téléphone" required :error="fieldErrors.clientPhone" />

      <label class="quote-create__select">
        <span>Langue du devis</span>
        <select v-model="locale" data-test="locale">
          <option value="fr">Français</option>
          <option value="en">English</option>
        </select>
      </label>
      <label class="quote-create__select">
        <span>Forfait</span>
        <select v-model="pkg" data-test="package" @change="onPackageChange">
          <option v-for="p in packages.items" :key="p.slug" :value="p.slug">{{ p.name }}</option>
        </select>
        <small v-if="fieldErrors.package" class="quote-create__error">{{ fieldErrors.package }}</small>
      </label>
      <label class="quote-create__select">
        <span>Création ($ CAD)</span>
        <input v-model="oneShot" data-test="one-shot" type="text" inputmode="decimal" />
        <small v-if="fieldErrors.totalOneShot" class="quote-create__error">{{ fieldErrors.totalOneShot }}</small>
      </label>
      <label class="quote-create__select">
        <span>Mensuel ($ CAD)</span>
        <input v-model="monthly" data-test="monthly" type="text" inputmode="decimal" />
        <small v-if="fieldErrors.totalMonthly" class="quote-create__error">{{ fieldErrors.totalMonthly }}</small>
      </label>

      <UiField
        v-model="description"
        data-test="description"
        type="textarea"
        label="Description du projet"
        hint="Visible par le client sur sa page « Votre devis »."
        required
        :rows="4"
        :error="fieldErrors.projectDescription"
      />
      <UiField v-model="message" data-test="message" type="textarea" label="Message au client (facultatif)" :rows="3" :error="fieldErrors.message" />

      <p v-if="error" class="quote-create__error" role="alert">{{ error }}</p>
      <div class="quote-create__actions">
        <UiButton type="submit" data-test="send" :loading="submitting" :disabled="submitting">Envoyer le devis</UiButton>
        <UiButton variant="ghost" to="/admin/quotes">Annuler</UiButton>
      </div>
    </form>
  </div>
</template>

<style scoped lang="scss">
.quote-create {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  max-width: var(--container-narrow);

  &__form {
    display: flex;
    flex-direction: column;
    gap: var(--space-3);
  }

  &__select {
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

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-3);
  }
}
</style>
