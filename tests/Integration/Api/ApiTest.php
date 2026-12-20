<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Api;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\ApiDocumentPresenter;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\ApiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\ApiProblem;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\ReviewPagesTest;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\RowPagesTest;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function base64_decode;
use function is_array;
use function is_string;
use function str_repeat;

use const UPLOAD_ERR_INI_SIZE;
use const UPLOAD_ERR_PARTIAL;

/**
 * The REST API end to end: authentication and CSRF, tenant and document access, upload with idempotency, list,
 * status, result, corrections, decisions, links, versioning, rate limits and problem answers.
 */
#[CoversClass(DocumentExtractApiController::class)]
#[CoversClass(ApiProblem::class)]
#[CoversClass(ApiOptions::class)]
#[CoversClass(ApiDocumentPresenter::class)]
final class ApiTest extends ApiTestCase
{
    #[Test]
    public function aRequestWithoutAnAuthorizationHeaderAnswers401BeforeAnything(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        // A session cookie alone (a cross-site form riding it) never gets in.
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve', null, server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
        self::assertSame(ExtractionStatus::PendingReview, $this->stored(1)?->status);
        $this->send('GET', '/documents', null, server: ['HTTP_AUTHORIZATION' => '   ']);
        $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
    }

    /**
     * ZNT-L3: a browser attaches Basic, Digest and Negotiate credentials to a cross-site form on its own, so a header
     * of a scheme outside `api.allowed_auth_schemes` (default Bearer) answers 401 even when the firewall accepted it.
     */
    #[Test]
    public function aSchemeOutsideTheAllowedListAnswers401EvenWhenTheFirewallAcceptedIt(): void
    {
        $this->api([], ['api_basic' => true]);
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $basic = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'x'];
        $this->send('GET', '/documents/' . self::docId(1)->value, null, server: $basic);
        $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve', null, server: $basic + ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
        self::assertSame(ExtractionStatus::PendingReview, $this->stored(1)?->status);
        foreach (['Digest username="admin"', 'Negotiate YIIB', 'NTLM TlRMTVNT', 'Bearer'] as $header) {
            $this->send('GET', '/documents', null, server: ['HTTP_AUTHORIZATION' => $header]);
            $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
        }

        // A host that knowingly allows the scheme (e.g. a server-to-server client only) gets in.
        $this->api(['api' => ['allowed_auth_schemes' => ['Bearer', 'Basic']]], ['api_basic' => true]);
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->send('GET', '/documents/' . self::docId(1)->value, null, server: $basic);
        self::assertSame(200, $this->code(), $this->body());
    }

    #[Test]
    public function aBearerTokenGetsIn(): void
    {
        $this->api();
        $this->send('GET', '/documents', null, server: ['HTTP_AUTHORIZATION' => 'Bearer admin']);
        self::assertSame(200, $this->code(), $this->body());
    }

    #[Test]
    public function withoutTheHeaderRuleAnAnonymousRequestStillAnswers401(): void
    {
        $this->api(['api' => ['require_authorization_header' => false]]);
        $this->send('GET', '/documents', null);
        $this->assertProblem(401, ApiProblem::UNAUTHORIZED);
    }

    #[Test]
    public function noTenantOrAForeignDocumentAnswers404AndNoPermission403(): void
    {
        $this->api(['tenant' => ['resolver' => 'test.tenant_resolver']]);
        $this->send('GET', '/documents');
        $this->assertProblem(404, 'DOCX_002');

        $this->seed(1, payload: ReviewPagesTest::receipt(), tenant: 'acme');
        $this->send('GET', '/documents/' . self::docId(1)->value, server: ['HTTP_X_TENANT' => 'other']);
        $this->assertProblem(404, 'DOCX_002');
        $this->send('GET', '/documents/' . self::docId(1)->value, server: ['HTTP_X_TENANT' => 'acme']);
        self::assertSame(200, $this->code());

        // `reader` may only view: a correction is refused at the door (audited).
        $this->sendJson('PATCH', '/documents/' . self::docId(1)->value, ['fields' => ['total' => '1.00']], '"v1"', 'reader', ['HTTP_X_TENANT' => 'acme']);
        $this->assertProblem(403, 'DOCX_008');
        self::assertNotSame([], $this->audit()->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED));
    }

    #[Test]
    public function aDocumentTheActorMayNotViewIsNotFoundAndOneItMayNotApproveIsForbidden(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt(), uploader: 'private');
        $this->seed(2, payload: ReviewPagesTest::receipt());
        $this->send('GET', '/documents/' . self::docId(1)->value);
        $this->assertProblem(404, 'DOCX_002');
        $this->send('GET', '/documents/' . self::docId(9)->value);
        $this->assertProblem(404, 'DOCX_002');
        $this->send('POST', '/documents/' . self::docId(2)->value . '/approve', 'noapprove', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(403, 'DOCX_008');
    }

    #[Test]
    public function anUploadAnswers202ThenTheRetryWithTheSameKeyAnswers200AndAnotherFile409(): void
    {
        $this->api();
        $png = $this->files->png();
        $this->upload($png, ['type' => 'receipt', 'subjects' => ['customer:7']], 'key-1');
        self::assertSame(202, $this->code(), $this->body());
        $first = $this->data();
        self::assertIsString($first['id']);
        self::assertSame(1, $first['version']);
        self::assertSame(self::BASE . '/documents/' . $first['id'], $this->header('Location'));
        self::assertSame('"v1"', $this->header('ETag'));

        $this->upload($png, ['type' => 'receipt', 'subjects' => ['customer:7']], 'key-1');
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame($first['id'], $this->data()['id']);

        // Q-DX2-3: the same key with another file (or type, or records) is a client bug, never the first document.
        $other = $this->files->write(base64_decode(Files::PNG_BASE64, true) . 'other');
        $this->upload($other, ['type' => 'receipt', 'subjects' => ['customer:7']], 'key-1');
        $this->assertProblem(409, 'DOCX_001', 'idempotency_conflict');
        $this->upload($png, ['type' => 'receipt', 'subjects' => ['customer:8']], 'key-1');
        $this->assertProblem(409, 'DOCX_001', 'idempotency_conflict');

        $store = $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class);
        self::assertSame(1, $store->count(new TenantId('default'), [], null, null));
        self::assertCount(2, $this->audit()->of(AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED));
    }

    #[Test]
    public function uploadRefusalsAnswerWithTheirStatusAndReason(): void
    {
        $this->api(['intake' => ['max_bytes' => 1024]]);
        $this->send('POST', '/documents', parameters: ['type' => 'receipt'], server: ['CONTENT_LENGTH' => '999999']);
        $this->assertProblem(413, 'DOCX_001', 'size');
        $this->send('POST', '/documents', parameters: ['type' => 'receipt']);
        $this->assertProblem(422, 'DOCX_001', 'empty');
        $this->upload(new UploadedFile($this->files->png(), 'a.png', null, UPLOAD_ERR_INI_SIZE, true), ['type' => 'receipt']);
        $this->assertProblem(413, 'DOCX_001', 'size');
        $this->upload(new UploadedFile($this->files->png(), 'a.png', null, UPLOAD_ERR_PARTIAL, true), ['type' => 'receipt']);
        $this->assertProblem(422, 'DOCX_001', 'empty');
        $this->upload($this->files->write(str_repeat('a', 2048)), ['type' => 'receipt']);
        $this->assertProblem(413, 'DOCX_001', 'size');
        $this->upload($this->files->binary(), ['type' => 'receipt']);
        $this->assertProblem(415, 'DOCX_001', 'type');
        $this->upload($this->files->png(), ['type' => 'nope']);
        $this->assertProblem(422, 'DOCX_001', 'document_type');
        $this->upload($this->files->png(), ['type' => ['receipt']]);
        $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
        $this->upload($this->files->png(), ['type' => 'receipt'], 'not a key');
        $this->assertProblem(422, 'DOCX_001', 'idempotency_key');
        foreach ([['nocolon'], ['customer:locked'], ['Bad:1'], ['a' => 'customer:1'], [['customer', '1']]] as $subjects) {
            $this->upload($this->files->png(), ['type' => 'receipt', 'subjects' => $subjects]);
            $this->assertProblem(422, 'DOCX_001', 'subject');
        }
        $this->upload($this->files->png(), ['type' => 'receipt', 'subjects' => 'customer:1']);
        $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
    }

    #[Test]
    public function tooManySubjectsAreRefusedBeforeParsing(): void
    {
        $this->api(['intake' => ['max_subjects' => 1]]);
        $this->upload($this->files->png(), ['type' => 'receipt', 'subjects' => ['customer:1', 'customer:2']]);
        $this->assertProblem(422, 'DOCX_001', 'subject');
    }

    #[Test]
    public function theListPagesByKeysetAndHidesWhatTheActorMayNotSee(): void
    {
        $this->api(['api' => ['per_page' => 2]]);
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->seed(2, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt());
        $this->seed(3, payload: ReviewPagesTest::receipt(), uploader: 'private');
        $this->seed(4, type: 'invoice', payload: RowPagesTest::invoice());
        $this->seed(5, payload: ReviewPagesTest::receipt(), tenant: 'other');

        $this->send('GET', '/documents');
        self::assertSame(200, $this->code(), $this->body());
        $page = $this->data();
        // Newest first: 4, then 3 (hidden from admin: uploaded by `private`), so one item and a cursor.
        self::assertSame([['id' => self::docId(4)->value, 'status' => 'pending_review']], $page['items']);
        self::assertIsString($page['next_cursor']);
        $this->send('GET', '/documents?cursor=' . $page['next_cursor']);
        $page = $this->data();
        self::assertSame([self::docId(2)->value, self::docId(1)->value], self::ids($page));
        self::assertIsString($page['next_cursor']);
        $this->send('GET', '/documents?cursor=' . $page['next_cursor']);
        self::assertSame(['items' => [], 'next_cursor' => null], $this->data());

        $this->send('GET', '/documents?status=approved,queued&type=receipt&limit=1');
        self::assertSame([self::docId(2)->value], self::ids($this->data()));
        $this->send('GET', '/documents?status=pending_review&type=receipt&from=2026-11-24&to=2026-11-24');
        self::assertSame([self::docId(1)->value], self::ids($this->data()));
        $this->send('GET', '/documents?from=2026-11-24T09:01:30Z&to=2026-11-24T10:02:30%2B01:00');
        self::assertSame([self::docId(2)->value], self::ids($this->data()));
        $this->send('GET', '/documents?from=2026-11-25&type=');
        self::assertSame([], self::ids($this->data()));

        foreach (['status=nope', 'type=Bad', 'cursor=@@', 'cursor=eA', 'limit=0', 'limit=3', 'limit=x', 'from=2026-13-01', 'to=yesterday', 'from=2026-11-24T25:00:00Z', 'status[]=approved'] as $query) {
            $this->send('GET', '/documents?' . $query);
            $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
        }
    }

    #[Test]
    public function theStatusShowsVisibleRecordsAndOnlyAVisibleEarlierCopy(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt(), uploader: 'private');
        $this->seed(2, payload: ReviewPagesTest::receipt());
        $this->seed(3, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', '7'), new SubjectRef('customer', 'hidden')], extra: ['duplicateOf' => self::docId(2), 'engine' => 'pdf_text', 'confidence' => 0.91234]);
        $this->seed(4, payload: ReviewPagesTest::receipt(), extra: ['duplicateOf' => self::docId(1)]);
        $this->seed(5, payload: ReviewPagesTest::receipt(), extra: ['duplicateOf' => self::docId(99)]);

        $this->send('GET', '/documents/' . self::docId(3)->value);
        self::assertSame(200, $this->code());
        self::assertSame('"v1"', $this->header('ETag'));
        $data = $this->data();
        self::assertSame('receipt', $data['document_type']);
        self::assertSame(0.912, $data['confidence']);
        self::assertSame('pdf_text', $data['engine']);
        self::assertSame([['type' => 'customer', 'id' => '7', 'label' => 'Customer 7']], $data['subjects']);
        self::assertSame(self::docId(2)->value, $data['duplicate_of']);
        self::assertNull($data['split_group']);
        self::assertNull($data['split_part']);
        self::assertFalse($data['data_purged']);
        self::assertNull($data['reviewed_at']);
        self::assertSame('2026-11-24T09:03:00+00:00', $data['created_at']);

        $this->send('GET', '/documents/' . self::docId(4)->value);
        self::assertNull($this->data()['duplicate_of'], 'an earlier copy of another uploader is never revealed');
        $this->send('GET', '/documents/' . self::docId(5)->value);
        self::assertNull($this->data()['duplicate_of']);

        $this->seed(6, payload: ReviewPagesTest::receipt(), extra: ['splitGroup' => self::docId(5), 'splitPart' => 2]);
        $this->send('GET', '/documents/' . self::docId(6)->value);
        self::assertSame([self::docId(5)->value, 2], [$this->data()['split_group'], $this->data()['split_part']]);
        $this->seed(9, payload: ReviewPagesTest::receipt(), extra: ['splitGroup' => self::docId(9), 'splitPart' => 1]);
        $this->send('GET', '/documents/' . self::docId(9)->value);
        self::assertSame([self::docId(9)->value, 1], [$this->data()['split_group'], $this->data()['split_part']], 'the first part names its own group');

        // ZNT-I6: like duplicate_of, the group (the first part's id) is shown only when the viewer may see that part.
        $this->seed(7, payload: ReviewPagesTest::receipt(), extra: ['splitGroup' => self::docId(1), 'splitPart' => 2]);
        $this->send('GET', '/documents/' . self::docId(7)->value);
        self::assertSame([null, 2], [$this->data()['split_group'], $this->data()['split_part']], 'part 1 belongs to another uploader');
        $this->seed(8, payload: ReviewPagesTest::receipt(), extra: ['splitGroup' => self::docId(98), 'splitPart' => 2]);
        $this->send('GET', '/documents/' . self::docId(8)->value);
        self::assertNull($this->data()['split_group'], 'part 1 is gone');
    }

    #[Test]
    public function theResultIsTypedJsonOrACsvTable(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt(), extra: ['fieldConfidence' => ['total' => 0.9]]);
        $this->seed(2, ExtractionStatus::Queued);
        $this->seed(3, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('=1+1'));

        $this->send('GET', '/documents/' . self::docId(1)->value . '/result');
        self::assertSame(200, $this->code(), $this->body());
        $data = $this->data();
        self::assertSame('receipt', $data['document_type']);
        self::assertIsInt($data['schema_version']);
        self::assertIsArray($data['data']);
        self::assertSame('12.10', $data['data']['total']);
        self::assertSame(['total' => 0.9], $data['field_confidence']);

        $this->send('GET', '/documents/' . self::docId(3)->value . '/result?table=lines', server: ['HTTP_ACCEPT' => 'text/csv, application/json;q=0.5']);
        self::assertSame(200, $this->code(), $this->body());
        self::assertStringStartsWith('text/csv', (string) $this->header('Content-Type'));
        self::assertSame('"v1"', $this->header('ETag'));
        self::assertStringContainsString('Coffee', $this->body());
        self::assertStringContainsString('receipt-lines.csv', (string) $this->header('Content-Disposition'));

        $this->send('GET', '/documents/' . self::docId(3)->value . '/result', server: ['HTTP_ACCEPT' => 'application/xml, */*']);
        self::assertSame('application/json', $this->header('Content-Type'));
        $this->send('GET', '/documents/' . self::docId(3)->value . '/result', server: ['HTTP_ACCEPT' => 'application/xml']);
        self::assertSame('application/json', $this->header('Content-Type'));
        $this->send('GET', '/documents/' . self::docId(3)->value . '/result?table=movements', server: ['HTTP_ACCEPT' => 'text/csv']);
        $this->assertProblem(404, 'DOCX_007');
        $this->send('GET', '/documents/' . self::docId(2)->value . '/result');
        $this->assertProblem(409, 'DOCX_003');
    }

    #[Test]
    public function aFieldPatchCorrectsWithTheVersionAndAnswersTheNextEtag(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $path = '/documents/' . self::docId(1)->value;

        $this->sendJson('PATCH', $path, ['fields' => ['total' => '12.10']]);
        $this->assertProblem(428, ApiProblem::PRECONDITION_REQUIRED);
        $this->sendJson('PATCH', $path, ['fields' => ['total' => '12.10']], '*');
        $this->assertProblem(428, ApiProblem::PRECONDITION_REQUIRED);
        $this->sendJson('PATCH', $path, ['fields' => ['total' => '12.10']], '"v2"');
        $this->assertProblem(409, 'DOCX_003');

        $this->sendJson('PATCH', $path, ['fields' => ['merchant' => ['name' => 'Shop', 'tax_id' => null], 'lines' => (object) ['0' => ['quantity' => 2]]]], '"v1"', server: ['CONTENT_TYPE' => 'application/merge-patch+json; charset=utf-8']);
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame('"v2"', $this->header('ETag'));
        self::assertSame(2, $this->data()['version']);
        $stored = $this->stored(1);
        self::assertNotNull($stored);
        self::assertIsArray($stored->payload['merchant']);
        self::assertSame('Shop', $stored->payload['merchant']['name']);
        self::assertSame(['fields' => ['merchant.name', 'merchant.tax_id', 'lines.0.quantity']], $this->audit()->of(AuditEntry::CORRECT)[0]->context);

        // The old ETag is stale now.
        $this->sendJson('PATCH', $path, ['fields' => ['total' => '1.00']], '"v1"');
        $this->assertProblem(409, 'DOCX_003');
    }

    #[Test]
    public function rowOperationsUseTheReviewServiceWithTheSameChecks(): void
    {
        $this->api();
        $this->seed(1, type: 'invoice', payload: RowPagesTest::invoice());
        $path = '/documents/' . self::docId(1)->value;

        $this->sendJson('PATCH', $path, ['add' => ['collection' => 'lines', 'values' => ['description' => 'Extra', 'amount' => '1.00'], 'position' => 0]], '"v1"');
        self::assertSame(200, $this->code(), $this->body());
        $this->sendJson('PATCH', $path, ['edit' => ['collection' => 'lines', 'index' => 0, 'values' => ['description' => 'Moved'], 'position' => 2]], '"v2"');
        self::assertSame(200, $this->code(), $this->body());
        $this->sendJson('PATCH', $path, ['remove' => ['collection' => 'lines', 'index' => 1]], '"v3"');
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame(4, $this->data()['version']);
        $stored = $this->stored(1);
        self::assertNotNull($stored);
        self::assertIsArray($stored->payload['lines']);
        self::assertCount(2, $stored->payload['lines']);
        self::assertCount(3, $this->audit()->of(AuditEntry::CORRECT));

        $this->sendJson('PATCH', $path, ['remove' => ['collection' => 'lines', 'index' => 9]], '"v4"');
        $this->assertProblem(422, 'DOCX_004');
        $this->sendJson('PATCH', $path, ['add' => ['collection' => 'nope', 'values' => ['a' => 'b']]], '"v4"');
        $this->assertProblem(422, 'DOCX_004');
    }

    #[Test]
    public function malformedCorrectionsAreRefusedWithoutEchoingThem(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $path  = '/documents/' . self::docId(1)->value;
        $cases = [
            [400, ApiProblem::INVALID_REQUEST, ['fields' => ['total' => '1'], 'add' => []]],
            [400, ApiProblem::INVALID_REQUEST, []],
            [400, ApiProblem::INVALID_REQUEST, ['move' => ['collection' => 'lines']]],
            [400, ApiProblem::INVALID_REQUEST, ['fields' => 'total']],
            [400, ApiProblem::INVALID_REQUEST, ['fields' => (object) []]],
            [400, ApiProblem::INVALID_REQUEST, ['add' => ['collection' => 1, 'values' => ['a' => 'b']]]],
            [400, ApiProblem::INVALID_REQUEST, ['add' => ['collection' => 'lines', 'values' => 'x']]],
            [400, ApiProblem::INVALID_REQUEST, ['add' => ['collection' => 'lines', 'values' => ['amount' => '1'], 'position' => -1]]],
            [400, ApiProblem::INVALID_REQUEST, ['edit' => ['collection' => 'lines', 'values' => ['amount' => '1']]]],
            [400, ApiProblem::INVALID_REQUEST, ['remove' => ['collection' => 'lines', 'index' => '0']]],
            [400, ApiProblem::INVALID_REQUEST, ['remove' => 'lines']],
            [422, 'DOCX_004', ['fields' => ['total' => 1.5]]],
            [422, 'DOCX_004', ['fields' => ['total' => true]]],
            [422, 'DOCX_004', ['fields' => ['lines' => [['amount' => '1']]]]],
            [422, 'DOCX_004', ['fields' => ['<script>' => 'x']]],
            [422, 'DOCX_004', ['fields' => ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => 'x']]]]]]]]],
            [422, 'DOCX_004', ['fields' => ['no_such_field' => 'x']]],
            [422, 'DOCX_004', ['add' => ['collection' => 'lines', 'values' => ['amount' => 1.5]]]],
        ];
        foreach ($cases as [$status, $code, $body]) {
            $this->sendJson('PATCH', $path, $body, '"v1"');
            $this->assertProblem($status, $code);
            self::assertStringNotContainsString('script', $this->body());
            self::assertStringNotContainsString('no_such_field', $this->body());
        }
        $many = [];
        for ($i = 0; $i < 201; ++$i) {
            $many['f' . $i] = 'x';
        }
        $this->sendJson('PATCH', $path, ['fields' => $many], '"v1"');
        $this->assertProblem(422, 'DOCX_004');

        $this->send('PATCH', $path, server: ['CONTENT_TYPE' => 'text/plain', 'HTTP_IF_MATCH' => '"v1"'], content: '{}');
        $this->assertProblem(415, ApiProblem::UNSUPPORTED_MEDIA_TYPE);
        $this->send('PATCH', $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IF_MATCH' => '"v1"'], content: '{"fields":');
        $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
        $this->send('PATCH', $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IF_MATCH' => '"v1"'], content: '[1]');
        $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
        $this->send('PATCH', $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IF_MATCH' => '"v1"'], content: '{"fields":{"total":"' . str_repeat('9', DocumentExtractApiController::MAX_JSON_BYTES) . '"}}');
        $this->assertProblem(413, ApiProblem::TOO_LARGE);
        self::assertSame(1, $this->stored(1)?->version);
    }

    #[Test]
    public function anAutomaticApprovalReopensWithinItsWindowOnly(): void
    {
        $this->api();
        $automatic = ['version' => 2, 'reviewedBy' => new ActorId('system:auto-approval'), 'reviewedAt' => new DateTimeImmutable('2026-11-24 09:30:00'), 'decidedAutomatically' => true, 'reopenUntil' => new DateTimeImmutable('2026-11-27 09:30:00')];
        $this->seed(1, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt(), extra: $automatic);
        $this->seed(2, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt(), extra: ['version' => 2, 'reviewedBy' => new ActorId('admin')]);
        $this->seed(3, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt(), extra: $automatic);

        $this->send('GET', '/documents/' . self::docId(1)->value);
        self::assertTrue($this->data()['decided_automatically']);
        self::assertSame('2026-11-27T09:30:00+00:00', $this->data()['reopen_until']);

        $this->send('POST', '/documents/' . self::docId(1)->value . '/reopen');
        $this->assertProblem(428, ApiProblem::PRECONDITION_REQUIRED);
        $this->send('POST', '/documents/' . self::docId(1)->value . '/reopen', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(409, 'DOCX_003');
        $this->send('POST', '/documents/' . self::docId(3)->value . '/reopen', 'noapprove', server: ['HTTP_IF_MATCH' => '"v2"']);
        $this->assertProblem(403, 'DOCX_008');
        $this->send('POST', '/documents/' . self::docId(2)->value . '/reopen', server: ['HTTP_IF_MATCH' => '"v2"']);
        $this->assertProblem(422, 'DOCX_004');
        self::assertCount(1, $this->audit()->of(AuditEntry::REOPEN, AuditEntry::OUTCOME_DENIED));

        $this->send('POST', '/documents/' . self::docId(1)->value . '/reopen', server: ['HTTP_IF_MATCH' => '"v2"']);
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame('pending_review', $this->data()['status']);
        self::assertFalse($this->data()['decided_automatically']);
        self::assertNull($this->data()['reopen_until']);
        self::assertNull($this->data()['reviewed_at']);
        self::assertSame('"v3"', $this->header('ETag'));
        self::assertCount(1, $this->audit()->of(AuditEntry::REOPEN, AuditEntry::OUTCOME_ALLOWED));
    }

    #[Test]
    public function approveAndRejectNeedTheVersionAndAnswerTheDecidedStatus(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->seed(2, payload: ReviewPagesTest::receipt());
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve');
        $this->assertProblem(428, ApiProblem::PRECONDITION_REQUIRED);
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve', server: ['HTTP_IF_MATCH' => '"v1"']);
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame('approved', $this->data()['status']);
        self::assertSame('"v2"', $this->header('ETag'));
        self::assertIsString($this->data()['reviewed_at']);
        $this->send('POST', '/documents/' . self::docId(1)->value . '/reject', server: ['HTTP_IF_MATCH' => '"v2"']);
        $this->assertProblem(409, 'DOCX_003');
        $this->send('POST', '/documents/' . self::docId(2)->value . '/reject', server: ['HTTP_IF_MATCH' => '"v1"']);
        self::assertSame('rejected', $this->data()['status']);
        self::assertCount(1, $this->audit()->of(AuditEntry::APPROVE));
        self::assertCount(1, $this->audit()->of(AuditEntry::REJECT));
    }

    #[Test]
    public function linksAndUnlinksAreVersionedAndChecked(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', 'locked')]);
        $path = '/documents/' . self::docId(1)->value . '/subjects';

        $this->sendJson('POST', $path, ['type' => 'customer', 'id' => '7'], '"v1"');
        self::assertSame(200, $this->code(), $this->body());
        self::assertCount(2, self::subjects($this->data()));
        $this->sendJson('DELETE', $path, ['type' => 'customer', 'id' => '7'], '"v2"');
        self::assertSame(200, $this->code(), $this->body());
        self::assertSame(3, $this->data()['version']);

        $this->sendJson('POST', $path, ['type' => 'customer', 'id' => 'locked2'], '"v3"');
        self::assertSame(200, $this->code());
        $this->sendJson('DELETE', $path, ['type' => 'customer', 'id' => 'locked'], '"v4"');
        $this->assertProblem(403, 'DOCX_008');
        $this->sendJson('POST', $path, ['type' => 'Bad Type', 'id' => '1'], '"v4"');
        $this->assertProblem(422, 'DOCX_004');
        $this->sendJson('POST', $path, ['type' => 'customer'], '"v4"');
        $this->assertProblem(400, ApiProblem::INVALID_REQUEST);
        $this->sendJson('POST', $path, ['type' => 'customer', 'id' => '8'], '"v1"');
        $this->assertProblem(409, 'DOCX_003');
    }

    #[Test]
    public function aLockConflictAnswers409WithTheConflictCodes(): void
    {
        $this->api();
        $this->seed(1, payload: ReviewPagesTest::receipt());
        $this->writes()->conflict = false;
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(409, 'CONFLICT_001');
        self::assertSame('CONFLICT_001', $this->header('X-Conflict-Code'));
        self::assertNotNull($this->header('Retry-After'));
        $this->writes()->conflict = true;
        $this->send('POST', '/documents/' . self::docId(1)->value . '/approve', server: ['HTTP_IF_MATCH' => '"v1"']);
        $this->assertProblem(409, 'CONFLICT_002');
        self::assertNull($this->header('Retry-After'));
        $this->writes()->conflict = null;
    }

    #[Test]
    public function theHostRateLimiterAnswers429PerTenantAndActor(): void
    {
        $this->api(['api' => ['rate_limiter' => 'limiter.document_extract_api']], ['rate_limit' => true]);
        $this->send('GET', '/documents');
        $this->send('GET', '/documents');
        self::assertSame(200, $this->code());
        $this->send('GET', '/documents');
        $this->assertProblem(429, ApiProblem::RATE_LIMITED);
        self::assertGreaterThanOrEqual(1, (int) $this->header('Retry-After'));
        self::assertSame(['rate_limit'], array_map(static fn (AuditEntry $e): ?string => $e->reason, $this->audit()->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED)));
        // Another actor has its own budget.
        $this->send('GET', '/documents', 'alice');
        self::assertSame(200, $this->code());
    }

    #[Test]
    public function problemDetailsAreStatic(): void
    {
        self::assertSame('The request could not be completed.', ApiProblem::detail('unknown'));
        $response = (new ApiProblem(418, 'x'))->response();
        self::assertSame(418, $response->getStatusCode());
        self::assertStringContainsString('"title":"Error"', (string) $response->getContent());
    }

    /**
     * Uploads a file with form fields and an optional idempotency key.
     *
     * @param array<string, mixed> $fields
     */
    private function upload(string|UploadedFile $file, array $fields, ?string $key = null): void
    {
        $upload = is_string($file) ? new UploadedFile($file, 'document.png', 'image/png', null, true) : $file;
        $this->send('POST', '/documents', parameters: $fields, files: ['file' => $upload], server: $key === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /**
     * The ids of a list answer.
     *
     * @param array<string, mixed> $page
     *
     * @return list<string>
     */
    private static function ids(array $page): array
    {
        $out = [];
        foreach (is_array($page['items'] ?? null) ? $page['items'] : [] as $item) {
            self::assertIsArray($item);
            self::assertIsString($item['id'] ?? null);
            $out[] = $item['id'];
        }

        return $out;
    }

    /**
     * The subjects of a status answer.
     *
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function subjects(array $data): array
    {
        $subjects = $data['subjects'] ?? [];
        self::assertIsArray($subjects);
        $out = [];
        foreach ($subjects as $subject) {
            self::assertIsArray($subject);
            $row = [];
            foreach ($subject as $key => $value) {
                $row[(string) $key] = $value;
            }
            $out[] = $row;
        }

        return $out;
    }
}
