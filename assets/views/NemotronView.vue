<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Download, Github } from 'lucide-vue-next';
import UiButton from '@/components/atoms/UiButton.vue';
import UiCard from '@/components/molecules/UiCard.vue';

const { t } = useI18n();

const REPO = 'https://github.com/mriviere-company/nemotron-mcp';
const INSTALL = '/plugin install nemotron-mcp --marketplace mriviere-company/nemotron-mcp';
</script>

<template>
  <div class="nemotron container container--narrow">
    <section class="nemotron__intro">
      <span class="eyebrow">{{ t('nemotron.eyebrow') }}</span>
      <h1 class="heading-display">{{ t('nemotron.title') }}</h1>
      <p class="nemotron__lead text-soft">{{ t('nemotron.lead') }}</p>
      <UiButton variant="glow" size="lg" :href="REPO" target="_blank">
        <template #icon-left><Github :size="18" /></template>
        {{ t('nemotron.github') }}
      </UiButton>
    </section>

    <section class="nemotron__section">
      <h2>{{ t('nemotron.howTitle') }}</h2>
      <ol class="nemotron__steps">
        <li v-for="n in [1, 2, 3]" :key="n">
          <h3>{{ t(`nemotron.how${n}Title`) }}</h3>
          <p class="text-soft">{{ t(`nemotron.how${n}Text`) }}</p>
        </li>
      </ol>
    </section>

    <section class="nemotron__section">
      <h2>{{ t('nemotron.installTitle') }}</h2>
      <p class="text-soft">{{ t('nemotron.installKey') }}</p>
      <div class="nemotron__install">
        <UiCard>
          <h3>{{ t('nemotron.codeTitle') }}</h3>
          <p class="text-soft">{{ t('nemotron.codeText') }}</p>
          <code class="nemotron__command">{{ INSTALL }}</code>
        </UiCard>
        <UiCard>
          <h3>{{ t('nemotron.desktopTitle') }}</h3>
          <p class="text-soft">{{ t('nemotron.desktopText') }}</p>
          <UiButton variant="ghost" :href="`${REPO}/releases/latest`" target="_blank">
            <template #icon-left><Download :size="16" /></template>
            {{ t('nemotron.desktopButton') }}
          </UiButton>
        </UiCard>
      </div>
    </section>

    <section class="nemotron__section">
      <h2>{{ t('nemotron.dataTitle') }}</h2>
      <ul class="nemotron__data text-soft">
        <li v-for="n in [1, 2, 3]" :key="n">{{ t(`nemotron.data${n}`) }}</li>
      </ul>
      <p>
        <a class="nemotron__link" :href="`${REPO}/blob/main/PRIVACY.md`" target="_blank" rel="noopener noreferrer">
          {{ t('nemotron.privacyLink') }}
        </a>
      </p>
      <p class="nemotron__notice text-muted">{{ t('nemotron.notice') }}</p>
    </section>
  </div>
</template>

<style lang="scss" scoped>
.nemotron {
  h2 {
    font-size: var(--fs-xl);
  }

  h3 {
    font-size: var(--fs-md);
  }

  &__intro {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--space-4);
    padding-block: var(--space-8) var(--space-7);
  }

  &__lead {
    font-size: var(--fs-md);
    max-width: 60ch;
  }

  &__section {
    display: flex;
    flex-direction: column;
    gap: var(--space-4);
    padding-block: var(--space-7);
    border-top: 1px solid var(--color-border);
  }

  &__steps {
    display: grid;
    gap: var(--space-5);
    padding: 0;
    list-style: none;

    @media (min-width: 768px) {
      grid-template-columns: repeat(3, 1fr);
    }

    li {
      display: flex;
      flex-direction: column;
      gap: var(--space-2);
    }
  }

  &__install {
    display: grid;
    gap: var(--space-4);

    .ui-card {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: var(--space-3);
    }
  }

  &__command {
    width: 100%;
    padding: var(--space-3);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm);
    background: var(--color-bg-soft);
    font-family: var(--font-mono);
    font-size: var(--fs-sm);
    line-height: var(--lh-base);
    overflow-wrap: anywhere;
  }

  &__data {
    display: grid;
    gap: var(--space-3);
    padding-left: var(--space-5);
    list-style: disc;
    max-width: 68ch;
  }

  &__link {
    color: var(--color-accent-text);
    text-decoration: underline;
    text-underline-offset: 0.2em;

    &:hover {
      color: var(--color-accent-text-hover);
    }
  }

  &__notice {
    font-size: var(--fs-sm);
    max-width: 68ch;
  }
}
</style>
