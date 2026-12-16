import { test, expect } from '@playwright/test';
import { eicar, login, sample } from './helpers';

/**
 * REQ-UI-001 modals rule 8 — the upload form opens in a deferred modal (UiKit remote form dialog): the opener is a plain
 * link to the upload page, the dialog loads that page as a fragment, re-renders it on 422 and follows the server once
 * the document is stored.
 */
test.describe('Upload document dialog', () => {
  test('admin opens the dialog, uploads a statement and lands on the review page', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/documents');
    const opener = page.getByTestId('document-extract-upload-open');
    await expect(opener).toHaveAttribute('href', /\/documents\/upload$/);
    const dialog = page.getByTestId('document-extract-upload-dialog');
    await expect(dialog).toBeHidden();

    await opener.click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Upload', exact: true })).toBeVisible();
    await expect(page).toHaveURL(/\/documents$/);

    await dialog.getByLabel('Document type').selectOption({ label: 'Bank statement' });
    await dialog.locator('input[type=file]').setInputFiles({ name: 'camt053.xml', mimeType: 'application/xml', buffer: await sample(page, 'camt053.xml') });
    await dialog.getByRole('button', { name: 'Upload', exact: true }).click();

    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    await expect(page.getByTestId('document-extract-show')).toHaveAttribute('data-status', 'pending_review');
  });

  test('a refused upload is shown inside the dialog and Escape returns focus to the opener', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/documents');
    const opener = page.getByTestId('document-extract-upload-open');
    const dialog = page.getByTestId('document-extract-upload-dialog');

    await opener.click();
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Document type').selectOption({ label: 'Bank statement' });
    await dialog.locator('input[type=file]').setInputFiles({ name: 'eicar.txt', mimeType: 'text/plain', buffer: eicar() });
    await dialog.getByRole('button', { name: 'Upload', exact: true }).click();

    await expect(dialog.getByRole('alert')).toContainText('The file was rejected by the malware scanner.');
    await expect(dialog).toBeVisible();
    await expect(page).toHaveURL(/\/documents$/);

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
  });

  test('the upload page stays reachable on its own (deep link)', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/documents/upload');
    await expect(page.getByTestId('document-extract-upload')).toBeVisible();
  });
});
