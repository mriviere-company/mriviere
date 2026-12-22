import { expect, test } from '@playwright/test';

for (const [locale, heading] of [['fr', 'Comment ça marche'], ['en', 'How it works']] as const) {
  test(`nemotron-mcp page renders in ${locale}`, async ({ page }) => {
    await page.addInitScript((l) => localStorage.setItem('mriviere.locale', l), locale);
    await page.goto('/nemotron-mcp');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('nemotron-mcp');
    await expect(page.getByRole('heading', { name: heading })).toBeVisible();
    await expect(page.locator('a[href="https://github.com/mriviere-company/nemotron-mcp"]')).toBeVisible();
  });
}
