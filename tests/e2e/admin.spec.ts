import { test, expect } from '@playwright/test';

test.describe('Admin auth', () => {
  test('rejects bad credentials', async ({ page }) => {
    await page.goto('/admin/login');
    await page.getByLabel('Email').fill('nope@example.com');
    const password = page.getByLabel('Mot de passe');
    // Masked, and offered to the browser's password manager.
    await expect(password).toHaveAttribute('type', 'password');
    await expect(password).toHaveAttribute('autocomplete', 'current-password');
    await expect(page.getByLabel('Email')).toHaveAttribute('autocomplete', 'username');
    await password.fill('wrong');

    const responsePromise = page.waitForResponse((r) => r.url().includes('/api/admin/login'));
    await page.getByRole('button', { name: /Se connecter/i }).click();
    const res = await responsePromise;
    expect(res.status()).toBe(401);
    await expect(page.getByText(/Identifiants/i)).toBeVisible();
  });

  test('redirects unauthenticated requests to /admin/login', async ({ page }) => {
    await page.goto('/admin/dashboard');
    await page.waitForURL(/\/admin\/login/);
    expect(page.url()).toContain('/admin/login');
  });
});
