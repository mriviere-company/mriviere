<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, RouterView } from 'vue-router';
import SiteHeader from '@/components/organisms/SiteHeader.vue';
import SiteFooter from '@/components/organisms/SiteFooter.vue';
import { supportsViewTransitions } from '@/router';

const route = useRoute();
const isAdmin = computed(() => route.path.startsWith('/admin'));

// When the View Transitions API is available, the browser runs a short
// cross-fade natively (see assets/styles/transitions.scss). Otherwise we fall
// back to Vue's <Transition name="page">, which plays the same fade (no motion).
const useFallbackTransition = !supportsViewTransitions;
</script>

<template>
  <SiteHeader v-if="!isAdmin" />
  <main :class="{ 'main--admin': isAdmin }">
    <RouterView v-slot="{ Component, route: r }">
      <Transition v-if="useFallbackTransition" name="page" mode="out-in">
        <component :is="Component" :key="r.fullPath" />
      </Transition>
      <component v-else :is="Component" :key="r.fullPath" />
    </RouterView>
  </main>
  <SiteFooter v-if="!isAdmin" />
</template>

<style lang="scss">
.main--admin {
  min-height: 100vh;
}
</style>
