import { describe, expect, it } from 'vitest';
import { centsToDollarsInput, dollarsToCents } from '../money';

describe('dollarsToCents', () => {
  it.each([
    ['1299', 129900],
    ['1 299,50', 129950],
    ['1299.50', 129950],
    ['1 299,50 $', 129950],
  ])('parses %s', (input, expected) => {
    expect(dollarsToCents(input)).toBe(expected);
  });

  it.each(['', '0', '-5', 'abc'])('rejects %s', (input) => {
    expect(dollarsToCents(input)).toBeNull();
  });
});

describe('centsToDollarsInput', () => {
  it('formats cents for inputs', () => {
    expect(centsToDollarsInput(129950)).toBe('1299,50');
    expect(centsToDollarsInput(129900)).toBe('1299');
  });
});
