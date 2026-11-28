<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import cgvFr from '@legal/cgv.fr.json';
import cgvEn from '@legal/cgv.en.json';

const { t, locale } = useI18n();
const cgv = computed(() => (locale.value === 'en' ? cgvEn : cgvFr));
</script>

<template>
  <article class="terms container container--narrow section">
    <span class="eyebrow">{{ t('terms.eyebrow') }}</span>
    <h1 class="heading-display terms__title">
      {{ t('terms.title1') }}<br /><span class="text-accent">{{ t('terms.title2') }}</span>
    </h1>
    <p class="text-soft terms__intro">{{ cgv.intro }}</p>

    <section v-for="section in cgv.sections" :key="section.title">
      <h2>{{ section.title }}</h2>
      <p>{{ section.body }}</p>
    </section>
  </article>
</template>

<style lang="scss" scoped>
.terms {
  &__title {
    margin-block: var(--space-3) var(--space-4);
  }

  &__intro {
    margin-bottom: var(--space-7);
    font-size: var(--fs-md);
  }

  section {
    margin-bottom: var(--space-6);

    h2 {
      font-size: var(--fs-lg);
      margin-bottom: var(--space-3);
    }

    p {
      color: var(--color-text-soft);
      margin-bottom: var(--space-3);
    }
  }
}
</style>
