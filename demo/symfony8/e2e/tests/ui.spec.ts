import { test, expect } from '@playwright/test';
import { eicar, login, sample, upload } from './helpers';

/**
 * REQ-DEMO-013 — the review pages of the bundle: a Norma 43 statement is parsed in the uploading request and waits for
 * review, the admin opens it and approves it, the JSON export holds it; an upload holding the EICAR test string is
 * refused by the malware scan (nothing stored); the clerk uploads but may neither approve nor export.
 */
test.describe('Document Extract Kit UI', () => {
  test('admin uploads a Norma 43 statement, reviews it, approves it and exports it as JSON', async ({ page }) => {
    await login(page, 'admin');
    await upload(page, 'norma43.txt', await sample(page, 'norma43.txt'));

    // Parsed in the uploading request (messenger.enabled false): the review page shows it waiting for review.
    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    const show = page.getByTestId('document-extract-show');
    await expect(show).toHaveAttribute('data-status', 'pending_review');
    const id = page.url().split('/').pop() as string;
    await expect(show).toContainText('norma43');
    await expect(page.getByTestId('document-extract-field').first()).toBeVisible();
    await expect(page.getByTestId('document-extract-preview')).toBeVisible();

    // The list shows it to review; open the review page from there.
    await page.goto('/documents?status=pending_review');
    await expect(page.getByTestId('document-extract-index')).toBeVisible();
    await page.goto(`/documents/${id}`);
    await expect(show).toHaveAttribute('data-status', 'pending_review');

    await page.getByTestId('document-extract-approve').click();
    await expect(page.getByTestId('document-extract-show')).toHaveAttribute('data-status', 'approved');
    await expect(page.getByTestId('document-extract-approve')).toHaveCount(0);

    const exported = await page.request.get('/documents/export/bank_statement.json');
    expect(exported.status()).toBe(200);
    expect(exported.headers()['content-type']).toContain('application/json');
    expect(exported.headers()['content-disposition']).toContain('attachment');
    const json = JSON.parse(await exported.text());
    expect(json.document_type).toBe('bank_statement');
    const document = json.documents.find((d: { id: string }) => d.id === id);
    expect(document).toBeTruthy();
    expect(document.status).toBe('approved');
    expect(document.engine).toBe('norma43');
  });

  test('an upload holding the EICAR test string is refused by the malware scan', async ({ page }) => {
    await login(page, 'admin');
    await upload(page, 'eicar.txt', eicar());
    await expect(page).toHaveURL(/\/documents\/upload$/);
    await expect(page.getByRole('alert')).toContainText('The file was rejected by the malware scanner.');
    await expect(page.getByText('The file was rejected by the malware scanner.')).toHaveCount(1);
  });

  test('the clerk uploads and views but may neither approve nor export', async ({ page }) => {
    await login(page, 'clerk');
    await upload(page, 'statement.ofx', await sample(page, 'statement.ofx'), 'application/x-ofx');
    await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
    await expect(page.getByTestId('document-extract-show')).toHaveAttribute('data-status', 'pending_review');
    await expect(page.getByTestId('document-extract-approve')).toHaveCount(0);

    await page.goto('/documents');
    await expect(page.getByTestId('document-extract-export-bank_statement')).toHaveCount(0);
    expect((await page.request.get('/documents/export/bank_statement.json')).status()).toBe(403);
  });
});
