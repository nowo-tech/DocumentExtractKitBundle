import { test, expect } from '@playwright/test';
import { login, sample, upload } from './helpers';

/**
 * 0.2 row corrections — on the review page, adding, editing and removing a statement movement opens a small form in the
 * deferred row dialog (REQ-UI-001 modals rule 8; UiKit remote form dialog). Every opener is a plain link to the full
 * page; the dialog follows the server back to the review page once the row is saved, and the document is checked again.
 */
test.describe('Row corrections dialog', () => {
  test('admin adds, edits and removes a movement of a statement', async ({ page }) => {
    await login(page, 'admin');
    await upload(page, 'camt053.xml', await sample(page, 'camt053.xml'), 'application/xml');
    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    await expect(page.getByTestId('document-extract-show')).toHaveAttribute('data-status', 'pending_review');

    const movements = page.locator('[data-testid="document-extract-rows"][data-collection="movements"]');
    const before = Number(await movements.getAttribute('data-total'));
    const dialog = page.getByTestId('document-extract-row-dialog');
    await expect(dialog).toBeHidden();

    // Add: the opener is a link to the full page, the dialog loads it as a fragment.
    const add = movements.getByTestId('document-extract-row-add');
    await expect(add).toHaveAttribute('href', /\/rows\/movements\/add\?version=\d+$/);
    await add.click();
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Movement date').fill('2026-11-30');
    await dialog.getByLabel('Movement amount').fill('-1.00');
    await dialog.getByLabel('Movement description').fill('E2E bank fee');
    await dialog.getByRole('button', { name: 'Save row', exact: true }).click();

    await expect(dialog).toBeHidden();
    await expect(movements).toHaveAttribute('data-total', String(before + 1));
    const added = movements.getByTestId('document-extract-row').filter({ hasText: 'E2E bank fee' });
    await expect(added).toHaveCount(1);

    // Edit the new row in the dialog.
    await added.getByTestId('document-extract-row-edit').click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Movement description')).toHaveValue('E2E bank fee');
    await dialog.getByLabel('Movement description').fill('E2E bank fee corrected');
    await dialog.getByRole('button', { name: 'Save row', exact: true }).click();
    await expect(dialog).toBeHidden();
    const edited = movements.getByTestId('document-extract-row').filter({ hasText: 'E2E bank fee corrected' });
    await expect(edited).toHaveCount(1);

    // Remove: the confirm names the row; Escape closes it without removing and returns focus to the opener.
    const remove = edited.getByTestId('document-extract-row-remove');
    await remove.click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('document-extract-row-summary')).toContainText('E2E bank fee corrected');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(remove).toBeFocused();
    await expect(movements).toHaveAttribute('data-total', String(before + 1));

    await remove.click();
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Remove', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(movements).toHaveAttribute('data-total', String(before));
    await expect(movements.getByTestId('document-extract-row').filter({ hasText: 'E2E bank fee' })).toHaveCount(0);
  });

  test('a refused row is shown inside the dialog', async ({ page }) => {
    await login(page, 'admin');
    await upload(page, 'camt053.xml', await sample(page, 'camt053.xml'), 'application/xml');
    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    const url = page.url();

    await page.locator('[data-collection="movements"]').getByTestId('document-extract-row-add').click();
    const dialog = page.getByTestId('document-extract-row-dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Save row', exact: true }).click();

    await expect(dialog.getByRole('alert')).toContainText('The corrected data is not valid.');
    await expect(dialog).toBeVisible();
    await expect(page).toHaveURL(url);
  });

  test('the row pages stay reachable on their own (deep link)', async ({ page }) => {
    await login(page, 'admin');
    await upload(page, 'camt053.xml', await sample(page, 'camt053.xml'), 'application/xml');
    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    await page.goto(`${page.url()}/rows/movements/0/edit`);
    await expect(page.getByTestId('document-extract-row-form')).toHaveAttribute('data-mode', 'edit');
  });
});
