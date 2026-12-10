import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import UiField from '../UiField.vue';

describe('UiField', () => {
  it('links the label to the input and emits typed text', async () => {
    const wrapper = mount(UiField, { props: { modelValue: '', label: 'Email', type: 'email' } });
    const input = wrapper.get('input');
    expect(wrapper.get('label').attributes('for')).toBe(input.attributes('id'));
    expect(input.attributes('type')).toBe('email');
    await input.setValue('a@b.ca');
    expect(wrapper.emitted('update:modelValue')).toEqual([['a@b.ca']]);
  });

  it('masks a password and passes autocomplete to the input', () => {
    const wrapper = mount(UiField, {
      props: { modelValue: 'secret', label: 'Mot de passe', type: 'password', autocomplete: 'current-password' },
    });
    const input = wrapper.get('input');
    expect(input.attributes('type')).toBe('password');
    expect(input.attributes('autocomplete')).toBe('current-password');
  });

  it('renders a textarea for type textarea', () => {
    const wrapper = mount(UiField, { props: { modelValue: '', label: 'Message', type: 'textarea' } });
    expect(wrapper.find('textarea').exists()).toBe(true);
    expect(wrapper.find('input').exists()).toBe(false);
  });
});
