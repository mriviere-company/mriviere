<script setup lang="ts">
withDefaults(defineProps<{
  hoverable?: boolean;
  highlighted?: boolean;
  padding?: 'sm' | 'md' | 'lg';
}>(), {
  padding: 'md',
});
</script>

<template>
  <article
    class="ui-card"
    :class="[
      `ui-card--p-${padding}`,
      { 'ui-card--hoverable': hoverable, 'ui-card--highlighted': highlighted },
    ]"
  >
    <slot />
  </article>
</template>

<style lang="scss" scoped>
.ui-card {
  position: relative;
  background: var(--color-bg-elev);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  overflow: hidden;
  transition: border-color var(--transition-base);

  &--p-sm { padding: var(--space-4); }
  &--p-md { padding: var(--space-5); }
  &--p-lg { padding: var(--space-6); }

  // Survol : seule la couleur du bord change, pas de soulèvement ni d'ombre.
  &--hoverable {
    cursor: pointer;

    &:hover {
      border-color: var(--color-text);
    }
  }

  // Mise en avant : bord d'accent (doublé par un anneau de 1 px), même
  // surface que les autres cartes.
  &--highlighted {
    border-color: var(--color-accent);
    box-shadow: 0 0 0 1px var(--color-accent);
  }
}
</style>
