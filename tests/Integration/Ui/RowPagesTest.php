<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Ui;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\RowType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Form;

use function array_fill;
use function str_repeat;

/**
 * Corrections of rows on the review page (0.2): the paged row tables, the add / edit / remove openers of the deferred
 * row dialog (REQ-UI-001 modals rule 8), the full pages behind them, the version the reviewer saw, tenant and
 * permission checks on every row, refusals and the audit.
 */
#[CoversClass(DocumentExtractController::class)]
#[CoversClass(RowType::class)]
final class RowPagesTest extends UiTestCase
{
    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];

    /**
     * An invoice with two lines (subtotal 15.00).
     *
     * @return array<string, mixed>
     */
    public static function invoice(): array
    {
        return (new InvoiceType())->normalise([
            'number'   => 'F-1', 'issue_date' => '2026-11-20', 'currency' => 'EUR',
            'lines'    => [['description' => 'Work', 'quantity' => '1', 'unit_price' => '10.00', 'amount' => '10.00'], ['description' => 'Travel', 'quantity' => '1', 'unit_price' => '5.00', 'amount' => '5.00']],
            'subtotal' => '15.00', 'tax_total' => '0.00', 'total' => '15.00',
        ]);
    }

    #[Test]
    public function theReviewPageShowsEachRowListWithTheOpenersOfTheRowDialog(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        $crawler = $this->get('/document-extract/' . $id);

        self::assertSame(200, $this->code());
        $lines = $crawler->filter('[data-testid="document-extract-rows"][data-collection="lines"]');
        self::assertCount(1, $lines);
        self::assertSame('2', $lines->attr('data-total'));
        self::assertCount(2, $lines->filter('[data-testid="document-extract-row"]'));
        self::assertSame('Travel', trim($lines->filter('[data-path="lines.1.description"]')->text()));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-rows"][data-collection="taxes"] [data-testid="document-extract-rows-empty"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-field"][data-path^="lines."]'), 'rows are not repeated in the field table');
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-field"][data-path="number"]'));

        $edit = $lines->filter('[data-testid="document-extract-row-edit"]')->eq(1);
        self::assertSame('/document-extract/' . $id . '/rows/lines/1/edit?version=1', $edit->attr('href'));
        self::assertSame(DocumentExtractController::ROW_DIALOG, $edit->attr('data-nowo-ui-dialog-open'));
        self::assertSame($edit->attr('href'), $edit->attr('data-nowo-ui-dialog-src'));
        self::assertSame('Edit row 2 of Lines', $edit->attr('data-nowo-ui-dialog-title'));
        self::assertSame('/document-extract/' . $id . '/rows/lines/0/remove?version=1', $lines->filter('[data-testid="document-extract-row-remove"]')->attr('href'));
        self::assertSame('/document-extract/' . $id . '/rows/lines/add?version=1', $lines->filter('[data-testid="document-extract-row-add"]')->attr('href'));
        $dialog = $crawler->filter('dialog[data-testid="document-extract-row-dialog"]');
        self::assertCount(1, $dialog, 'one deferred dialog shell for every row opener');
        self::assertSame(DocumentExtractController::ROW_DIALOG, $dialog->attr('id'));
        self::assertStringContainsString('reload the page', (string) $dialog->attr('data-nowo-ui-remote-form-error'));
    }

    #[Test]
    public function aDecidedDocumentShowsItsRowsWithoutOpeners(): void
    {
        $this->ui();
        $this->seed(1, ExtractionStatus::Approved, type: 'invoice', payload: self::invoice());
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);

        self::assertCount(2, $crawler->filter('[data-testid="document-extract-row"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-row-edit"], [data-testid="document-extract-row-remove"], [data-testid="document-extract-row-add"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-row-dialog"]'));
    }

    #[Test]
    public function aFullListHasNoAddOpener(): void
    {
        $this->ui();
        $payload          = self::invoice();
        $payload['taxes'] = array_fill(0, 20, ['rate' => '21', 'base' => '1.00', 'amount' => '0.21']);
        $this->seed(1, type: 'invoice', payload: $payload);
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);

        self::assertCount(0, $crawler->filter('[data-collection="taxes"] [data-testid="document-extract-row-add"]'));
        self::assertCount(1, $crawler->filter('[data-collection="lines"] [data-testid="document-extract-row-add"]'));
    }

    #[Test]
    public function longStatementsArePaged(): void
    {
        $this->ui(['ui' => ['per_page' => 5]]);
        $movements = [];
        for ($i = 1; $i <= 12; ++$i) {
            $movements[] = ['date' => '2026-11-01', 'amount' => '1.00', 'description' => 'M' . $i];
        }
        $this->seed(1, type: 'bank_statement', payload: (new BankStatementType())->normalise(['opening_balance' => '0.00', 'closing_balance' => '12.00', 'movements' => $movements]));
        $this->login('admin');
        $id = self::docId(1)->value;

        $first = $this->get('/document-extract/' . $id);
        self::assertCount(5, $first->filter('[data-testid="document-extract-row"]'));
        self::assertSame('/document-extract/' . $id . '?movements_page=2#document-extract-rows-movements', $first->filter('[data-testid="document-extract-rows-next"]')->attr('href'));

        $last = $this->get('/document-extract/' . $id . '?movements_page=99');
        $rows = $last->filter('[data-testid="document-extract-row"]');
        self::assertCount(2, $rows, 'a page past the end shows the last page');
        self::assertSame('10', $rows->first()->attr('data-index'));
        self::assertSame('M12', trim($last->filter('[data-path="movements.11.description"]')->text()));
        self::assertCount(0, $last->filter('[data-testid="document-extract-rows-next"]'));
        self::assertCount(1, $last->filter('[data-testid="document-extract-rows-pager"] a[rel="prev"]'));
    }

    #[Test]
    public function aRowIsAddedOnTheFullPage(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        $crawler = $this->get('/document-extract/' . $id . '/rows/lines/add?version=1');
        self::assertSame(200, $this->code());
        self::assertStringContainsString('<html', $this->body());
        self::assertStringContainsString('X-Nowo-Dialog', (string) $this->header('Vary'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-form"][data-mode="add"][data-collection="lines"]'));
        $form = $this->rowForm($crawler);
        self::assertSame('3', $crawler->filter('input[name="document_extract_row[position]"]')->attr('max'));

        $this->browser->submit($form, ['document_extract_row[field_description]' => 'Parking', 'document_extract_row[field_amount]' => '2.50', 'document_extract_row[position]' => '1']);

        self::assertSame(303, $this->code(), $this->body());
        self::assertSame('/document-extract/' . $id . '?lines_page=1', $this->header('Location'));
        $stored = $this->stored(1);
        self::assertNotNull($stored);
        self::assertSame(2, $stored->version);
        $lines = $this->rowsOf(1);
        self::assertCount(3, $lines);
        self::assertSame('Parking', $lines[0]['description']);
        self::assertSame('2.50', $lines[0]['amount']);
        $audit = $this->audit()->of(AuditEntry::CORRECT);
        self::assertCount(1, $audit);
        self::assertSame(['collection' => 'lines', 'rows_added' => 1, 'rows_removed' => 0, 'rows_changed' => 0], $audit[0]->context);
    }

    #[Test]
    public function aRowIsAddedInTheDeferredDialog(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        $fragment = $this->browser->request('GET', '/document-extract/' . $id . '/rows/taxes/add?version=1', server: self::DIALOG);
        self::assertSame(200, $this->code());
        self::assertStringNotContainsString('<html', $this->body(), 'a fragment, not a document');
        self::assertCount(1, $fragment->filter('[data-nowo-ui-dialog-actions] [data-nowo-ui-dialog-close]'));
        self::assertNotEmpty($fragment->filter('input[name="document_extract_row[_token]"]')->attr('value'));
        self::assertSame('Tax rate', trim($fragment->filter('label[for="document_extract_row_field_rate"]')->text()));

        $this->browser->submit($this->rowForm($fragment), ['document_extract_row[field_rate]' => '21', 'document_extract_row[field_base]' => '15.00', 'document_extract_row[field_amount]' => '3.15'], self::DIALOG);

        self::assertSame(204, $this->code(), $this->body());
        self::assertSame('/document-extract/' . $id . '?taxes_page=1', $this->header('X-Nowo-Redirect'));
        self::assertSame([['rate' => '21.00', 'base' => '15.00', 'amount' => '3.15']], $this->rowsOf(1, 'taxes'));
    }

    #[Test]
    public function aRowIsChangedAndMovedInTheDialog(): void
    {
        $this->ui(['ui' => ['per_page' => 5]]);
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        $fragment = $this->browser->request('GET', '/document-extract/' . $id . '/rows/lines/1/edit', server: self::DIALOG);
        self::assertSame(200, $this->code());
        $form = $this->rowForm($fragment);
        self::assertSame('Travel', self::value($form, 'document_extract_row[field_description]'));
        self::assertSame('2', $fragment->filter('input[name="document_extract_row[position]"]')->attr('max'));

        $this->browser->submit($form, ['document_extract_row[field_description]' => 'Train', 'document_extract_row[position]' => '1'], self::DIALOG);

        self::assertSame(204, $this->code(), $this->body());
        self::assertSame('/document-extract/' . $id . '?lines_page=1', $this->header('X-Nowo-Redirect'));
        $lines = $this->rowsOf(1);
        self::assertSame('Train', $lines[0]['description']);
        self::assertSame('Work', $lines[1]['description']);
        self::assertSame(['collection' => 'lines', 'rows_added' => 0, 'rows_removed' => 0, 'rows_changed' => 1], $this->audit()->of(AuditEntry::CORRECT)[0]->context);
    }

    #[Test]
    public function anEditWithoutChangesKeepsTheVersion(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');

        $this->browser->submit($this->rowForm($this->get('/document-extract/' . self::docId(1)->value . '/rows/lines/0/edit')));

        self::assertSame(303, $this->code());
        self::assertSame(1, $this->stored(1)?->version);
        self::assertSame([], $this->audit()->of(AuditEntry::CORRECT));
    }

    #[Test]
    public function aRowIsRemovedAfterAConfirmThatNamesIt(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        $fragment = $this->browser->request('GET', '/document-extract/' . $id . '/rows/lines/0/remove?version=1', server: self::DIALOG);
        self::assertSame(200, $this->code());
        self::assertCount(1, $fragment->filter('[data-testid="document-extract-row-form"][data-mode="remove"]'));
        self::assertStringContainsString('Work', $fragment->filter('[data-testid="document-extract-row-summary"]')->text());
        self::assertStringContainsString('btn', (string) $fragment->filter('[data-testid="document-extract-row-submit"]')->attr('class'));

        $form = $fragment->filter('form[name="document_extract_row_remove"]')->form();
        $this->browser->submit($form, [], self::DIALOG);

        self::assertSame(204, $this->code(), $this->body());
        self::assertCount(1, $this->rowsOf(1));
        self::assertSame('Travel', $this->rowsOf(1)[0]['description']);
        self::assertSame(['collection' => 'lines', 'rows_added' => 0, 'rows_removed' => 1, 'rows_changed' => 0], $this->audit()->of(AuditEntry::CORRECT)[0]->context);

        $page = $this->get('/document-extract/' . $id . '/rows/lines/0/remove');
        self::assertSame(200, $this->code());
        self::assertCount(1, $page->filter('[data-testid="document-extract-row-summary"]'), 'the full page names the row too');
    }

    #[Test]
    public function aRowFormOpenedOnAnOlderVersionIsStale(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id     = self::docId(1)->value;
        $edit   = $this->rowForm($this->get('/document-extract/' . $id . '/rows/lines/1/edit?version=1'));
        $remove = $this->get('/document-extract/' . $id . '/rows/lines/0/remove?version=1')->filter('form[name="document_extract_row_remove"]')->form();

        // Another reviewer removes the first line: the second line is now the first.
        $this->browser->submit($remove);
        self::assertSame(303, $this->code());

        $this->get('/document-extract/' . $id . '/rows/lines/0/edit?version=1');
        self::assertSame(409, $this->code(), 'an opener of the older page is stale');
        self::assertSame('DOCX_003', $this->browser->getCrawler()->filter('[data-testid="document-extract-message"]')->attr('data-code'));

        $this->browser->submit($edit, ['document_extract_row[field_description]' => 'Overwritten']);
        self::assertSame(409, $this->code(), 'the form names the version it was opened on');
        self::assertSame('Travel', $this->rowsOf(1)[0]['description']);

        // The form carries the version even when the action URL does not.
        $fresh = $this->rowForm($this->get('/document-extract/' . $id . '/rows/lines/0/edit'));
        $this->browser->request('POST', '/document-extract/' . $id . '/rows/lines/0/edit', ['document_extract_row' => ['version' => '1', 'field_description' => 'X', '_token' => self::value($fresh, 'document_extract_row[_token]')]]);
        self::assertSame(409, $this->code());
        self::assertSame(2, $this->stored(1)?->version);
    }

    #[Test]
    public function rowsOfADecidedDocumentCannotBeChanged(): void
    {
        $this->ui();
        $this->seed(1, ExtractionStatus::Approved, type: 'invoice', payload: self::invoice());
        $this->login('admin');

        $this->get('/document-extract/' . self::docId(1)->value . '/rows/lines/0/edit');

        self::assertSame(409, $this->code());
    }

    #[Test]
    public function rowsOfAnotherTenantOrMissingRowsAndListsAreNotFound(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->seed(2, type: 'invoice', payload: self::invoice(), tenant: 'other');
        $this->seed(3, payload: ReviewPagesTest::receipt());
        $this->login('admin');

        foreach ([
            '/document-extract/' . self::docId(2)->value . '/rows/lines/0/edit',
            '/document-extract/' . self::docId(2)->value . '/rows/lines/add',
            '/document-extract/' . self::docId(1)->value . '/rows/lines/2/edit',
            '/document-extract/' . self::docId(1)->value . '/rows/lines/7/remove',
            '/document-extract/' . self::docId(1)->value . '/rows/movements/add',
            '/document-extract/' . self::docId(1)->value . '/rows/lines/01/edit',
            '/document-extract/' . self::docId(3)->value . '/rows/movements/0/edit',
        ] as $path) {
            $this->get($path);
            self::assertSame(404, $this->code(), $path);
        }
        $this->browser->request('POST', '/document-extract/' . self::docId(2)->value . '/rows/lines/0/remove', ['document_extract_row_remove' => ['version' => '1']]);
        self::assertSame(404, $this->code());
        self::assertCount(2, $this->rowsOf(2));
    }

    #[Test]
    public function aReaderMayNotOpenOrSubmitRowForms(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('reader');
        $id = self::docId(1)->value;

        $crawler = $this->get('/document-extract/' . $id);
        self::assertSame(200, $this->code());
        self::assertCount(2, $crawler->filter('[data-testid="document-extract-row"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-row-edit"], [data-testid="document-extract-row-dialog"]'));

        $this->get('/document-extract/' . $id . '/rows/lines/0/edit');
        self::assertSame(403, $this->code());
        $this->browser->request('POST', '/document-extract/' . $id . '/rows/lines/0/remove', [], server: self::DIALOG);
        self::assertSame(403, $this->code());
        self::assertCount(2, $this->rowsOf(1));
    }

    #[Test]
    public function refusedRowsAreShownInTheDialogWith422(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());
        $this->login('admin');
        $id = self::docId(1)->value;

        // Nothing typed: the service refuses an empty row (root error of the form).
        $empty = $this->browser->submit($this->rowForm($this->browser->request('GET', '/document-extract/' . $id . '/rows/lines/add', server: self::DIALOG)), [], self::DIALOG);
        self::assertSame(422, $this->code());
        self::assertNull($this->header('X-Nowo-Redirect'));
        self::assertStringNotContainsString('<html', $this->body());
        self::assertStringContainsString('The corrected data is not valid.', $empty->filter('[role="alert"]')->text());

        // A value over the length limit and a position past the end: field errors.
        $this->browser->submit($this->rowForm($this->browser->request('GET', '/document-extract/' . $id . '/rows/lines/0/edit', server: self::DIALOG)), ['document_extract_row[field_description]' => str_repeat('x', 501), 'document_extract_row[position]' => '3'], self::DIALOG);
        self::assertSame(422, $this->code());
        self::assertSame(1, $this->stored(1)?->version);

        // No CSRF token.
        $this->browser->request('POST', '/document-extract/' . $id . '/rows/lines/0/remove', ['document_extract_row_remove' => ['version' => '1']], server: self::DIALOG);
        self::assertSame(422, $this->code());
        self::assertCount(2, $this->rowsOf(1));
        self::assertSame([], $this->audit()->of(AuditEntry::CORRECT));
    }

    #[Test]
    public function theDialogHeaderIsNeverASecuritySignal(): void
    {
        $this->ui();
        $this->seed(1, type: 'invoice', payload: self::invoice());

        $this->browser->request('GET', '/document-extract/' . self::docId(1)->value . '/rows/lines/add', server: self::DIALOG);

        self::assertNotSame(200, $this->code(), 'no user: the firewall still answers');
        self::assertCount(2, $this->rowsOf(1));
    }

    /**
     * The stored rows of a list of an extraction.
     *
     * @return list<array<array-key, mixed>>
     */
    private function rowsOf(int $number, string $collection = 'lines'): array
    {
        $rows = $this->stored($number)?->payload[$collection] ?? [];
        self::assertIsArray($rows);
        $out = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The value of a form field.
     */
    private static function value(Form $form, string $name): mixed
    {
        $field = $form->get($name);
        self::assertInstanceOf(FormField::class, $field);

        return $field->getValue();
    }

    /**
     * The row form of a page or fragment.
     */
    private function rowForm(Crawler $crawler): Form
    {
        return $crawler->filter('form[name="document_extract_row"]')->form();
    }
}
