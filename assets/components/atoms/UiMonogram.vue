<script setup lang="ts">
defineProps<{
  initials?: string;
  ariaLabel?: string;
  /** Petit libellé sous les initiales, déjà traduit par l'appelant. */
  label?: string;
}>();
</script>

<template>
  <svg
    class="ui-monogram"
    viewBox="0 0 400 500"
    role="img"
    :aria-label="ariaLabel ?? 'Monogramme Matthieu Rivière'"
    xmlns="http://www.w3.org/2000/svg"
    preserveAspectRatio="xMidYMid slice"
  >
    <defs>
      <filter id="ui-monogram-grain">
        <feTurbulence type="fractalNoise" baseFrequency="0.9" numOctaves="2" seed="3" />
        <feColorMatrix values="0 0 0 0 1  0 0 0 0 1  0 0 0 0 1  0 0 0 0.18 0" />
      </filter>
    </defs>

    <!-- Fond uni d'accent ; tout le reste en --color-on-accent avec une opacité. -->
    <rect width="400" height="500" fill="var(--color-accent)" />

    <g stroke="var(--color-on-accent)" stroke-opacity="0.16" stroke-width="1" fill="none">
      <polygon points="200,80 320,150 320,290 200,360 80,290 80,150" />
      <polygon points="200,130 280,175 280,265 200,310 120,265 120,175" />
    </g>

    <g
      font-family="var(--font-display)"
      font-weight="600"
      letter-spacing="-6"
      text-anchor="middle"
      fill="var(--color-on-accent)"
      fill-opacity="0.96"
    >
      <text x="200" y="265" font-size="180">{{ initials ?? 'MR' }}</text>
    </g>

    <!-- 0.85 : le petit libellé reste ≥ 4,5:1 sur le fond cobalt du thème sombre. -->
    <text
      v-if="label"
      x="200"
      y="430"
      text-anchor="middle"
      font-family="var(--font-mono)"
      font-size="14"
      letter-spacing="0.3"
      fill="var(--color-on-accent)"
      fill-opacity="0.85"
    >
      {{ label }}
    </text>

    <rect width="400" height="500" filter="url(#ui-monogram-grain)" opacity="0.55" />
  </svg>
</template>

<style lang="scss" scoped>
.ui-monogram {
  display: block;
  width: 100%;
  height: 100%;
  border-radius: inherit;
}
</style>
