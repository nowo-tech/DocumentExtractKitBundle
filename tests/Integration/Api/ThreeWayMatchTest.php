<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Api;

use Nowo\DocumentExtractKitBundle\Application\ApiDocumentPresenter;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ThreeWayMatchStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\ReviewPagesTest;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

use function array_column;

/**
 * The three-way match on the review page and in the REST API (0.2.1, S8): proposals are tenant-scoped and only those
 * whose other document the viewer may see are shown; a reviewer confirms or rejects them; nothing is approved.
 */
#[CoversClass(DocumentExtractApiController::class)]
#[CoversClass(DocumentExtractController::class)]
#[CoversClass(ApiDocumentPresenter::class)]
final class ThreeWayMatchTest extends ApiTestCase
{
    private const ON = ['three_way_match' => ['enabled' => true, 'key_secret' => 'test-order-key-test-order-key-test-order-key-']];

    private const ACCESS = ['security' => ['access_checker' => 'test.access_checker']];

    #[Test]
    public function theApiListsTheVisibleProposalsOfADocument(): void
    {
        $this->api(self::ON);
        $this->group();

        $this->send('GET', '/documents/' . self::docId(2)->value . '/matches');
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame('"v1"', $this->header('ETag'));
        $data = $this->data();
        self::assertSame([self::docId(2)->value, 1], [$data['id'], $data['version']]);
        self::assertIsArray($data['matches']);
        self::assertCount(1, $data['matches'], 'the delivery note of `private` is not shown');
        self::assertSame([
            'related_id'   => self::docId(1)->value,
            'related_type' => 'purchase_order',
            'decision'     => 'proposed',
            'decided_at'   => null,
            'issues'       => [['code' => 'quantity_mismatch', 'line' => 0, 'related_line' => 0]],
        ], $data['matches'][0]);

        $this->send('GET', '/documents/' . self::docId(2)->value . '/matches', 'private');
        $data = $this->data();
        self::assertIsArray($data['matches']);
        self::assertSame(['purchase_order', 'delivery_note'], array_column($data['matches'], 'related_type'));

        $this->send('GET', '/documents/' . self::docId(4)->value . '/matches');
        $this->assertProblem(404, 'DOCX_002');
        $this->send('GET', '/documents/' . self::docId(3)->value . '/matches');
        $this->assertProblem(404, 'DOCX_002');
    }

    #[Test]
    public function aReviewerAnswersAProposalThroughTheApi(): void
    {
        $this->api(self::ON);
        $this->group();
        $path = '/documents/' . self::docId(2)->value . '/matches/';

        $this->send('POST', $path . self::docId(1)->value . '/confirm');
        $this->assertProblem(428, 'precondition_required');
        $this->send('POST', $path . self::docId(1)->value . '/confirm', server: ['HTTP_IF_MATCH' => '"v7"']);
        $this->assertProblem(409, 'DOCX_003');
        $this->send('POST', $path . self::docId(1)->value . '/confirm', 'reader', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(403, 'DOCX_008');
        $this->send('POST', $path . self::docId(3)->value . '/confirm', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(404, 'DOCX_002');
        $this->send('POST', $path . self::docId(5)->value . '/confirm', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(404, 'DOCX_002');
        $this->send('POST', $path . self::docId(4)->value . '/confirm', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(404, 'DOCX_002');

        $this->send('POST', $path . self::docId(1)->value . '/reject', server: ['HTTP_IF_MATCH' => '"v1"']);
        self::assertSame(200, $this->code(), $this->body());
        $data  = $this->data();
        $first = Dig::at($data, 'matches', 0);
        self::assertIsArray($first);
        self::assertSame('rejected', $first['decision'] ?? null);
        self::assertIsString($first['decided_at'] ?? null);
        $stored = $this->stored(2);
        self::assertNotNull($stored);
        self::assertSame([ExtractionStatus::PendingReview, 1], [$stored->status, $stored->version], 'nothing is approved; the version is not raised');
        self::assertSame(['related_id' => self::docId(1)->value, 'decision' => 'rejected'], $this->audit()->of(AuditEntry::MATCH)[0]->context ?? null);
    }

    #[Test]
    public function aCorrectionOfTheOrderNumberMatchesTheInvoice(): void
    {
        $this->api(self::ON);
        $this->group(refresh: false);
        $matches = $this->service(ThreeWayMatchStoreInterface::class, ThreeWayMatchStoreInterface::class);
        $tenant  = new TenantId('default');
        $this->sendJson('PATCH', '/documents/' . self::docId(1)->value, ['fields' => ['number' => 'PO-1']], '"v1"');
        self::assertSame(200, $this->code(), $this->body());
        self::assertNotNull($matches->orderKeyOf($tenant, self::docId(1)), 'the review refreshes the order');

        $this->sendJson('PATCH', '/documents/' . self::docId(2)->value, ['fields' => ['order_number' => 'po-1']], '"v1"');
        self::assertSame(200, $this->code(), $this->body());
        self::assertNotNull($matches->find($tenant, self::docId(1), self::docId(2)), 'proposed after the correction');

        $this->sendJson('PATCH', '/documents/' . self::docId(2)->value, ['fields' => ['order_number' => 'PO-2']], '"v2"');
        self::assertNull($matches->find($tenant, self::docId(1), self::docId(2)), 'another order: no longer proposed');
    }

    #[Test]
    public function offTheApiListsNothingAndRefusesAnswers(): void
    {
        $this->api();
        $this->group(refresh: false);

        $this->send('GET', '/documents/' . self::docId(2)->value . '/matches');
        self::assertSame(200, $this->code());
        self::assertSame([], $this->data()['matches']);
        $this->send('POST', '/documents/' . self::docId(2)->value . '/matches/' . self::docId(1)->value . '/confirm', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(404, 'DOCX_002');
    }

    #[Test]
    public function theReviewPageShowsTheProposalsAndTheirForms(): void
    {
        $this->ui(self::ON + self::ACCESS);
        $this->group();
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(2)->value);
        self::assertSame(200, $this->code(), $this->body());
        $items = $crawler->filter('[data-testid="document-extract-match"]');
        self::assertCount(1, $items, 'the hidden delivery note is left out');
        self::assertSame(self::docId(1)->value, $items->attr('data-related'));
        self::assertSame('proposed', $items->attr('data-decision'));
        self::assertStringContainsString('Purchase order', $items->text());
        self::assertSame('Quantities do not agree — line 1 — line 1 of the other document', $items->filter('[data-testid="document-extract-match-issue"]')->text());

        $this->browser->submit($items->filter('[data-testid="document-extract-match-confirm"]')->form());
        self::assertSame(303, $this->code(), $this->body());
        self::assertSame('/document-extract/' . self::docId(2)->value, $this->header('Location'));
        $match = $this->service(ThreeWayMatchStoreInterface::class, ThreeWayMatchStoreInterface::class)->find(new TenantId('default'), self::docId(1), self::docId(2));
        self::assertSame(MatchDecision::Confirmed, $match?->decision);

        $crawler = $this->get('/document-extract/' . self::docId(2)->value);
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-match-confirm"]'), 'already confirmed');
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-match-reject"]'));

        // The order and the delivery note agree: no issue.
        $this->login('private');
        $crawler = $this->get('/document-extract/' . self::docId(3)->value);
        self::assertCount(2, $crawler->filter('[data-testid="document-extract-match"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-match-clean"]'));

        // A reader sees the proposals without forms; a bad token answers the page again.
        $this->login('reader');
        $crawler = $this->get('/document-extract/' . self::docId(1)->value);
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-match"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-match-reject"]'));
        $this->login('admin');
        $this->browser->request('POST', '/document-extract/' . self::docId(2)->value . '/matches/' . self::docId(1)->value . '/reject', ['document_extract_decision' => ['version' => '1', '_token' => 'bad']]);
        self::assertSame(422, $this->code());
        $this->browser->request('POST', '/document-extract/' . self::docId(2)->value . '/matches/' . self::docId(3)->value . '/reject', ['document_extract_decision' => ['version' => '1']]);
        self::assertSame(404, $this->code());
    }

    #[Test]
    public function offThePageShowsNoProposals(): void
    {
        $this->ui();
        $this->group(refresh: false);
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(2)->value);
        self::assertSame(200, $this->code());
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-matches"]'));
        $this->browser->request('POST', '/document-extract/' . self::docId(2)->value . '/matches/' . self::docId(1)->value . '/reject', ['document_extract_decision' => ['version' => '1']]);
        self::assertSame(404, $this->code());
    }

    /**
     * Order 1 and invoice 2 of `admin`, delivery note 3 of `private`, an invoice of another tenant (4) and a receipt (5).
     */
    private function group(bool $refresh = true): void
    {
        $supplier = ['name' => 'Acme', 'tax_id' => 'B12345674'];
        $docs     = [
            $this->seed(1, type: 'purchase_order', payload: (new PurchaseOrderType())->normalise(['number' => 'PO-1', 'issue_date' => '2026-01-02', 'currency' => 'EUR', 'supplier' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '2', 'unit_price' => '1.00', 'amount' => '2.00']]])),
            $this->seed(2, type: 'invoice', payload: (new InvoiceType())->normalise(['number' => 'F-1', 'issue_date' => '2026-01-05', 'currency' => 'EUR', 'order_number' => 'PO-1', 'issuer' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '3', 'unit_price' => '1.00', 'amount' => '3.00']]])),
            $this->seed(3, type: 'delivery_note', payload: (new DeliveryNoteType())->normalise(['number' => 'DN-1', 'order_number' => 'PO 1', 'delivery_date' => '2026-01-04', 'supplier' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '2']]]), uploader: 'private'),
            $this->seed(4, type: 'invoice', payload: (new InvoiceType())->normalise(['number' => 'F-9', 'order_number' => 'PO-1', 'issuer' => $supplier]), tenant: 'other'),
            $this->seed(5, payload: ReviewPagesTest::receipt()),
        ];
        if ($refresh) {
            $matcher = $this->service(ThreeWayMatcher::class, ThreeWayMatcher::class);
            foreach ($docs as $doc) {
                $matcher->refresh($doc);
            }
        }
    }
}
