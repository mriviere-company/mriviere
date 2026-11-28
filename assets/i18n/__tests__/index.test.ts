import { describe, expect, it } from 'vitest';
import { formatMoney } from '../index';

// Intl separates the amount and the symbol with a (narrow) no-break space in fr-CA.
const normalize = (value: string) => value.replace(/[  ]/g, ' ');

describe('formatMoney', () => {
  it('shows the cents when the amount is not a whole dollar (fr)', () => {
    expect(normalize(formatMoney(29950, 'fr'))).toBe('299,50 $');
    expect(normalize(formatMoney(29905, 'fr'))).toBe('299,05 $');
  });

  it('shows the cents when the amount is not a whole dollar (en)', () => {
    expect(formatMoney(29950, 'en')).toBe('$299.50');
  });

  it('hides the decimals for whole dollars', () => {
    expect(normalize(formatMoney(39900, 'fr'))).toBe('399 $');
    expect(formatMoney(39900, 'en')).toBe('$399');
    expect(normalize(formatMoney(129900, 'fr'))).toBe('1 299 $');
  });
});
