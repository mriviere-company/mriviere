<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps<{
  /** PNG data URL of the drawing, `''` when the pad is empty. */
  modelValue: string;
  label: string;
  clearLabel: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

// Beyond 2x the PNG only gets heavier (the server caps it at 200 kB) without
// making the signature printed on the PDF any sharper.
const MAX_PIXEL_RATIO = 2;
// Mirrors the server pixel caps (SignatureImage::MAX_WIDTH / MAX_HEIGHT).
const MAX_BITMAP_WIDTH = 2000;
const MAX_BITMAP_HEIGHT = 1000;
const LINE_WIDTH = 2.5;

type Point = { x: number; y: number };

const canvas = ref<HTMLCanvasElement | null>(null);
let ctx: CanvasRenderingContext2D | null = null;
let size = { width: 0, height: 0 };
let activePointer: number | null = null;
let last: Point | null = null;
let hasInk = false;
let resizeObserver: ResizeObserver | null = null;

/** Sizes the bitmap to the rendered box × device pixel ratio. Resizing a canvas wipes it. */
function setup(el: HTMLCanvasElement): void {
  const rect = el.getBoundingClientRect();
  const ratio = Math.min(
    Math.max(window.devicePixelRatio || 1, 1),
    MAX_PIXEL_RATIO,
    rect.width > 0 ? MAX_BITMAP_WIDTH / rect.width : MAX_PIXEL_RATIO,
    rect.height > 0 ? MAX_BITMAP_HEIGHT / rect.height : MAX_PIXEL_RATIO,
  );
  size = { width: rect.width, height: rect.height };
  el.width = Math.round(rect.width * ratio);
  el.height = Math.round(rect.height * ratio);
  ctx = el.getContext('2d');
  if (!ctx) return;
  ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  ctx.lineWidth = LINE_WIDTH;
}

function onResize(): void {
  const el = canvas.value;
  if (!el) return;
  const rect = el.getBoundingClientRect();
  if (rect.width === size.width && rect.height === size.height) return;
  setup(el);
  if (hasInk) {
    hasInk = false;
    emit('update:modelValue', '');
  }
}

function inkColor(el: HTMLCanvasElement): string {
  const style = getComputedStyle(el);
  return style.getPropertyValue('--color-text').trim() || style.color;
}

function position(el: HTMLCanvasElement, e: PointerEvent): Point {
  const rect = el.getBoundingClientRect();
  return { x: e.clientX - rect.left, y: e.clientY - rect.top };
}

function onPointerDown(e: PointerEvent): void {
  const el = canvas.value;
  if (!el || !ctx || activePointer !== null) return;
  if (e.pointerType === 'mouse' && e.button !== 0) return;
  e.preventDefault();
  activePointer = e.pointerId;
  try {
    el.setPointerCapture?.(e.pointerId);
  } catch {
    /* pointer already released */
  }
  ctx.strokeStyle = inkColor(el);
  last = position(el, e);
}

function onPointerMove(e: PointerEvent): void {
  const el = canvas.value;
  if (e.pointerId !== activePointer || !el || !ctx || !last) return;
  e.preventDefault();
  // Coalesced events keep fast finger strokes smooth on touch screens.
  const coalesced = typeof e.getCoalescedEvents === 'function' ? e.getCoalescedEvents() : [];
  for (const event of coalesced.length > 0 ? coalesced : [e]) {
    const point = position(el, event);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(point.x, point.y);
    ctx.stroke();
    last = point;
  }
  hasInk = true;
}

function endStroke(e: PointerEvent): void {
  if (e.pointerId !== activePointer) return;
  activePointer = null;
  last = null;
  // A tap alone leaves no stroke: only a drawn line counts as a signature.
  if (hasInk && canvas.value) emit('update:modelValue', canvas.value.toDataURL('image/png'));
}

function wipe(): void {
  const el = canvas.value;
  if (el && ctx) ctx.clearRect(0, 0, el.width, el.height);
  hasInk = false;
}

function clear(): void {
  wipe();
  emit('update:modelValue', '');
}

watch(() => props.modelValue, (value) => {
  if (value === '' && hasInk) wipe();
});

onMounted(() => {
  const el = canvas.value;
  if (!el) return;
  setup(el);
  if (typeof ResizeObserver === 'function') {
    resizeObserver = new ResizeObserver(onResize);
    resizeObserver.observe(el);
  } else {
    window.addEventListener('resize', onResize);
  }
});

onBeforeUnmount(() => {
  resizeObserver?.disconnect();
  window.removeEventListener('resize', onResize);
});
</script>

<template>
  <div class="ui-signature-pad">
    <div class="ui-signature-pad__head">
      <span class="ui-signature-pad__label" aria-hidden="true">{{ label }}</span>
      <button type="button" class="ui-signature-pad__clear" @click="clear">{{ clearLabel }}</button>
    </div>
    <div class="ui-signature-pad__surface">
      <!-- touch-action inline: without it the page scrolls instead of drawing on touch screens. -->
      <canvas
        ref="canvas"
        class="ui-signature-pad__canvas"
        style="touch-action: none"
        role="img"
        :aria-label="label"
        @pointerdown="onPointerDown"
        @pointermove="onPointerMove"
        @pointerup="endStroke"
        @pointercancel="endStroke"
      />
    </div>
  </div>
</template>

<style lang="scss" scoped>
.ui-signature-pad {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-3);
  }

  &__label {
    font-family: var(--font-display);
    font-size: var(--fs-sm);
    font-weight: 500;
    color: var(--color-text);
  }

  &__clear {
    flex-shrink: 0;
    padding: var(--space-1) var(--space-3);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-pill);
    color: var(--color-text-soft);
    font-family: var(--font-mono);
    font-size: var(--fs-xs);
    text-transform: uppercase;
    letter-spacing: 0.12em;
    transition: border-color var(--transition-base), color var(--transition-base);

    &:hover,
    &:focus-visible {
      border-color: var(--color-accent);
      color: var(--color-accent);
    }
  }

  // Paper in both themes: the exported PNG (transparent background, ink strokes)
  // lands on the white signed PDF, so the stroke colour must not follow the theme.
  // The canvas reads its ink from `--color-text`, re-pointed here.
  &__surface {
    --color-text: var(--color-ink);

    position: relative;
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-sm);
    background: var(--color-paper);
    overflow: hidden;

    // "Sign here" baseline.
    &::after {
      content: '';
      position: absolute;
      left: var(--space-5);
      right: var(--space-5);
      bottom: 28%;
      height: 1px;
      background: var(--color-ink);
      opacity: 0.2;
      pointer-events: none;
    }
  }

  &__canvas {
    display: block;
    width: 100%;
    height: 180px;
    cursor: crosshair;
  }
}
</style>
