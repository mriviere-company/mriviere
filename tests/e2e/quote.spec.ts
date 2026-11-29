import { test, expect, type Page } from '@playwright/test';

// Seeded by src/DataFixtures/E2eFixtures.php — reload before each run, signing changes their status:
//   php bin/console doctrine:fixtures:load --group=e2e --append --no-interaction
const E2E_QUOTE_FR = '01938a00-0000-7000-8000-00000000e2f1';
const E2E_QUOTE_EN = '01938a00-0000-7000-8000-00000000e2e1';
const E2E_TOKEN = 'e2e-token-0123456789abcdefghijklmnopqrstuv';

type Locale = 'fr' | 'en';

const COPY = {
  fr: {
    name: 'Nom complet',
    email: 'Courriel',
    phone: 'Téléphone',
    brief: 'Brief du projet',
    continue: 'Continuer',
    submit: 'Envoyer ma demande',
    received: 'Demande reçue',
    consent: /J'ai lu et j'accepte le devis/,
    signerName: 'Nom complet du signataire',
    clear: 'Effacer',
    sign: 'Signer le devis',
    pay: "Payer l'acompte",
    pdf: /Télécharger le devis signé/,
    signedOn: /Signé électroniquement par Élodie Bérubé-Gagnon/,
    invalid: 'Lien invalide',
  },
  en: {
    name: 'Full name',
    email: 'Email',
    phone: 'Phone',
    brief: 'Project brief',
    continue: 'Continue',
    submit: 'Send my request',
    received: 'Request received',
    consent: /I have read and accept the quote/,
    signerName: "Signer's full name",
    clear: 'Clear',
    sign: 'Sign the quote',
    pay: 'Pay the deposit',
    pdf: /Download the signed quote/,
    signedOn: /Signed electronically by Jordan Smith/,
    invalid: 'Invalid link',
  },
} as const;

async function useLocale(page: Page, locale: Locale) {
  await page.context().addInitScript((value) => localStorage.setItem('mriviere.locale', value), locale);
}

/** Draws a zig-zag on the signature canvas with the mouse (pointer events). */
async function drawSignature(page: Page) {
  const canvas = page.locator('canvas');
  await canvas.scrollIntoViewIfNeeded();
  const box = await canvas.boundingBox();
  if (!box) throw new Error('signature canvas not visible');
  const at = (x: number, y: number) => [box.x + box.width * x, box.y + box.height * y] as const;
  await page.mouse.move(...at(0.15, 0.6));
  await page.mouse.down();
  await page.mouse.move(...at(0.35, 0.25), { steps: 8 });
  await page.mouse.move(...at(0.55, 0.7), { steps: 8 });
  await page.mouse.move(...at(0.8, 0.35), { steps: 8 });
  await page.mouse.up();
}

async function submitRequest(page: Page, locale: Locale) {
  const copy = COPY[locale];
  const stripeRequests: string[] = [];
  page.on('request', (req) => {
    if (req.url().includes('stripe.com')) stripeRequests.push(req.url());
  });

  await useLocale(page, locale);
  await page.goto('/devis?pkg=standard');
  await expect(page.locator('meta[name="robots"]')).toHaveCount(0);

  // Roles, not labels: the footer has an "Email" mailto link.
  await page.getByRole('textbox', { name: copy.name }).fill(`E2E ${locale.toUpperCase()}`);
  await page.getByRole('textbox', { name: copy.email }).fill(`e2e-quote-${locale}@example.com`);
  await page.getByRole('textbox', { name: copy.phone }).fill('514 555 0199');
  await page.getByRole('button', { name: copy.continue }).click();
  await page.getByRole('textbox', { name: copy.brief }).fill('Demande automatique Playwright : vitrine cinq pages avec formulaire de contact.');
  await page.getByRole('button', { name: copy.continue }).click();

  const created = page.waitForResponse((res) => res.url().endsWith('/api/quotes') && res.request().method() === 'POST');
  await page.getByRole('button', { name: copy.submit }).click();
  expect((await created).status()).toBe(201);

  await page.waitForURL(/\/devis\/confirmation\/[0-9a-f-]{36}$/);
  await expect(page.getByRole('heading', { level: 1 })).toContainText(copy.received);
  await expect(page.getByText(`e•••@example.com`)).toBeVisible();

  // Loaded directly (as a crawler would), the confirmation page is not indexable.
  await page.reload();
  await expect(page.getByRole('heading', { level: 1 })).toContainText(copy.received);
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');

  expect(stripeRequests).toEqual([]);
}

async function signQuote(page: Page, locale: Locale, quoteId: string, expected: { deposit: string; signer: string }) {
  const copy = COPY[locale];
  await useLocale(page, locale);
  await page.goto(`/devis/paiement/${quoteId}?t=${E2E_TOKEN}`);

  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
  // Deposit (and balance) of an odd build price: shown with cents, as Stripe charges it.
  await expect(page.getByText(expected.deposit, { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('button', { name: copy.pay })).toHaveCount(0);

  const sign = page.getByRole('button', { name: copy.sign });
  await expect(sign).toBeDisabled();

  await page.getByLabel(copy.consent).check();
  await expect(page.getByLabel(copy.signerName)).toHaveValue(expected.signer);
  await drawSignature(page);
  await expect(sign).toBeEnabled();

  // Clearing the pad disables signing again: an empty signature never reaches the server.
  await page.getByRole('button', { name: copy.clear }).click();
  await expect(sign).toBeDisabled();
  await drawSignature(page);
  await expect(sign).toBeEnabled();

  const signed = page.waitForResponse((res) => res.url().endsWith(`/api/quotes/${quoteId}/sign`));
  await sign.click();
  expect((await signed).status()).toBe(200);

  await expect(page.getByRole('button', { name: copy.pay })).toBeVisible();
  await expect(page.getByText(copy.signedOn)).toBeVisible();
  await expect(page.getByRole('link', { name: copy.pdf })).toHaveAttribute(
    'href',
    `/api/quotes/${quoteId}/signed-pdf?t=${E2E_TOKEN}`,
  );
  await expect(sign).toHaveCount(0);
}

test('FR: submitting a request shows the received page without Stripe', async ({ page }) => {
  await submitRequest(page, 'fr');
});

test('FR: accepted quote can be signed, then the pay button appears', async ({ page }) => {
  await signQuote(page, 'fr', E2E_QUOTE_FR, { deposit: '1 049,50 $', signer: 'Élodie Bérubé-Gagnon' });
});

test('EN: submitting a request shows the received page without Stripe', async ({ page }) => {
  await submitRequest(page, 'en');
});

test('EN: accepted quote can be signed, then the pay button appears', async ({ page }) => {
  await signQuote(page, 'en', E2E_QUOTE_EN, { deposit: '$599.50', signer: 'Jordan Smith' });
});

test('wrong token shows the invalid-link state', async ({ page }) => {
  await useLocale(page, 'fr');
  await page.goto(`/devis/paiement/${E2E_QUOTE_FR}?t=not-the-right-token`);

  await expect(page.getByRole('heading', { level: 1 })).toContainText(COPY.fr.invalid);
  await expect(page.getByRole('link', { name: 'Me contacter' })).toBeVisible();
});
