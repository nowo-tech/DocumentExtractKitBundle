import { test, expect } from '@playwright/test';
import { login } from './helpers';

/** REQ-DEMO-013 — the demo home: samples, engines, console commands, and the login in front of the review pages. */
test.describe('Document Extract Kit demo', () => {
  test('home lists the samples, the local engines and the console commands', async ({ page }) => {
    await page.goto('/');
    await expect(page.getByTestId('demo-sample-norma43.txt')).toBeVisible();
    await expect(page.getByTestId('demo-sample-camt053.xml')).toBeVisible();
    await expect(page.getByTestId('demo-sample-statement.ofx')).toBeVisible();
    const engines = page.getByTestId('demo-engines');
    await expect(engines).toContainText('norma43');
    await expect(engines).toContainText('tesseract');
    // Claude is off in the demo: the remote engine is not registered.
    await expect(page.getByTestId('demo-engine-anthropic')).toHaveCount(0);
    await expect(page.getByTestId('demo-commands')).toContainText('nowo:document-extract:engines');
    await expect(page.getByTestId('demo-login-link')).toBeVisible();
  });

  test('a sample file is served as a static download', async ({ request }) => {
    const response = await request.get('/samples/norma43.txt');
    expect(response.status()).toBe(200);
    expect(await response.text()).toContain('EMPRESA EJEMPLO SL');
  });

  test('the review pages need a login', async ({ request }) => {
    const response = await request.get('/documents', { maxRedirects: 0 });
    expect(response.status()).toBe(302);
    expect(response.headers()['location']).toContain('/login');
  });

  test('a wrong password is refused with an error', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Username').fill('admin');
    await page.getByLabel('Password').fill('wrong');
    await page.getByTestId('login-form').getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('alert')).toContainText('incorrect');
  });

  test('the admin reaches the documents list from the home page', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/documents');
    await expect(page.getByTestId('document-extract-index')).toBeVisible();
    await expect(page.getByTestId('document-extract-upload-open')).toBeVisible();
    await expect(page.getByTestId('document-extract-export-bank_statement')).toBeVisible();
  });
});
