<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import UiCard from '@/components/molecules/UiCard.vue';
import UiTag from '@/components/atoms/UiTag.vue';
import UiButton from '@/components/atoms/UiButton.vue';
import UiField from '@/components/atoms/UiField.vue';
import { apiClient, call } from '@/api/client';
import { formatMoney } from '@/i18n';
import { usePackagesStore } from '@/stores/packages';
import { centsToDollarsInput, dollarsToCents } from '@/utils/money';
import type { PackageSlug, QuoteOrigin, QuoteStatus } from '@/types';

interface QuoteSignature {
  id: number;
  signerName: string;
  signedAt: string;
  ip: string | null;
  invalidatedAt: string | null;
  current: boolean;
  hasPdf: boolean;
}

interface QuoteDetail {
  id: string;
  package: PackageSlug;
  clientName: string;
  clientCompany?: string;
  clientEmail: string;
  clientPhone: string;
  clientAddress?: string;
  projectDescription: string;
  totalOneShot: number;
  totalMonthly: number;
  status: QuoteStatus;
  createdAt: string;
  stripeCheckoutSessionId?: string;
  stripeSubscriptionId?: string;
  adminMessage: string | null;
  acceptedAt: string | null;
  paymentLinkExpiresAt: string | null;
  paymentLinkExpired: boolean;
  origin?: QuoteOrigin;
  clientUnsubscribedAt?: string | null;
  signatures: QuoteSignature[];
}

/** `POST …/accept` also says whether the email carrying the payment link went out. */
interface AcceptResponse extends QuoteDetail {
  mailSent: boolean;
}

const STATUS_LABELS: Record<QuoteStatus, string> = {
  pending: 'À examiner',
  accepted: 'Accepté — attente signature',
  signed: 'Signé — attente paiement',
  deposit_paid: 'Acompte payé',
  active: 'Actif',
  declined: 'Refusé',
  cancelled: 'Annulé',
};

const route = useRoute();
const router = useRouter();
const packages = usePackagesStore();
const detail = ref<QuoteDetail | null>(null);
const loading = ref(true);

const formPackage = ref<PackageSlug>('standard');
const formOneShot = ref('');
const formMonthly = ref('');
const formMessage = ref('');
/** Refusal text: its own field, so a refusal never re-sends the acceptance message. */
const formDeclineMessage = ref('');
const submitting = ref(false);
const error = ref('');
/**
 * The last acceptance email failed: the client has no link until the quote is re-validated.
 * The creation page sends `?courriel=echec` when the new phone quote's email did not go out;
 * it leaves the address at once, so reloading the page later does not show a stale notice.
 */
const mailFailed = ref(route.query?.courriel === 'echec');
if (mailFailed.value) {
  const { courriel: _notice, ...query } = route.query;
  void router.replace({ query });
}

const reviewable = computed(() => !!detail.value && ['pending', 'accepted', 'signed'].includes(detail.value.status));
const showExpiry = computed(() => !!detail.value && ['accepted', 'signed'].includes(detail.value.status));

function fillForm(d: QuoteDetail) {
  formPackage.value = d.package;
  formOneShot.value = centsToDollarsInput(d.totalOneShot);
  formMonthly.value = centsToDollarsInput(d.totalMonthly);
  formMessage.value = d.adminMessage ?? '';
  formDeclineMessage.value = '';
}

onMounted(async () => {
  const [res] = await Promise.all([
    call<QuoteDetail>(() => apiClient.get(`/admin/quotes/${route.params.id}`)),
    packages.ensureLoaded(),
  ]);
  loading.value = false;
  if (res.ok) {
    detail.value = res.data;
    fillForm(res.data);
  }
});

function onPackageChange() {
  const std = packages.bySlug(formPackage.value);
  if (!std) return;
  formOneShot.value = centsToDollarsInput(std.oneShotPrice);
  formMonthly.value = centsToDollarsInput(std.monthlyPrice);
}

async function submit<T extends QuoteDetail>(path: 'accept' | 'decline', body: Record<string, unknown>): Promise<T | null> {
  submitting.value = true;
  error.value = '';
  mailFailed.value = false;
  const res = await call<T>(() => apiClient.post(`/admin/quotes/${route.params.id}/${path}`, body));
  submitting.value = false;
  if (!res.ok) {
    error.value = res.error;
    return null;
  }
  detail.value = res.data;
  fillForm(res.data);
  return res.data;
}

async function accept() {
  const totalOneShot = dollarsToCents(formOneShot.value);
  const totalMonthly = dollarsToCents(formMonthly.value);
  if (totalOneShot === null || totalMonthly === null) {
    error.value = 'Les montants doivent être des nombres strictement positifs.';
    return;
  }
  const res = await submit<AcceptResponse>('accept', {
    package: formPackage.value,
    totalOneShot,
    totalMonthly,
    message: formMessage.value.trim() || null,
  });
  mailFailed.value = res?.mailSent === false;
}

async function decline() {
  const question = detail.value?.origin === 'phone'
    ? 'Clore ce devis par téléphone ? Aucun courriel ne sera envoyé au client.'
    : 'Refuser ce devis ? Le client sera averti par courriel (sauf s\'il s\'est désabonné).';
  if (!window.confirm(question)) return;
  await submit('decline', { message: formDeclineMessage.value.trim() || null });
}

function fmt(cents: number) {
  return formatMoney(cents, 'fr');
}

function fmtDate(iso: string) {
  return new Date(iso).toLocaleString('fr-CA', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/Toronto' });
}
</script>

<template>
  <div class="quote-admin-detail">
    <div v-if="loading" class="text-muted">Chargement…</div>
    <template v-else-if="detail">
      <header>
        <h1 class="heading-section">Devis {{ detail.id.slice(0, 8) }}</h1>
        <UiTag>{{ STATUS_LABELS[detail.status] }}</UiTag>
        <UiTag v-if="detail.origin === 'phone'">téléphone</UiTag>
        <UiTag v-if="detail.clientUnsubscribedAt" variant="danger">désabonné le {{ fmtDate(detail.clientUnsubscribedAt) }}</UiTag>
      </header>

      <UiCard padding="md">
        <h2>Client</h2>
        <p>
          <strong>{{ detail.clientName }}</strong>
          <span v-if="detail.clientCompany"> — {{ detail.clientCompany }}</span><br />
          {{ detail.clientEmail }} · {{ detail.clientPhone }}<br />
          <span v-if="detail.clientAddress" class="text-muted">{{ detail.clientAddress }}</span>
        </p>
      </UiCard>

      <UiCard padding="md">
        <h2>Forfait & montants</h2>
        <p>
          <strong>{{ detail.package }}</strong><br />
          {{ fmt(detail.totalOneShot) }} création — {{ fmt(detail.totalMonthly) }}/mois
        </p>
        <template v-if="showExpiry">
          <p v-if="detail.acceptedAt" class="text-muted">Accepté le {{ fmtDate(detail.acceptedAt) }}</p>
          <p v-if="detail.paymentLinkExpiresAt" class="text-muted">
            Lien valide jusqu'au {{ fmtDate(detail.paymentLinkExpiresAt) }}
            <UiTag v-if="detail.paymentLinkExpired" variant="danger">lien expiré</UiTag>
          </p>
        </template>
        <p v-if="detail.adminMessage" class="text-muted">Message envoyé : {{ detail.adminMessage }}</p>
      </UiCard>

      <UiCard padding="md">
        <h2>Brief projet</h2>
        <pre class="quote-admin-detail__brief">{{ detail.projectDescription }}</pre>
      </UiCard>

      <UiCard v-if="reviewable" padding="md">
        <h2>{{ detail.status === 'pending' ? 'Examiner la demande' : 'Re-valider le devis' }}</h2>
        <p v-if="mailFailed" class="quote-admin-detail__error" role="alert" data-test="mail-failed">
          Courriel non envoyé — re-valider pour renvoyer un lien
        </p>
        <p v-if="detail.status === 'signed'" class="quote-admin-detail__warn" role="alert">
          Attention : ce devis est signé. Le re-valider annule la signature et impose une nouvelle signature.
        </p>
        <form class="quote-admin-detail__form" @submit.prevent="accept">
          <label class="quote-admin-detail__select">
            <span>Forfait</span>
            <select v-model="formPackage" data-test="package" @change="onPackageChange">
              <option value="starter">Starter</option>
              <option value="standard">Standard</option>
              <option value="premium">Premium</option>
            </select>
          </label>
          <label class="quote-admin-detail__select">
            <span>Création ($ CAD)</span>
            <input v-model="formOneShot" data-test="one-shot" type="text" inputmode="decimal" />
          </label>
          <label class="quote-admin-detail__select">
            <span>Mensuel ($ CAD)</span>
            <input v-model="formMonthly" data-test="monthly" type="text" inputmode="decimal" />
          </label>
          <UiField v-model="formMessage" type="textarea" label="Message d'acceptation au client (facultatif)" :rows="4" />
          <div class="quote-admin-detail__actions">
            <UiButton type="submit" data-test="accept" :loading="submitting" :disabled="submitting">
              {{ detail.status === 'pending' ? 'Accepter' : 'Re-valider' }}
            </UiButton>
          </div>
        </form>
        <div class="quote-admin-detail__decline">
          <UiField
            v-model="formDeclineMessage"
            data-test="decline-message"
            type="textarea"
            label="Message de refus au client (facultatif)"
            :rows="3"
          />
          <div class="quote-admin-detail__actions">
            <UiButton variant="outline" data-test="decline" :disabled="submitting" @click="decline">Refuser</UiButton>
          </div>
        </div>
        <p v-if="error" class="quote-admin-detail__error" role="alert">{{ error }}</p>
      </UiCard>

      <UiCard v-if="detail.signatures.length > 0" padding="md">
        <h2>Signatures</h2>
        <ul class="quote-admin-detail__sigs">
          <li v-for="s in detail.signatures" :key="s.id">
            <strong>{{ s.signerName }}</strong>
            <span class="text-muted"> — {{ fmtDate(s.signedAt) }} · IP {{ s.ip ?? '—' }}</span>
            <UiTag v-if="s.current" variant="success">en vigueur</UiTag>
            <UiTag v-else-if="s.invalidatedAt" variant="warn">annulée le {{ fmtDate(s.invalidatedAt) }}</UiTag>
            <a v-if="s.hasPdf" :href="`/api/admin/quotes/${detail.id}/signatures/${s.id}/pdf`">Télécharger le PDF signé</a>
          </li>
        </ul>
      </UiCard>

      <UiCard v-if="detail.stripeCheckoutSessionId || detail.stripeSubscriptionId" padding="md">
        <h2>Stripe</h2>
        <p v-if="detail.stripeCheckoutSessionId">
          Checkout&nbsp;: <code>{{ detail.stripeCheckoutSessionId }}</code>
        </p>
        <p v-if="detail.stripeSubscriptionId">
          Subscription&nbsp;: <code>{{ detail.stripeSubscriptionId }}</code>
        </p>
      </UiCard>
    </template>
    <p v-else class="text-muted">Devis introuvable.</p>
  </div>
</template>

<style lang="scss" scoped>
.quote-admin-detail {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);

  header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-3);
  }

  h2 {
    font-size: var(--fs-sm);
    font-family: var(--font-mono);
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: var(--color-text-muted);
    margin-bottom: var(--space-2);
  }

  &__brief {
    white-space: pre-wrap;
    font-family: var(--font-body);
    font-size: var(--fs-base);
    color: var(--color-text-soft);
  }

  &__warn {
    color: var(--color-warn);
    margin-bottom: var(--space-3);
  }

  &__error {
    color: var(--color-danger);
  }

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

  &__actions {
    display: flex;
    gap: var(--space-3);
    flex-wrap: wrap;
  }

  &__decline {
    display: flex;
    flex-direction: column;
    gap: var(--space-3);
    margin-top: var(--space-4);
    padding-top: var(--space-4);
    border-top: 1px solid var(--color-border);
  }

  &__sigs {
    list-style: none;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: var(--space-3);

    a {
      display: block;
      color: var(--color-accent);
    }
  }

  code {
    font-family: var(--font-mono);
    background: var(--color-bg-soft);
    padding: 2px 6px;
    border-radius: var(--radius-xs);
    font-size: var(--fs-xs);
  }
}
</style>
