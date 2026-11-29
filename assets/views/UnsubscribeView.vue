<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import UiButton from '@/components/atoms/UiButton.vue';
import UiCard from '@/components/molecules/UiCard.vue';
import { confirmUnsubscribe, fetchUnsubscribe } from '@/api/unsubscribe';
import type { ApiResult } from '@/api/client';
import type { UnsubscribeState } from '@/types';

type State = 'loading' | 'form' | 'done' | 'invalid' | 'error';

const { t } = useI18n();
const route = useRoute();
const id = String(route.params.id ?? '');
const signature = String(route.params.signature ?? '');

const state = ref<State>('loading');
const maskedEmail = ref('');
const submitting = ref(false);

function apply(res: ApiResult<UnsubscribeState>): void {
  if (res.ok) {
    maskedEmail.value = res.data.maskedEmail;
    state.value = res.data.unsubscribed ? 'done' : 'form';
  } else {
    state.value = res.status === 404 ? 'invalid' : 'error';
  }
}

// Opening the page only reads: the opt-out happens on « Confirmer » (mail scanners open links on their own).
async function load(): Promise<void> {
  state.value = 'loading';
  apply(await fetchUnsubscribe(id, signature));
}

onMounted(load);

async function confirm(): Promise<void> {
  submitting.value = true;
  apply(await confirmUnsubscribe(id, signature));
  submitting.value = false;
}
</script>

<template>
  <div class="unsubscribe container container--narrow">
    <h1 class="heading-section unsubscribe__title">{{ t('unsubscribe.title') }}</h1>

    <p v-if="state === 'loading'" class="text-muted" role="status">{{ t('unsubscribe.loading') }}</p>

    <UiCard v-else-if="state === 'form'" padding="md" class="unsubscribe__card">
      <p class="unsubscribe__lead">{{ t('unsubscribe.lead', { email: maskedEmail }) }}</p>
      <UiButton variant="primary" :loading="submitting" :disabled="submitting" @click="confirm">
        {{ t('unsubscribe.confirm') }}
      </UiButton>
    </UiCard>

    <p v-else-if="state === 'done'" class="unsubscribe__message" role="status">{{ t('unsubscribe.done') }}</p>
    <p v-else-if="state === 'invalid'" class="unsubscribe__message">{{ t('unsubscribe.invalid') }}</p>
    <div v-else class="unsubscribe__card">
      <p class="unsubscribe__message" role="alert">{{ t('unsubscribe.error') }}</p>
      <!-- Re-reads rather than re-posts: a « Confirmer » whose answer got lost shows as done. -->
      <UiButton variant="outline" @click="load">{{ t('unsubscribe.retry') }}</UiButton>
    </div>
  </div>
</template>

<style scoped lang="scss">
.unsubscribe {
  padding-block: var(--space-8);
}

.unsubscribe__title {
  margin-bottom: var(--space-4);
}

.unsubscribe__card {
  display: grid;
  gap: var(--space-3);
  justify-items: start;
}

.unsubscribe__lead,
.unsubscribe__message {
  color: var(--color-text);
}
</style>
