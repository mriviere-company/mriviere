import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import UiSignaturePad from '../UiSignaturePad.vue';

const PNG = 'data:image/png;base64,iVBORw0KGgo=';

// happy-dom has no 2D canvas: stub the context and the PNG export.
function stubCanvas() {
  const ctx = {
    setTransform: vi.fn(),
    clearRect: vi.fn(),
    beginPath: vi.fn(),
    moveTo: vi.fn(),
    lineTo: vi.fn(),
    stroke: vi.fn(),
    lineCap: 'butt',
    lineJoin: 'miter',
    lineWidth: 1,
    strokeStyle: '',
  };
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(ctx as never);
  vi.spyOn(HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue(PNG);
  return ctx;
}

function mountPad(modelValue = ''): VueWrapper {
  return mount(UiSignaturePad, {
    props: { modelValue, label: 'Votre signature', clearLabel: 'Effacer' },
    attachTo: document.body,
  });
}

async function stroke(wrapper: VueWrapper, withMove = true) {
  const canvas = wrapper.get('canvas');
  await canvas.trigger('pointerdown', { pointerId: 1, button: 0, clientX: 10, clientY: 10 });
  if (withMove) {
    await canvas.trigger('pointermove', { pointerId: 1, clientX: 40, clientY: 25 });
    await canvas.trigger('pointermove', { pointerId: 1, clientX: 80, clientY: 15 });
  }
  await canvas.trigger('pointerup', { pointerId: 1, clientX: 80, clientY: 15 });
}

describe('UiSignaturePad', () => {
  let ctx: ReturnType<typeof stubCanvas>;

  beforeEach(() => {
    ctx = stubCanvas();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('emits a PNG data URL after a stroke', async () => {
    const wrapper = mountPad();

    await stroke(wrapper);

    expect(ctx.lineTo).toHaveBeenCalled();
    const emitted = wrapper.emitted<[string]>('update:modelValue') ?? [];
    expect(emitted.at(-1)?.[0]).toMatch(/^data:image\/png/);
  });

  it('does not emit for a tap without any stroke', async () => {
    const wrapper = mountPad();

    await stroke(wrapper, false);

    expect(wrapper.emitted('update:modelValue')).toBeUndefined();
  });

  it('emits an empty string on clear', async () => {
    const wrapper = mountPad(PNG);

    await wrapper.get('button').trigger('click');

    expect(wrapper.get('button').text()).toBe('Effacer');
    expect(ctx.clearRect).toHaveBeenCalled();
    expect(wrapper.emitted<[string]>('update:modelValue')?.at(-1)).toEqual(['']);
  });

  it('has touch-action none to prevent scrolling while drawing', () => {
    const wrapper = mountPad();

    const canvas = wrapper.get('canvas').element as HTMLCanvasElement;

    expect(canvas.style.getPropertyValue('touch-action')).toBe('none');
  });

  it('sizes the bitmap to the box times the pixel ratio, capped at 2', () => {
    vi.spyOn(HTMLCanvasElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 400, 180));
    vi.stubGlobal('devicePixelRatio', 3);

    const canvas = mountPad().get('canvas').element as HTMLCanvasElement;

    expect([canvas.width, canvas.height]).toEqual([800, 360]);
    vi.unstubAllGlobals();
  });

  it('keeps the bitmap within the server pixel limits (2000 × 1000) on a very wide pad', () => {
    vi.spyOn(HTMLCanvasElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 1500, 180));
    vi.stubGlobal('devicePixelRatio', 2);

    const canvas = mountPad().get('canvas').element as HTMLCanvasElement;

    expect(canvas.width).toBeLessThanOrEqual(2000);
    expect(canvas.height).toBeLessThanOrEqual(1000);
    expect(canvas.width).toBe(2000);
    vi.unstubAllGlobals();
  });

  it('labels the drawing area for assistive technologies', () => {
    const wrapper = mountPad();

    expect(wrapper.get('canvas').attributes('aria-label')).toBe('Votre signature');
  });
});
