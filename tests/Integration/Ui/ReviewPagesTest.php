<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The list, review and source pages: filters, visibility, party candidates, subjects, duplicates, source headers.
 */
#[CoversClass(DocumentExtractController::class)]
#[CoversClass(DocumentExtractGuard::class)]
final class ReviewPagesTest extends UiTestCase
{
    /**
     * A normalised receipt payload.
     *
     * @return array<string, mixed>
     */
    public static function receipt(string $total = '12.10'): array
    {
        return (new ReceiptType())->normalise([
            'merchant' => ['name' => 'Corner Shop', 'tax_id' => 'B12345674'],
            'number'   => 'T-1',
            'date'     => '2026-11-20',
            'currency' => 'EUR',
            'total'    => $total,
            'lines'    => [['description' => 'Coffee', 'quantity' => '1', 'amount' => $total]],
        ]);
    }

    #[Test]
    public function theListShowsTheTenantsDocumentsWithStatusFilters(): void
    {
        $this->ui();
        $this->seed(1, payload: self::receipt());
        $this->seed(2, ExtractionStatus::Approved, payload: self::receipt());
        $this->seed(3, tenant: 'other');
        $this->login('admin');

        $crawler = $this->get('/document-extract');

        self::assertSame(200, $this->code());
        self::assertStringContainsString('no-store', (string) $this->header('Cache-Control'));
        self::assertCount(2, $crawler->filter('[data-testid="document-extract-row-link"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-upload-open"]'));
        // REQ-UI-001 modals rule 8: the opener is a plain link to the upload page that opens the deferred dialog.
        $opener = $crawler->filter('[data-testid="document-extract-upload-open"]');
        self::assertSame('/document-extract/upload', $opener->attr('href'));
        self::assertSame('document-extract-upload-dialog', $opener->attr('data-nowo-ui-dialog-open'));
        self::assertSame('/document-extract/upload', $opener->attr('data-nowo-ui-dialog-src'));
        self::assertNotNull($opener->attr('data-nowo-ui-dialog-form'));
        self::assertCount(1, $crawler->filter('dialog#document-extract-upload-dialog'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-export-receipt"]'));
        self::assertCount(7, $crawler->filter('[data-testid^="document-extract-filter-"]'));

        $crawler = $this->get('/document-extract?status=approved');
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-status"]'));
        self::assertSame('approved', $crawler->filter('[data-testid="document-extract-row-status"]')->attr('data-status'));
        self::assertSame('page', $crawler->filter('[data-testid="document-extract-filter-approved"]')->attr('aria-current'));
    }

    #[Test]
    public function theListPagesAndFiltersBySubject(): void
    {
        $this->ui(['ui' => ['per_page' => 5]]);
        for ($i = 1; $i <= 6; ++$i) {
            $this->seed($i, subjects: $i === 6 ? [new SubjectRef('customer', '7')] : []);
        }
        $this->login('admin');

        $crawler = $this->get('/document-extract');
        self::assertCount(5, $crawler->filter('[data-testid="document-extract-row-link"]'));
        self::assertCount(1, $crawler->filter('a[rel="next"]'));
        self::assertCount(0, $crawler->filter('a[rel="prev"]'));

        $crawler = $this->get('/document-extract?page=2&status=pending_review');
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-link"]'));
        self::assertStringContainsString('status=pending_review', (string) $crawler->filter('a[rel="prev"]')->attr('href'));

        $crawler = $this->get('/document-extract?subject_type=customer&subject_id=7');
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-link"]'));
        self::assertStringContainsString('subject_type=customer', (string) $crawler->filter('[data-testid="document-extract-upload-open"]')->attr('href'));

        // A malformed subject is ignored.
        $crawler = $this->get('/document-extract?subject_type=customer');
        self::assertCount(5, $crawler->filter('[data-testid="document-extract-row-link"]'));
    }

    #[Test]
    public function theListHidesDocumentsTheActorMayNotView(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1);
        $this->seed(2, uploader: 'private');
        $this->login('admin');

        $crawler = $this->get('/document-extract');

        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-link"]'));
        self::assertStringContainsString(self::docId(1)->value, (string) $crawler->filter('[data-testid="document-extract-row-link"]')->attr('href'));
    }

    #[Test]
    public function viewersWithoutTheReviewRoleSeeNoReviewControls(): void
    {
        $this->ui(['security' => ['access_roles' => ['ROLE_ADMIN', 'ROLE_VIEWER']]]);
        $this->seed(1, payload: self::receipt(), subjects: [new SubjectRef('customer', '7')]);
        $this->login('viewer', 'ROLE_VIEWER');

        $crawler = $this->get('/document-extract');
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-export-receipt"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-upload-open"]'));

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);
        self::assertSame(200, $this->code());
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-review-form"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-approve"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-link-form"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-unlink"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-subject"]'));
    }

    #[Test]
    public function anonymousVisitorsMeetTheEntryPointAndUsersWithoutARoleAreDenied(): void
    {
        $this->ui();

        $this->get('/document-extract');
        self::assertSame(401, $this->code());

        $this->login('nobody', 'ROLE_USER');
        $this->get('/document-extract');
        self::assertSame(403, $this->code());
        $denied = $this->audit()->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED);
        self::assertCount(1, $denied);
        self::assertSame('nobody', $denied[0]->actor->value);
        self::assertSame('view', $denied[0]->reason);
    }

    #[Test]
    public function aSplitFileLinksToTheOtherAccountsTheViewerMaySee(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1, type: 'bank_statement', extra: ['splitGroup' => self::docId(1), 'splitPart' => 1]);
        $this->seed(2, type: 'bank_statement', extra: ['splitGroup' => self::docId(1), 'splitPart' => 2]);
        $this->seed(3, type: 'bank_statement', uploader: 'hidden', extra: ['splitGroup' => self::docId(1), 'splitPart' => 3]);
        $this->seed(4, type: 'bank_statement', tenant: 'other', extra: ['splitGroup' => self::docId(1), 'splitPart' => 4]);
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);

        self::assertSame(200, $this->code(), $this->body());
        self::assertStringContainsString(self::docId(2)->value, (string) $crawler->filter('[data-testid="document-extract-split-2"] a')->attr('href'));
        self::assertStringContainsString('Account 2', $crawler->filter('[data-testid="document-extract-split-2"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-split-3"]'), 'a part the viewer may not see is not listed');
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-split-4"]'), 'another tenant never shows');
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-split-1"]'), 'the page itself is not listed');

        $second = $this->get('/document-extract/' . self::docId(2)->value);
        self::assertStringContainsString(self::docId(1)->value, (string) $second->filter('[data-testid="document-extract-split-1"] a')->attr('href'));
    }

    #[Test]
    public function theReviewPageShowsFieldsIssuesCandidatesAndSubjects(): void
    {
        $this->ui();
        $this->seed(1, payload: self::receipt(), subjects: [new SubjectRef('customer', '7'), new SubjectRef('customer', 'hidden')], extra: [
            'engine'          => 'pdf_text',
            'model'           => 'v1',
            'confidence'      => 0.9,
            'issues'          => [new Issue('FIELD_MISSING', 'total', Severity::Error), new Issue('TAX_ID_INVALID', '', Severity::Warning)],
            'fieldConfidence' => ['total' => 0.95, 'date' => 0.7, 'number' => 0.3],
            'partyMatches'    => ['merchant' => [new PartyMatch(new SubjectRef('supplier', '3'), 0.98, PartyMatch::TAX_ID_EXACT), new PartyMatch(new SubjectRef('supplier', 'hidden'), 0.5, PartyMatch::NAME_SIMILAR)], 'customer' => [new PartyMatch(new SubjectRef('secret', '1'), 0.9, PartyMatch::EMAIL_EXACT)]],
            'duplicateOf'     => self::docId(9),
        ]);
        $this->seed(9);
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);

        self::assertSame(200, $this->code(), $this->body());
        $page = $crawler->filter('[data-testid="document-extract-show"]');
        self::assertSame('pending_review', $page->attr('data-status'));
        self::assertSame('1', $page->attr('data-version'));
        self::assertCount(2, $crawler->filter('[data-testid="document-extract-issue"]'));
        self::assertStringContainsString(self::docId(9)->value, (string) $crawler->filter('[data-testid="document-extract-duplicate"] a')->attr('href'));
        $match = $crawler->filter('[data-testid="document-extract-match-merchant"]')->text();
        self::assertStringContainsString('Customer 3', $match);
        self::assertStringNotContainsString('hidden', $match);
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-match-customer"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-subject"]'));
        self::assertStringContainsString('Customer 7', $crawler->filter('[data-testid="document-extract-subject"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-unlink"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-link-form"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-review-form"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-approve"]'));
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-reject"]'));
        self::assertGreaterThan(3, $crawler->filter('[data-testid="document-extract-field"]')->count());
        self::assertCount(1, $crawler->filter('iframe'));
    }

    #[Test]
    public function anEarlierUploadTheViewerMayNotSeeIsNotRevealed(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(9, uploader: 'private');
        $this->seed(1, payload: self::receipt(), extra: ['duplicateOf' => self::docId(9)]);
        $this->seed(2, payload: self::receipt(), extra: ['duplicateOf' => self::docId(8)]);
        $this->login('admin');

        foreach ([1, 2] as $n) {
            $crawler = $this->get('/document-extract/' . self::docId($n)->value);
            self::assertSame(200, $this->code());
            // ZLA-v-I-5: no notice at all, so the page does not tell that someone else uploaded the same file.
            self::assertCount(0, $crawler->filter('[data-testid="document-extract-duplicate"]'));
            self::assertStringNotContainsString('uploaded before', $this->body());
            self::assertStringNotContainsString(self::docId(9)->value, $this->body());
            self::assertStringNotContainsString(self::docId(8)->value, $this->body());
        }
    }

    #[Test]
    public function aSkippedRemoteEngineIsANeutralNote(): void
    {
        $this->ui();
        $this->seed(1, payload: self::receipt(), extra: ['remoteSkipped' => 'daily_calls', 'remoteRetryAfter' => new DateTimeImmutable('2026-07-01 00:00:00')]);
        $this->seed(2, payload: self::receipt(), extra: ['remoteSkipped' => 'host_cap']);
        $this->login('admin');

        $note = $this->get('/document-extract/' . self::docId(1)->value)->filter('[data-testid="document-extract-remote-skipped"]');
        self::assertStringContainsString('Remote engine skipped (daily_calls) until 2026-07-01 00:00', $note->text());
        $note = $this->get('/document-extract/' . self::docId(2)->value)->filter('[data-testid="document-extract-remote-skipped"]');
        self::assertStringContainsString('A remote engine was skipped (host_cap)', $note->text());
    }

    #[Test]
    public function aFinalPurgedDocumentShowsNoControlsAndNoPreview(): void
    {
        $this->ui();
        $at = new DateTimeImmutable('2026-11-20 10:00:00', new DateTimeZone('UTC'));
        $this->seed(1, ExtractionStatus::Failed, mediaType: 'image/png', extra: ['failure' => 'engine_failed', 'retryAfter' => $at, 'sourcePurgedAt' => $at, 'dataPurgedAt' => $at]);
        $this->seed(2, ExtractionStatus::Queued, mediaType: 'image/png');
        $this->seed(3, ExtractionStatus::Queued, mediaType: 'text/plain');
        $this->login('admin');

        $crawler = $this->get('/document-extract/' . self::docId(1)->value);
        self::assertSame(200, $this->code());
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-purged"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-link-form"]'));
        self::assertCount(0, $crawler->filter('[data-testid="document-extract-decisions"]'));
        self::assertStringContainsString('2026-11-20 10:00', $crawler->filter('#document-extract-summary')->text());

        $crawler = $this->get('/document-extract/' . self::docId(2)->value);
        self::assertCount(1, $crawler->filter('img[src$="/source"]'));
        $crawler = $this->get('/document-extract/' . self::docId(3)->value);
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-download-source"]'));
    }

    #[Test]
    public function documentsTheActorMayNotViewAnswerNotFound(): void
    {
        $this->ui(['security' => ['access_checker' => 'test.access_checker']]);
        $this->seed(1, uploader: 'private');
        $this->seed(2, tenant: 'other');
        $this->login('admin');

        $this->get('/document-extract/' . self::docId(1)->value);
        self::assertSame(404, $this->code());
        $denied = $this->audit()->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED);
        self::assertCount(1, $denied);
        self::assertSame(self::docId(1)->value, $denied[0]->documentId?->value);

        $this->get('/document-extract/' . self::docId(2)->value);
        self::assertSame(404, $this->code());
        $this->get('/document-extract/' . self::docId(99)->value);
        self::assertSame(404, $this->code());
        $this->get('/document-extract/not-an-id');
        self::assertSame(404, $this->code());

        $this->login('private');
        $this->get('/document-extract/' . self::docId(1)->value);
        self::assertSame(200, $this->code());
    }

    #[Test]
    public function theSourceIsServedWithARestrictivePolicyAndAudited(): void
    {
        $this->ui();
        $this->seed(1, content: '%PDF-1.4 test');
        $this->seed(2, content: 'PNGDATA', mediaType: 'image/png');
        $this->seed(3, content: 'plain text', mediaType: 'text/plain');
        $this->login('admin');

        $this->get('/document-extract/' . self::docId(1)->value . '/source');
        self::assertSame(200, $this->code());
        self::assertSame('%PDF-1.4 test', $this->browser->getInternalResponse()->getContent());
        self::assertSame('application/pdf', $this->header('Content-Type'));
        self::assertSame('13', $this->header('Content-Length'));
        self::assertSame('inline; filename="document-' . self::docId(1)->value . '"', $this->header('Content-Disposition'));
        self::assertSame("default-src 'none'; object-src 'self'; frame-ancestors 'self'", $this->header('Content-Security-Policy'));
        self::assertSame('nosniff', $this->header('X-Content-Type-Options'));
        self::assertSame('no-referrer', $this->header('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $this->header('Cache-Control'));

        $this->get('/document-extract/' . self::docId(2)->value . '/source');
        self::assertSame('image/png', $this->header('Content-Type'));
        self::assertStringStartsWith('sandbox;', (string) $this->header('Content-Security-Policy'));

        $this->get('/document-extract/' . self::docId(3)->value . '/source');
        self::assertSame('application/octet-stream', $this->header('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $this->header('Content-Disposition'));

        $views = $this->audit()->of(AuditEntry::SOURCE_VIEW, AuditEntry::OUTCOME_ALLOWED);
        self::assertCount(3, $views);
        self::assertSame(['inline' => true], $views[0]->context);
        self::assertSame(['inline' => false], $views[2]->context);
    }

    #[Test]
    public function aPurgedSourceAnswersNotFound(): void
    {
        $this->ui();
        $this->seed(1, extra: ['sourcePurgedAt' => new DateTimeImmutable('2026-11-20 10:00:00')]);
        $this->login('admin');

        $this->get('/document-extract/' . self::docId(1)->value . '/source');

        self::assertSame(404, $this->code());
        self::assertSame([], $this->audit()->of(AuditEntry::SOURCE_VIEW));
    }
}
