import { test, expect } from '@playwright/test';

// Unknown recipient: the page renders and explains the link is not valid, in both languages.
const BAD_LINK = '/desabonnement/00000000-0000-7000-8000-000000000000/0000';

test('FR unsubscribe page explains an invalid link', async ({ page }) => {
  await page.goto(`${BAD_LINK}?locale=fr`);
  await expect(page.locator('h1')).toContainText('Ne plus recevoir de courriels');
  await expect(page.getByText("Ce lien n'est pas valide.")).toBeVisible();
});

test('EN unsubscribe page explains an invalid link', async ({ page }) => {
  await page.goto(`${BAD_LINK}?locale=en`);
  await expect(page.locator('h1')).toContainText('Stop receiving emails');
  await expect(page.getByText('This link is not valid.')).toBeVisible();
});
