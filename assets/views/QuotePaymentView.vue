<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, type Component } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ArrowRight, CheckCircle2, Download, Hourglass, Link2Off, Lock, TriangleAlert, XCircle } from 'lucide-vue-next';
import UiButton from '@/components/atoms/UiButton.vue';
import UiField from '@/components/atoms/UiField.vue';
import UiSignaturePad from '@/components/atoms/UiSignaturePad.vue';
import UiCard from '@/components/molecules/UiCard.vue';
import { fetchPayment, paymentErrorKey, signQuote, startCheckout } from '@/api/quotePayment';
import { formatMoney } from '@/i18n';
import { localePath } from '@/router';
import type { QuotePaymentView } from '@/types';

type FailureState = 'invalid' | 'expired' | 'processing' | 'error';
type State = 'loading' | FailureState | 'paid' | 'declined' | 'sign' | 'pay';

// Mirrors the server rule (QuoteSignatureService::NAME_MIN).
const SIGNER_NAME_MIN = 2;

const { t, d } = useI18n();
const route = useRoute();

const id = String(route.params.id ?? '');
const token = typeof route.query.t === 'string' ? route.query.t : '';

const quote = ref<QuotePaymentView | null>(null);
const loading = ref(true);
const failure = ref<FailureState | null>(null);

const accepted = ref(false);
const signerName = ref('');
const signature = ref('');
const signing = ref(false);
const paying = ref(false);
/** i18n key of the last sign/pay error. */
const actionError = ref<string | null>(null);

const state = computed<State>(() => {
  if (loading.value) return 'loading';
  if (failure.value) return failure.value;
  const q = quote.value;
  if (!q) return 'error';
  switch (q.status) {
    case 'deposit_paid':
    case 'active':
      return 'paid';
    case 'declined':
    case 'cancelled':
      return 'declined';
    case 'accepted':
      return q.expired ? 'expired' : 'sign';
    case 'signed':
      return q.expired ? 'expired' : 'pay';
    default:
      return 'invalid'; // `pending`: no payment link has been issued yet.
  }
});

interface Notice {
  icon: Component;
  title: string;
  lead: string;
}

const notices: Partial<Record<State, Notice>> = {
  invalid: { icon: Link2Off, title: 'payment.states.invalidTitle', lead: 'payment.states.invalidLead' },
  expired: { icon: Hourglass, title: 'payment.states.expiredTitle', lead: 'payment.states.expiredLead' },
  // Terminal on purpose: no pay button, so the client cannot open a second Checkout session.
  processing: { icon: Hourglass, title: 'payment.states.processingTitle', lead: 'payment.errors.paymentProcessing' },
  paid: { icon: CheckCircle2, title: 'payment.states.paidTitle', lead: 'payment.states.paidLead' },
  declined: { icon: XCircle, title: 'payment.states.declinedTitle', lead: 'payment.states.declinedLead' },
  error: { icon: TriangleAlert, title: 'payment.states.errorTitle', lead: 'payment.errors.generic' },
};

const notice = computed(() => notices[state.value] ?? null);

const canSign = computed(() =>
  accepted.value && signerName.value.trim().length >= SIGNER_NAME_MIN && signature.value !== '',
);

const balance = computed(() => (quote.value ? quote.value.totalOneShot - quote.value.deposit : 0));
const pdfUrl = computed(() => `/api/quotes/${id}/signed-pdf?t=${encodeURIComponent(token)}`);

function failureFor(error: string | undefined, status: number | undefined): FailureState | null {
  const key = paymentErrorKey(error, status);
  if (key === 'payment.errors.linkInvalid') return 'invalid';
  if (key === 'payment.errors.linkExpired') return 'expired';
  if (key === 'payment.errors.paymentProcessing') return 'processing';
  return null;
}

async function load(): Promise<void> {
  if (!token) {
    failure.value = 'invalid';
    loading.value = false;
    return;
  }
  const res = await fetchPayment(id, token);
  loading.value = false;
  if (!res.ok) {
    failure.value = failureFor(res.error, res.status) ?? 'error';
    return;
  }
  failure.value = null;
  quote.value = res.data;
  if (!signerName.value) signerName.value = res.data.clientName;
}

async function onActionFailure(error: string, status: number | undefined): Promise<void> {
  const terminal = failureFor(error, status);
  if (terminal) {
    failure.value = terminal;
    return;
  }
  actionError.value = paymentErrorKey(error, status);
  // 409: the quote changed meanwhile (other tab, new version) — show its current state.
  if (status === 409) await load();
}

async function sign(): Promise<void> {
  if (!canSign.value || signing.value) return;
  signing.value = true;
  actionError.value = null;
  const res = await signQuote(id, token, {
    signerName: signerName.value.trim(),
    accepted: accepted.value,
    signature: signature.value,
  });
  signing.value = false;
  if (res.ok) {
    quote.value = res.data;
    return;
  }
  await onActionFailure(res.error, res.status);
}

async function pay(): Promise<void> {
  if (paying.value) return;
  paying.value = true;
  actionError.value = null;
  const res = await startCheckout(id, token);
  if (res.ok) {
    // The spinner stays on until Stripe Checkout has loaded.
    window.location.href = res.data.checkoutUrl;
    return;
  }
  paying.value = false;
  await onActionFailure(res.error, res.status);
}

// Back from Stripe through the browser history: the page comes out of the bfcache
// with the spinner still on.
function onPageShow(e: PageTransitionEvent): void {
  if (e.persisted) paying.value = false;
}

onMounted(() => {
  window.addEventListener('pageshow', onPageShow);
  void load();
});

onBeforeUnmount(() => {
  window.removeEventListener('pageshow', onPageShow);
});
</script>

<template>
  <div class="payment container container--narrow">
    <p v-if="state === 'loading'" class="payment__loading text-muted" role="status">{{ t('payment.loading') }}</p>

    <section v-else-if="notice" class="payment__notice">
      <component :is="notice.icon" :size="40" class="payment__notice-icon" aria-hidden="true" />
      <h1 class="heading-section">{{ t(notice.title) }}</h1>
      <p class="text-soft payment__notice-lead">{{ t(notice.lead) }}</p>
      <UiButton v-if="state === 'paid' || state === 'processing'" variant="primary" :to="localePath('quote-confirmation', id)">
        {{ t(state === 'paid' ? 'payment.states.paidCta' : 'payment.states.processingCta') }}
        <template #icon-right><ArrowRight :size="16" /></template>
      </UiButton>
      <UiButton v-else variant="primary" :to="localePath('contact')">
        {{ t('payment.contact') }}
        <template #icon-right><ArrowRight :size="16" /></template>
      </UiButton>
    </section>

    <template v-else-if="quote">
      <header class="payment__head">
        <span class="eyebrow">{{ t('payment.eyebrow') }}</span>
        <h1 class="heading-display payment__title">{{ t('payment.title') }}</h1>
        <p class="text-soft payment__lead">
          {{ t(state === 'sign' ? 'payment.leadSign' : 'payment.leadPay', { name: quote.clientName }) }}
        </p>
        <p class="payment__ref text-muted">{{ t('payment.reference', { id: quote.id }) }}</p>
      </header>

      <UiCard padding="md" class="payment__summary">
        <dl class="payment__lines">
          <div class="payment__line">
            <dt>{{ t('payment.package') }}</dt>
            <dd>{{ t('payment.packageDetail', { name: quote.package.name, pages: quote.package.maxPages }) }}</dd>
          </div>
          <div class="payment__line">
            <dt>{{ t('payment.oneShot') }}</dt>
            <dd>{{ formatMoney(quote.totalOneShot) }}</dd>
          </div>
          <div class="payment__line">
            <dt>{{ t('payment.monthly') }}</dt>
            <dd>{{ t('payment.perMonth', { amount: formatMoney(quote.totalMonthly) }) }}</dd>
          </div>
          <div class="payment__line">
            <dt>{{ t('payment.commitment') }}</dt>
            <dd>{{ t('payment.commitmentValue') }}</dd>
          </div>
        </dl>

        <dl class="payment__lines payment__lines--due">
          <div class="payment__line">
            <dt>{{ t('payment.deposit') }}</dt>
            <dd>{{ formatMoney(quote.deposit) }}</dd>
          </div>
          <div class="payment__line">
            <dt>{{ t('payment.firstMonth') }}</dt>
            <dd>{{ formatMoney(quote.totalMonthly) }}</dd>
          </div>
          <div class="payment__line payment__line--total">
            <dt>{{ t('payment.dueNow') }}</dt>
            <dd>{{ formatMoney(quote.dueNow) }}</dd>
          </div>
          <div class="payment__line payment__line--muted">
            <dt>{{ t('payment.balance') }}</dt>
            <dd>{{ formatMoney(balance) }}</dd>
          </div>
        </dl>

        <p class="payment__small text-muted">{{ t('payment.taxNotice') }}</p>
      </UiCard>

      <blockquote v-if="quote.adminMessage" class="payment__message">
        <p class="payment__message-label">{{ t('payment.adminMessage') }}</p>
        <p class="payment__message-body">{{ quote.adminMessage }}</p>
      </blockquote>

      <p v-if="quote.expiresAt" class="payment__small text-muted">
        {{ t('payment.expiresOn', { date: d(new Date(quote.expiresAt), 'day') }) }}
      </p>

      <section v-if="state === 'sign'" class="payment__block" aria-labelledby="payment-sign-title">
        <h2 id="payment-sign-title" class="payment__block-title">{{ t('payment.signTitle') }}</h2>

        <label class="payment__consent">
          <input v-model="accepted" type="checkbox" class="payment__checkbox" />
          <i18n-t keypath="payment.checkbox" tag="span">
            <template #terms>
              <a :href="localePath('terms')" target="_blank" rel="noopener">{{ t('payment.termsLink') }}</a>
            </template>
          </i18n-t>
        </label>

        <UiField v-model="signerName" :label="t('payment.signerName')" required autocomplete="name" />

        <div class="payment__pad">
          <UiSignaturePad v-model="signature" :label="t('payment.signatureLabel')" :clear-label="t('payment.clear')" />
          <p class="payment__small text-muted">{{ t('payment.signatureHint') }}</p>
        </div>

        <p v-if="actionError" class="payment__error" role="alert">{{ t(actionError) }}</p>

        <div class="payment__actions">
          <UiButton variant="glow" size="lg" :disabled="!canSign" :loading="signing" @click="sign">
            {{ t('payment.sign') }}
          </UiButton>
          <p v-if="!canSign" class="payment__small text-muted">{{ t('payment.signHint') }}</p>
        </div>
      </section>

      <section v-else class="payment__block">
        <p v-if="quote.signature" class="payment__signed">
          <CheckCircle2 :size="18" aria-hidden="true" />
          <span>
            {{ t('payment.signedOn', { name: quote.signature.signerName, date: d(new Date(quote.signature.signedAt), 'signature') }) }}
          </span>
        </p>

        <UiButton variant="outline" :href="pdfUrl">
          <template #icon-left><Download :size="16" /></template>
          {{ t('payment.downloadPdf') }}
        </UiButton>

        <p v-if="actionError" class="payment__error" role="alert">{{ t(actionError) }}</p>

        <div class="payment__actions">
          <UiButton variant="glow" size="lg" :loading="paying" @click="pay">
            {{ t('payment.pay') }}
            <template #icon-right><ArrowRight :size="18" /></template>
          </UiButton>
          <p class="payment__small payment__secure text-muted">
            <Lock :size="14" aria-hidden="true" />
            <span>{{ t('payment.payNotice', { amount: formatMoney(quote.dueNow), monthly: formatMoney(quote.totalMonthly) }) }}</span>
          </p>
        </div>
      </section>
    </template>
  </div>
</template>

<style lang="scss" scoped>
.payment {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  padding-block: var(--space-7) var(--space-9);

  &__loading {
    padding-block: var(--space-8);
    text-align: center;
  }

  &__notice {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--space-4);
    padding-block: var(--space-7);
    text-align: center;
  }

  &__notice-icon {
    color: var(--color-accent-text);
  }

  &__notice-lead {
    max-width: 48ch;
  }

  &__head {
    display: flex;
    flex-direction: column;
    gap: var(--space-3);
  }

  &__title {
    margin-block: var(--space-1);
  }

  &__lead {
    font-size: var(--fs-md);
  }

  &__ref {
    font-family: var(--font-mono);
    font-size: var(--fs-xs);
    overflow-wrap: anywhere;
  }

  &__lines {
    display: flex;
    flex-direction: column;
    gap: var(--space-3);

    &--due {
      margin-top: var(--space-4);
      padding-top: var(--space-4);
      border-top: 1px solid var(--color-border);
    }
  }

  &__line {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--space-1) var(--space-4);

    dt {
      color: var(--color-text-soft);
    }

    dd {
      font-weight: 600;
      text-align: right;
    }

    &--total {
      padding: var(--space-3) var(--space-4);
      border-radius: var(--radius-sm);
      background: var(--color-accent-soft);

      dt {
        color: var(--color-text);
        font-weight: 600;
      }

      dd {
        font-family: var(--font-display);
        font-size: var(--fs-lg);
        color: var(--color-accent-text);
      }
    }

    &--muted {
      font-size: var(--fs-sm);

      dt,
      dd {
        color: var(--color-text-muted);
        font-weight: 400;
      }
    }
  }

  &__small {
    font-size: var(--fs-sm);
  }

  &__summary &__small {
    margin-top: var(--space-4);
  }

  &__message {
    padding: var(--space-4) var(--space-5);
    border-left: 3px solid var(--color-accent);
    border-radius: var(--radius-xs);
    background: var(--color-bg-soft);
  }

  &__message-label {
    margin-bottom: var(--space-2);
    font-family: var(--font-mono);
    font-size: var(--fs-xs);
    letter-spacing: 0.02em;
    color: var(--color-text-muted);
  }

  &__message-body {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }

  &__block {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: var(--space-5);
    margin-top: var(--space-4);
    padding-top: var(--space-6);
    border-top: 1px solid var(--color-border);

    > .ui-button {
      align-self: flex-start;
    }
  }

  &__block-title {
    font-size: var(--fs-xl);
  }

  &__consent {
    display: flex;
    align-items: flex-start;
    gap: var(--space-3);
    cursor: pointer;

    a {
      color: var(--color-accent-text);
      text-decoration: underline;
      text-underline-offset: 2px;

      &:hover {
        color: var(--color-accent-text-hover);
      }
    }
  }

  &__checkbox {
    flex-shrink: 0;
    width: 1.25rem;
    height: 1.25rem;
    margin-top: 0.15em;
    accent-color: var(--color-accent);
    cursor: pointer;
  }

  &__pad {
    display: flex;
    flex-direction: column;
    gap: var(--space-2);
  }

  &__error {
    color: var(--color-danger);
    font-size: var(--fs-sm);
  }

  &__actions {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--space-3);
  }

  &__signed {
    display: flex;
    align-items: flex-start;
    gap: var(--space-2);
    color: var(--color-success);

    svg {
      flex-shrink: 0;
      margin-top: 0.2em;
    }

    span {
      color: var(--color-text);
    }
  }

  &__secure {
    display: flex;
    align-items: flex-start;
    gap: var(--space-2);

    svg {
      flex-shrink: 0;
      margin-top: 0.25em;
    }
  }
}
</style>
