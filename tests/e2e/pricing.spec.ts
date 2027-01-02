import { test, expect } from '@playwright/test';

test('FR home renders the hero title', async ({ page, context }) => {
  await context.addInitScript(() => localStorage.setItem('mriviere.locale', 'fr'));
  await page.goto('/');
  await expect(page.locator('h1')).toContainText(/sites vitrines codés à la main/i);
});

test('Pricing page renders the three packages', async ({ page, context }) => {
  await context.addInitScript(() => localStorage.setItem('mriviere.locale', 'fr'));
  await page.goto('/forfaits');
  await expect(page.getByRole('heading', { name: 'Starter', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Standard', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Premium', exact: true })).toBeVisible();
});

test('EN home variant forces english content', async ({ page }) => {
  await page.goto('/en');
  await expect(page.locator('h1')).toContainText(/hand-coded websites/i);
});

test('Plans and profile show no French content to an English visitor', async ({ page, context }) => {
  await context.addInitScript(() => localStorage.setItem('mriviere.locale', 'en'));
  for (const path of ['/en', '/forfaits', '/forfaits/premium']) {
    await page.goto(path);
    await expect(page.getByText('Photo gallery').first()).toBeVisible();
    await expect(page.getByText('Galerie photos')).toHaveCount(0);
  }
  await page.goto('/profil');
  await expect(page.getByText(/^Ten years building websites/)).toBeVisible();
});

test('Pricing CTA passes the package slug to the quote form', async ({ page, context }) => {
  await context.addInitScript(() => localStorage.setItem('mriviere.locale', 'fr'));
  await page.goto('/forfaits');
  await page.getByRole('link', { name: /Choisir Standard/ }).first().click();
  await page.waitForURL(/\/devis\?pkg=standard/);
  await expect(page.locator('h1')).toBeVisible();
});
