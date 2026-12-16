import { test, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { login, sample, upload, waitForWebProfiler } from './helpers';

/** REQ-DEMO-013 — README screenshots (captured as PNG, converted to WebP by scripts/to-webp.mjs). */
const outDir = process.env.SCREENSHOT_DIR
  ? resolve(process.env.SCREENSHOT_DIR)
  : resolve(__dirname, '../../../../docs/images/demo');

test.beforeAll(() => {
  mkdirSync(outDir, { recursive: true });
});

test.describe('Document Extract Kit screenshots', () => {
  test.use({ viewport: { width: 1280, height: 1000 } });

  test('overview — samples, engines and console commands', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/');
    await expect(page.getByTestId('demo-engines')).toContainText('norma43');
    await waitForWebProfiler(page);
    await page.screenshot({ path: resolve(outDir, 'overview.png'), fullPage: true });
  });

  for (const scheme of ['light', 'dark'] as const) {
    test(`review pages (${scheme})`, async ({ page }) => {
      await page.emulateMedia({ colorScheme: scheme });
      await login(page, 'admin');
      const shot = async (name: string): Promise<void> => {
        await waitForWebProfiler(page);
        await page.screenshot({ path: resolve(outDir, `${name}-${scheme}.png`), fullPage: true });
      };

      // The upload form opens in the deferred dialog of the list page (REQ-UI-001 modals rule 8).
      await page.goto('/documents');
      await page.getByTestId('document-extract-upload-open').click();
      await expect(page.getByTestId('document-extract-upload-dialog').getByRole('button', { name: 'Upload', exact: true })).toBeVisible();
      await shot('upload');
      await page.keyboard.press('Escape');

      await upload(page, 'camt053.xml', await sample(page, 'camt053.xml'), 'application/xml');
      await expect(page.getByTestId('document-extract-show')).toHaveAttribute('data-status', 'pending_review');
      await shot('review');

      await page.goto('/documents');
      await expect(page.getByTestId('document-extract-index')).toBeVisible();
      await shot('documents');
    });
  }
});
