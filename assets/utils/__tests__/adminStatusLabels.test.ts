import { describe, expect, it } from 'vitest';
import { healthStatusLabel, quoteStatusLabel, subscriptionStatusLabel } from '../adminStatusLabels';

describe('quoteStatusLabel', () => {
  it('translates known statuses', () => {
    expect(quoteStatusLabel('pending')).toBe('À examiner');
    expect(quoteStatusLabel('deposit_paid')).toBe('Acompte payé');
  });

  it('falls back to the raw value', () => {
    expect(quoteStatusLabel('archived')).toBe('archived');
  });
});

describe('healthStatusLabel', () => {
  it('translates known statuses and null', () => {
    expect(healthStatusLabel('ok')).toBe('En ligne');
    expect(healthStatusLabel('unreachable')).toBe('Injoignable');
    expect(healthStatusLabel(null)).toBe('Jamais vérifié');
  });

  it('falls back to the raw value', () => {
    expect(healthStatusLabel('timeout')).toBe('timeout');
  });
});

describe('subscriptionStatusLabel', () => {
  it('translates Stripe statuses', () => {
    expect(subscriptionStatusLabel('active')).toBe('Actif');
    expect(subscriptionStatusLabel('past_due')).toBe('Paiement en retard');
  });

  it('falls back to the raw value', () => {
    expect(subscriptionStatusLabel('something_new')).toBe('something_new');
  });
});
