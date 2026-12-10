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

test('Pricing CTA passes the package slug to the quote form', async ({ page, context }) => {
  await context.addInitScript(() => localStorage.setItem('mriviere.locale', 'fr'));
  await page.goto('/forfaits');
  await page.getByRole('link', { name: /Choisir Standard/ }).first().click();
  await page.waitForURL(/\/devis\?pkg=standard/);
  await expect(page.locator('h1')).toBeVisible();
});
