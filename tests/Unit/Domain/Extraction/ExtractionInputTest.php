<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\AbstractDocumentExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionResult;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Extraction input, candidate, result and the abstract extractor defaults.
 */
#[CoversClass(ExtractionInput::class)]
#[CoversClass(EngineCandidate::class)]
#[CoversClass(ExtractionResult::class)]
#[CoversClass(AbstractDocumentExtractor::class)]
final class ExtractionInputTest extends TestCase
{
    private function input(string $path = '/nonexistent/file', string $media = 'application/pdf', int $pages = 3): ExtractionInput
    {
        return new ExtractionInput(new DocumentId('123e4567-e89b-42d3-a456-426614174000'), new TenantId('t'), new ActorId('u'), $media, $path, $pages, [new SubjectRef('a', '1')]);
    }

    public function testMediaPredicates(): void
    {
        self::assertTrue($this->input()->isPdf());
        self::assertFalse($this->input()->isImage());
        self::assertTrue($this->input(media: 'image/png')->isImage());
        self::assertFalse($this->input(media: 'image/png')->isPdf());
    }

    public function testWithTextKeepsEverythingElse(): void
    {
        $in   = $this->input();
        $with = $in->withText('hello', 0.8);
        self::assertNotSame($in, $with);
        self::assertNull($in->text);
        self::assertSame('hello', $with->text);
        self::assertSame(0.8, $with->textConfidence);
        self::assertSame($in->documentId, $with->documentId);
        self::assertSame($in->subjects, $with->subjects);
        self::assertSame(3, $with->pages);
        self::assertTrue($with->hasText());
        self::assertNull($in->withText('x')->textConfidence);
    }

    public function testWithPathKeepsEverythingElse(): void
    {
        $in   = $this->input()->withText('hello', 0.8);
        $with = $in->withPath('/tmp/cut.pdf');
        self::assertSame('/tmp/cut.pdf', $with->path);
        self::assertNotSame($in->path, $with->path);
        self::assertSame([$in->documentId, $in->tenant, $in->actor, $in->mediaType, $in->pages, $in->subjects, 'hello', 0.8], [$with->documentId, $with->tenant, $with->actor, $with->mediaType, $with->pages, $with->subjects, $with->text, $with->textConfidence]);
    }

    public function testHasText(): void
    {
        self::assertFalse($this->input()->hasText());
        self::assertFalse($this->input()->withText('')->hasText());
    }

    public function testBytesReadsTheFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dx');
        self::assertIsString($path);
        file_put_contents($path, 'pdf-bytes');
        try {
            self::assertSame('pdf-bytes', $this->input($path)->bytes());
        } finally {
            unlink($path);
        }
    }

    public function testBytesThrowsWhenUnreadable(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be read');
        $this->input('/nonexistent/dir/file.pdf')->bytes();
    }

    public function testCandidateDefaults(): void
    {
        $c = new EngineCandidate(['a' => 1]);
        self::assertSame(0.5, $c->defaultConfidence);
        self::assertSame([], $c->fieldConfidence);
        self::assertSame(0, $c->usage->pages);
        self::assertNull($c->text);
    }

    public function testResult(): void
    {
        $report = new ValidationReport([], []);
        $r      = new ExtractionResult('parser', null, ['a' => 1], $report, 'eu', '30d');
        self::assertSame('eu', $r->region);
        self::assertSame($report, $r->report);
        self::assertNull((new ExtractionResult('p', null, [], $report))->retention);
    }

    public function testAbstractExtractorDefaults(): void
    {
        $remote = $this->extractor(EngineKind::Remote);
        $local  = $this->extractor(EngineKind::Local);
        $tenant = new TenantId('t');
        self::assertTrue($remote->isAvailable($tenant));
        self::assertNull($remote->region($tenant));
        self::assertNull($remote->retention($tenant));
        self::assertFalse($remote->meteredByHost());
        self::assertNull($remote->model($tenant));
        self::assertSame(3, $remote->estimate($this->input(), new InvoiceType())->pages);
        self::assertSame(0, $local->estimate($this->input(), new InvoiceType())->pages);
    }

    private function extractor(EngineKind $kind): AbstractDocumentExtractor
    {
        return new class($kind) extends AbstractDocumentExtractor {
            public function __construct(private readonly EngineKind $kind)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function kind(): EngineKind
            {
                return $this->kind;
            }

            public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
            {
                return true;
            }

            public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
            {
                return new EngineCandidate([], usage: new EngineUsage());
            }
        };
    }
}
