import { expect, type Page } from '@playwright/test';

/** Hide nothing: wait until the Symfony Web Debug Toolbar has finished loading (dev chrome; optional outside dev). */
export async function waitForWebProfiler(page: Page): Promise<void> {
  await page.waitForSelector('.sf-toolbar', { state: 'visible', timeout: 20000 }).catch(() => undefined);
  await page
    .waitForFunction(
      () => {
        const bar = document.querySelector('.sf-toolbar') as HTMLElement | null;
        return !bar || bar.offsetParent === null || !!document.querySelector('.sf-toolbar-block');
      },
      { timeout: 25000, polling: 250 },
    )
    .catch(() => undefined);
}

/** Signs in through the FormKit login form (both demo users have the password "demo"). */
export async function login(page: Page, user: 'admin' | 'clerk'): Promise<void> {
  await page.goto('/login');
  await page.getByLabel('Username').fill(user);
  await page.getByLabel('Password').fill('demo');
  await page.getByTestId('login-form').getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('demo-samples')).toBeVisible();
}

/** A sample document of the demo, fetched from the running demo (public/samples, served as static files). */
export async function sample(page: Page, name: string): Promise<Buffer> {
  const response = await page.request.get(`/samples/${name}`);
  expect(response.status()).toBe(200);
  return response.body();
}

/**
 * The EICAR anti-virus test string, built at run time so no scanner flags this file. The demo scanner refuses any
 * upload that holds it.
 */
export function eicar(): Buffer {
  return Buffer.from(['X5O!P%@AP[4\\PZX54(P^)7CC)7}$', 'EICAR-STANDARD-', 'ANTIVIRUS-TEST-FILE!$H+H*'].join(''));
}

/**
 * Uploads a file as a bank statement from the bundle's upload page (a file uploaded before gives a new extraction
 * marked as a duplicate, so the specs can run again on the same database).
 */
export async function upload(page: Page, name: string, content: Buffer, mimeType = 'text/plain'): Promise<void> {
  await page.goto('/documents/upload');
  await expect(page.getByTestId('document-extract-upload')).toBeVisible();
  await page.getByLabel('Document type').selectOption({ label: 'Bank statement' });
  await page.locator('input[type=file]').setInputFiles({ name, mimeType, buffer: content });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
}
