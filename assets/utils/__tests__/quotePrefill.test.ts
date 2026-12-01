import { beforeEach, describe, expect, it } from 'vitest';
import { PREFILL_STORAGE_KEY, loginRedirect, parsePrefill, stripPrefill, takePendingPrefill } from '../quotePrefill';

/** Same encoding as the prospecting tool: base64url of the UTF-8 JSON, without « = ». */
function fragment(payload: unknown): string {
  const bytes = new TextEncoder().encode(JSON.stringify(payload));
  const b64 = btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return `#prefill=${b64}`;
}

describe('parsePrefill', () => {
  it('reads the offer keys', () => {
    expect(parsePrefill(fragment({ v: 1, company: 'A', package: 'premium', one_shot: '4099', monthly: '99.00',
      description: '  Site PREMIUM de 5 pages : accueil, menu, galerie, actualités, contact.  ' })))
      .toEqual({ company: 'A', package: 'premium', oneShot: '4099', monthly: '99.00',
        description: 'Site PREMIUM de 5 pages : accueil, menu, galerie, actualités, contact.' });
  });

  it.each([
    [{ package: 'gold' }], [{ one_shot: '0' }], [{ one_shot: '1000000' }], [{ one_shot: '2449,00' }],
    [{ one_shot: 2449 }], [{ monthly: '-5' }], [{ description: 'court' }], [{ description: 'x'.repeat(5001) }],
  ])('ignores an invalid offer value alone: %o', (extra) => {
    expect(parsePrefill(fragment({ v: 1, company: 'A', ...extra }))).toEqual({ company: 'A' });
  });

  it('keeps reading the old payload unchanged', () => {
    expect(parsePrefill(fragment({ v: 1, company: 'A', name: 'Marie', locale: 'fr' }))).toEqual({ company: 'A', name: 'Marie', locale: 'fr' });
  });

  it('decodes a UTF-8 fragment with accents, apostrophes and emoji', () => {
    const hash = fragment({ v: 1, company: "Salon d'Élodie « 💇 »", name: 'Zoé "Zo" Tremblay', email: 'zoe@exemple.ca', phone: '4505550100', locale: 'en' });

    expect(parsePrefill(hash)).toEqual({
      company: "Salon d'Élodie « 💇 »", name: 'Zoé "Zo" Tremblay', email: 'zoe@exemple.ca', phone: '4505550100', locale: 'en',
    });
  });

  it('ignores v ≠ 1, broken JSON and non-base64', () => {
    expect(parsePrefill(fragment({ v: 2, company: 'A' }))).toEqual({});
    expect(parsePrefill('#prefill=' + btoa('{pas du json').replace(/=+$/, ''))).toEqual({});
    expect(parsePrefill('#prefill=%%%!!')).toEqual({});
    expect(parsePrefill('')).toEqual({});
    expect(parsePrefill('#autre=1')).toEqual({});
  });

  it('drops an invalid email and a 200-character name but keeps the other fields', () => {
    const hash = fragment({ v: 1, company: 'Garage Exemple', name: 'x'.repeat(200), email: 'pas-un-courriel', phone: '4505550100', locale: 'es' });

    expect(parsePrefill(hash)).toEqual({ company: 'Garage Exemple', phone: '4505550100' });
  });

  it('ignores unknown keys', () => {
    expect(parsePrefill(fragment({ v: 1, company: 'A', admin: true, totalOneShot: 1 }))).toEqual({ company: 'A' });
  });
});

describe('pending prefill across the login page', () => {
  beforeEach(() => sessionStorage.clear());

  it('takePendingPrefill prefers the fragment, else the stored value, and clears the storage', () => {
    sessionStorage.setItem(PREFILL_STORAGE_KEY, '#prefill=stored');
    expect(takePendingPrefill({ hash: '#prefill=live' }, sessionStorage)).toBe('#prefill=live');
    expect(sessionStorage.getItem(PREFILL_STORAGE_KEY)).toBeNull();

    sessionStorage.setItem(PREFILL_STORAGE_KEY, '#prefill=stored');
    expect(takePendingPrefill({ hash: '' }, sessionStorage)).toBe('#prefill=stored');
    expect(sessionStorage.getItem(PREFILL_STORAGE_KEY)).toBeNull();
  });

  it('loginRedirect keeps the fragment out of ?redirect= and stores it', () => {
    const target = loginRedirect({ fullPath: '/admin/quotes/new#prefill=abc', hash: '#prefill=abc' }, sessionStorage);

    expect(target).toEqual({ name: 'admin-login', query: { redirect: '/admin/quotes/new' } });
    expect(sessionStorage.getItem(PREFILL_STORAGE_KEY)).toBe('#prefill=abc');
  });

  it('loginRedirect leaves other routes untouched', () => {
    expect(loginRedirect({ fullPath: '/admin/quotes?x=1', hash: '' }, sessionStorage))
      .toEqual({ name: 'admin-login', query: { redirect: '/admin/quotes?x=1' } });
    expect(sessionStorage.getItem(PREFILL_STORAGE_KEY)).toBeNull();
  });
});

describe('stripPrefill (logged-in path)', () => {
  beforeEach(() => sessionStorage.clear());

  it('moves the fragment to session storage and re-navigates without it, replacing the entry', () => {
    const target = stripPrefill({ path: '/admin/quotes/new', query: {}, hash: '#prefill=abc' }, sessionStorage);

    expect(target).toEqual({ path: '/admin/quotes/new', query: {}, hash: '', replace: true });
    expect(sessionStorage.getItem(PREFILL_STORAGE_KEY)).toBe('#prefill=abc');
  });

  it('does nothing without a prefill fragment', () => {
    expect(stripPrefill({ path: '/admin/quotes', query: {}, hash: '' }, sessionStorage)).toBeNull();
    expect(stripPrefill({ path: '/admin/quotes', query: {}, hash: '#section' }, sessionStorage)).toBeNull();
  });
});
