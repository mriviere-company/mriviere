import { afterEach, describe, expect, it } from 'vitest';
import { localizedText, setLocale } from '@/i18n';

describe('localizedText', () => {
  afterEach(() => setLocale('fr'));

  it('shows the French text in French', async () => {
    await setLocale('fr');
    expect(localizedText('Galerie photos', 'Photo gallery')).toBe('Galerie photos');
  });

  it('shows the English text in English', async () => {
    await setLocale('en');
    expect(localizedText('Galerie photos', 'Photo gallery')).toBe('Photo gallery');
  });

  it.each([undefined, null, '', '  '])('falls back to French when the English text is %j', async (english) => {
    await setLocale('en');
    expect(localizedText('Galerie photos', english)).toBe('Galerie photos');
  });
});
