<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { CheckCircle2, Clock, ArrowRight, PenLine, XCircle } from 'lucide-vue-next';
import UiButton from '@/components/atoms/UiButton.vue';
import { apiClient, call } from '@/api/client';
import type { QuoteSummary } from '@/types';
import { localePath } from '@/router';

const { t } = useI18n();
const route = useRoute();
const quote = ref<QuoteSummary | null>(null);
const loading = ref(true);

type Stage = 'pending' | 'accepted' | 'signed' | 'paid' | 'closed';

// This page is both the "request received" page and Stripe's success_url: right
// after paying, the webhook may not have landed yet and the quote is still `signed`.
const stage = computed<Stage>(() => {
  switch (quote.value?.status) {
    case 'deposit_paid':
    case 'active':
      return 'paid';
    case 'signed':
      return 'signed';
    case 'accepted':
      return 'accepted';
    case 'declined':
    case 'cancelled':
      return 'closed';
    default:
      return 'pending';
  }
});

const titleKey = computed(() => ({
  pending: 'confirm.titlePending',
  accepted: 'confirm.titleAccepted',
  signed: 'confirm.titleSigned',
  paid: 'confirm.titlePaid',
  closed: 'confirm.titleClosed',
})[stage.value]);

const nextKey = computed(() => ({
  pending: 'confirm.nextPending',
  accepted: 'confirm.nextAccepted',
  signed: 'confirm.nextSigned',
  paid: 'confirm.next',
  closed: 'confirm.nextClosed',
})[stage.value]);

onMounted(async () => {
  const res = await call<QuoteSummary>(() => apiClient.get(`/quotes/${route.params.id}`));
  loading.value = false;
  if (res.ok) quote.value = res.data;
});
</script>

<template>
  <div class="confirm container container--narrow section">
    <div v-if="loading" class="confirm__loading text-muted">{{ t('confirm.loading') }}</div>
    <div v-else-if="!quote" class="confirm__empty text-muted">{{ t('confirm.notFound') }}</div>
    <div v-else class="confirm__inner">
      <div class="confirm__icon">
        <CheckCircle2 v-if="stage === 'paid'" :size="40" />
        <PenLine v-else-if="stage === 'accepted'" :size="40" />
        <XCircle v-else-if="stage === 'closed'" :size="40" />
        <Clock v-else :size="40" />
      </div>

      <h1 class="heading-display">{{ t(titleKey) }}</h1>

      <p class="text-soft confirm__lead">
        <i18n-t keypath="confirm.leadRef" tag="span">
          <template #id><code>{{ quote.id }}</code></template>
        </i18n-t>
        <template v-if="stage !== 'closed'">
          <br />
          <i18n-t keypath="confirm.leadEmail" tag="span">
            <template #email><strong>{{ quote.maskedEmail }}</strong></template>
          </i18n-t>
        </template>
      </p>

      <p class="text-soft">{{ t(nextKey, { hours: 24 }) }}</p>

      <UiButton variant="ghost" :to="localePath('home')" size="lg">
        {{ t('confirm.back') }}
        <template #icon-right><ArrowRight :size="18" /></template>
      </UiButton>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.confirm {
  &__inner {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--space-4);
    text-align: center;
    padding-block: var(--space-7);
  }

  &__icon {
    color: var(--color-accent-text);
    margin-bottom: var(--space-3);
  }

  &__lead {
    font-size: var(--fs-md);

    code {
      font-family: var(--font-mono);
      background: var(--color-bg-soft);
      padding: 2px 6px;
      border-radius: var(--radius-xs);
    }
  }
}
</style>
