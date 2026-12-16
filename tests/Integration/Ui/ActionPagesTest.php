<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Ui;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\DecisionType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\ReviewType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\UploadType;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\CleanScanner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Symfony\Component\DomCrawler\Form;

use function dirname;
use function json_decode;

/**
 * The state-changing pages: upload, corrections, approve / reject, link / unlink, exports, stale versions and lock
 * conflicts.
 */
#[CoversClass(DocumentExtractController::class)]
#[CoversClass(UploadType::class)]
#[CoversClass(ReviewType::class)]
#[CoversClass(DecisionType::class)]
final class ActionPagesTest extends UiTestCase
{
    #[Test]
    public function anUploadIsTakenInOnceWithItsRetryKeyAndSubject(): void
    {
        $this->ui();
        $this->login('admin');
        $crawler = $this->get('/document-extract/upload?subject_type=customer&subject_id=7');
        self::assertSame(200, $this->code());
        $form = $this->uploadForm($crawler);
        $key  = self::field($form, 'document_extract_upload[idempotency_key]')->getValue();
        self::assertIsString($key);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $key);
        self::assertSame('customer', self::field($form, 'document_extract_upload[subject_type]')->getValue());

        $this->browser->submit($form);
        self::assertSame(303, $this->code(), $this->body());
        $location = (string) $this->header('Location');
        $this->browser->submit($form);
        self::assertSame($location, $this->header('Location'), 'the same retry key returns the same extraction');

        $store = $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class);
        self::assertSame(1, $store->count(new TenantId('default'), [], null, null));
        $stored = $store->search(new TenantId('default'), [], null, null, 0, 10)[0];
        self::assertStringEndsWith('/' . $stored->id->value, $location);
        self::assertSame('bank_statement', $stored->documentType);
        self::assertSame('admin', $stored->uploadedBy->value);
        self::assertNotNull($stored->idempotencyKey);
        self::assertTrue($stored->hasSubject(new SubjectRef('customer', '7')));
        self::assertNotSame(ExtractionStatus::Queued, $stored->status, 'processed in the request (synchronous queue)');
        self::assertCount(1, $this->audit()->of(AuditEntry::UPLOAD, AuditEntry::OUTCOME_ALLOWED));
    }

    #[Test]
    public function aRefusedUploadIsShownOnTheForm(): void
    {
        $this->ui();
        $this->login('admin');
        $this->service('test.scanner', CleanScanner::class)->verdict = ScanVerdict::Infected;

        $this->browser->submit($this->uploadForm($this->get('/document-extract/upload')));

        self::assertSame(422, $this->code());
        self::assertStringContainsString('nowo-ui', $this->body());
        self::assertCount(1, $this->audit()->of(AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED));
        self::assertSame('infected', $this->audit()->of(AuditEntry::UPLOAD)[0]->reason);
    }

    #[Test]
    public function anUploadForALockedOrHalfSubjectIsRefused(): void
    {
        $this->ui();
        $this->login('admin');

        $this->browser->submit($this->uploadForm($this->get('/document-extract/upload?subject_type=customer&subject_id=locked')));
        self::assertSame(422, $this->code());
        self::assertSame('subject', $this->audit()->of(AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED)[0]->reason);

        $form = $this->uploadForm($this->get('/document-extract/upload'));
        self::field($form, 'document_extract_upload[subject_type]')->setValue('customer');
        $this->browser->submit($form);
        self::assertSame(422, $this->code());
        self::assertCount(1, $this->audit()->of(AuditEntry::UPLOAD), 'the half subject never reaches the intake');
    }

    #[Test]
    public function anUploadWithoutTheCsrfTokenIsRefused(): void
    {
        $this->ui();
        $this->login('admin');

        $this->browser->request('POST', '/document-extract/upload', ['document_extract_upload' => ['document_type' => 'receipt']]);

        self::assertSame(422, $this->code());
        self::assertSame([], $this->audit()->of(AuditEntry::UPLOAD));
    }

    #[Test]
    public function correctionsAreSavedWithTheVersionTheReviewerSaw(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->login('admin');

        $form = $this->reviewForm($this->get('/document-extract/' . self::docId(1)->value));
        self::field($form, 'document_extract_review[number]')->setValue('T-99');
        $this->browser->submit($form);

        self::assertSame(303, $this->code(), $this->body());
        $stored = $this->stored(1);
        self::assertNotNull($stored);
        self::assertSame(2, $stored->version);
        self::assertSame('T-99', $stored->payload['number']);
        self::assertCount(1, $this->audit()->of(AuditEntry::CORRECT));

        // The same (now stale) form again.
        self::field($form, 'document_extract_review[number]')->setValue('T-100');
        $this->browser->submit($form);
        self::assertSame(409, $this->code());
        self::assertSame('DOCX_003', $this->browser->getCrawler()->filter('[data-testid="document-extract-message"]')->attr('data-code'));
        self::assertNull($this->header('X-Conflict-Code'));
    }

    #[Test]
    public function aCorrectionWithoutChangesKeepsTheVersionAndInvalidValuesAreRefused(): void
    {
        $this->ui();
        $payload = ReviewPagesTest::receipt();
        unset($payload['number']);
        $this->seed(1, payload: $payload);
        $this->login('admin');
        $form = $this->reviewForm($this->get('/document-extract/' . self::docId(1)->value));

        $this->browser->submit($form);
        self::assertSame(303, $this->code());
        self::assertSame(1, $this->stored(1)?->version);

        // A path the extracted data does not hold is refused by the review service.
        self::field($form, 'document_extract_review[number]')->setValue('T-5');
        $this->browser->submit($form);
        self::assertSame(422, $this->code());
        self::assertSame(1, $this->stored(1)?->version);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-testid="document-extract-review-form"]'));
        self::assertSame([], $this->audit()->of(AuditEntry::CORRECT));

        $this->browser->request('POST', '/document-extract/' . self::docId(1)->value . '/correct', []);
        self::assertSame(422, $this->code());
    }

    #[Test]
    public function approveAndRejectDecideTheDocument(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->seed(2, payload: ReviewPagesTest::receipt());
        $this->login('admin');

        $this->browser->submit($this->decision($this->get('/document-extract/' . self::docId(1)->value), 'approve'));
        self::assertSame(303, $this->code());
        self::assertSame(ExtractionStatus::Approved, $this->stored(1)?->status);
        self::assertSame('admin', $this->stored(1)->reviewedBy?->value);

        $reject = $this->decision($this->get('/document-extract/' . self::docId(2)->value), 'reject');
        $this->browser->submit($reject);
        self::assertSame(ExtractionStatus::Rejected, $this->stored(2)?->status);
        $this->browser->submit($reject);
        self::assertSame(409, $this->code(), 'a decided document is stale');

        $this->browser->request('POST', '/document-extract/' . self::docId(1)->value . '/approve', []);
        self::assertSame(422, $this->code());
    }

    #[Test]
    public function actionsTheActorMayNotDoAnswerForbidden(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->login('noapprove');
        $crawler = $this->get('/document-extract/' . self::docId(1)->value);
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-approve"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-review-form"]'));

        $this->browser->request('POST', '/document-extract/' . self::docId(1)->value . '/approve', []);
        self::assertSame(403, $this->code());
        $denied = $this->audit()->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED);
        self::assertCount(1, $denied);
        self::assertSame('approve', $denied[0]->reason);
        self::assertSame(self::docId(1)->value, $denied[0]->documentId?->value);
        self::assertSame(ExtractionStatus::PendingReview, $this->stored(1)?->status);

        $this->login('reader');
        $this->browser->request('POST', '/document-extract/' . self::docId(1)->value . '/correct', []);
        self::assertSame(403, $this->code());
    }

    #[Test]
    public function lockConflictsAnswerConflictWithTheirCode(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->login('admin');
        $form = $this->decision($this->get('/document-extract/' . self::docId(1)->value), 'approve');

        $this->writes()->conflict = false;
        $this->browser->submit($form);
        self::assertSame(409, $this->code());
        self::assertSame('CONFLICT_001', $this->header('X-Conflict-Code'));
        self::assertSame('1', $this->header('Retry-After'));
        self::assertSame('CONFLICT_001', $this->browser->getCrawler()->filter('[data-testid="document-extract-message"]')->attr('data-code'));

        $this->writes()->conflict = true;
        $this->browser->submit($form);
        self::assertSame(409, $this->code());
        self::assertSame('CONFLICT_002', $this->header('X-Conflict-Code'));
        self::assertNull($this->header('Retry-After'));
        self::assertSame(ExtractionStatus::PendingReview, $this->stored(1)?->status);
    }

    #[Test]
    public function hostRecordsAreLinkedAndUnlinked(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', '7')]);
        $this->login('admin');

        $form = $this->linkForm($this->get('/document-extract/' . self::docId(1)->value));
        self::field($form, 'document_extract_link[subject_type]')->setValue('customer');
        self::field($form, 'document_extract_link[subject_id]')->setValue('9');
        $this->browser->submit($form);
        self::assertSame(303, $this->code(), $this->body());
        self::assertTrue($this->stored(1)?->hasSubject(new SubjectRef('customer', '9')));

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);
        $unlink  = $crawler->filter('[data-testid="document-extract-unlink"]')->first()->form();
        $this->browser->submit($unlink);
        self::assertSame(303, $this->code());
        self::assertFalse($this->stored(1)?->hasSubject(new SubjectRef('customer', '7')));
        self::assertCount(1, $this->audit()->of(AuditEntry::LINK));
        self::assertCount(1, $this->audit()->of(AuditEntry::UNLINK));
    }

    #[Test]
    public function aRecordTheActorMayNotLinkCannotBeUnlinked(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', 'locked')]);
        $this->login('admin');

        $unlink = $this->get('/document-extract/' . self::docId(1)->value)->filter('[data-testid="document-extract-unlink"]')->first()->form();
        $this->browser->submit($unlink);

        self::assertSame(403, $this->code());
        self::assertTrue($this->stored(1)?->hasSubject(new SubjectRef('customer', 'locked')));
        $denied = $this->audit()->of(AuditEntry::UNLINK);
        self::assertCount(1, $denied);
        self::assertSame(AuditEntry::OUTCOME_DENIED, $denied[0]->outcome);
    }

    #[Test]
    public function aRefusedOrMalformedLinkIsUnprocessable(): void
    {
        $this->ui();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->login('admin');
        $form = $this->linkForm($this->get('/document-extract/' . self::docId(1)->value));

        self::field($form, 'document_extract_link[subject_type]')->setValue('customer');
        self::field($form, 'document_extract_link[subject_id]')->setValue('locked');
        $this->browser->submit($form);
        self::assertSame(422, $this->code());
        self::assertSame('DOCX_004', $this->browser->getCrawler()->filter('[data-testid="document-extract-message"]')->attr('data-code'));

        self::field($form, 'document_extract_link[subject_type]')->setValue('Bad Type');
        self::field($form, 'document_extract_link[subject_id]')->setValue('1');
        $this->browser->submit($form);
        self::assertSame(422, $this->code());

        // Passes the form constraints, refused by the subject value object (control character).
        self::field($form, 'document_extract_link[subject_type]')->setValue('customer');
        self::field($form, 'document_extract_link[subject_id]')->setValue("a\x01b");
        $this->browser->submit($form);
        self::assertSame(422, $this->code());
        self::assertSame([], $this->stored(1)?->subjects);
    }

    #[Test]
    public function exportsStreamTheVisibleApprovedDocumentsAndAreAudited(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('10.00'));
        $this->seed(2, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('20.00'), uploader: 'private');
        $this->seed(3, payload: ReviewPagesTest::receipt('30.00'));
        $this->seed(4, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('40.00'), uploader: 'hidden');
        $this->login('admin');

        $this->get('/document-extract/export/receipt.json');

        self::assertSame(200, $this->code());
        self::assertStringContainsString('attachment;', (string) $this->header('Content-Disposition'));
        self::assertSame('nosniff', $this->header('X-Content-Type-Options'));
        $content = $this->browser->getInternalResponse()->getContent();
        self::assertStringContainsString('10.00', $content);
        self::assertStringNotContainsString('20.00', $content);
        self::assertStringNotContainsString('30.00', $content);
        self::assertStringNotContainsString('40.00', $content, 'export needs View as well as Export');
        self::assertIsArray(json_decode($content, true));
        $exports = $this->audit()->of(AuditEntry::EXPORT);
        self::assertCount(1, $exports);
        self::assertSame(['document_type' => 'receipt', 'format' => 'json', 'table' => 'header', 'count' => 1], $exports[0]->context);

        $this->get('/document-extract/export/receipt.csv?table=lines');
        self::assertSame(200, $this->code());
        self::assertStringContainsString('Coffee', $this->browser->getInternalResponse()->getContent());

        foreach (['/document-extract/export/unknown.json', '/document-extract/export/receipt.xml', '/document-extract/export/receipt.csv?table=movements'] as $path) {
            $this->get($path);
            self::assertSame(404, $this->code(), $path);
        }
    }

    private function uploadForm(Crawler $crawler): Form
    {
        $form = $crawler->filter('form[name="document_extract_upload"]')->form();
        self::field($form, 'document_extract_upload[document_type]')->setValue('bank_statement');
        $file = $form['document_extract_upload[file]'];
        self::assertInstanceOf(FileFormField::class, $file);
        $file->upload(dirname(__DIR__, 2) . '/Fixtures/Files/norma43.txt');

        return $form;
    }

    private function reviewForm(Crawler $crawler): Form
    {
        return $crawler->filter('[data-testid="document-extract-review-form"]')->form();
    }

    private function linkForm(Crawler $crawler): Form
    {
        return $crawler->filter('[data-testid="document-extract-link-form"]')->form();
    }

    private function decision(Crawler $crawler, string $decision): Form
    {
        return $crawler->filter('[data-testid="document-extract-' . $decision . '"]')->form();
    }

    /**
     * One text or choice field of a form.
     */
    private static function field(Form $form, string $name): InputFormField|ChoiceFormField
    {
        $field = $form[$name];
        self::assertTrue($field instanceof InputFormField || $field instanceof ChoiceFormField, $name);

        return $field;
    }
}
