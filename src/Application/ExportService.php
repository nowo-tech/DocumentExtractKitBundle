<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;

use function array_key_exists;
use function preg_match;
use function sprintf;

/**
 * Exports the approved extractions of one tenant and document type in a registered format, page by page (bounded
 * memory). Only approved data leaves through an export.
 */
final readonly class ExportService
{
    /** Rows read per page. */
    public const PAGE = 200;

    /** @var array<string, ExportFormatterInterface> */
    private array $formatters;

    /**
     * @param iterable<ExportFormatterInterface> $formatters
     * @param int $maxDocuments most extractions in one export
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private DocumentTypeRegistry $types,
        iterable $formatters,
        private int $maxDocuments = 10000,
    ) {
        $byName = [];
        foreach ($formatters as $formatter) {
            $byName[$formatter->name()] = $formatter;
        }
        $this->formatters = $byName;
    }

    /**
     * The formatter, or a refusal.
     *
     * @throws ExportRefusedException
     */
    public function formatter(string $format): ExportFormatterInterface
    {
        return $this->formatters[$format] ?? throw new ExportRefusedException();
    }

    /**
     * Writes the export to `$out`.
     *
     * @param resource $out
     *
     * @throws ExportRefusedException on an unknown format, type or table
     */
    public function export(TenantId $tenant, string $documentType, string $format, $out, string $table = 'header', ?SubjectRef $subject = null): void
    {
        $type      = $this->types->get($documentType) ?? throw new ExportRefusedException();
        $formatter = $this->formatter($format);
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $table) !== 1 || !array_key_exists($table, $type->csvTables())) {
            throw new ExportRefusedException();
        }
        $formatter->write($this->approved($tenant, $documentType, $subject), $type, $out, $table);
    }

    /**
     * The suggested download file name.
     */
    public function fileName(string $documentType, string $format, string $table): string
    {
        $formatter = $this->formatter($format);

        return sprintf('%s-%s.%s', $documentType, $formatter->extension() === 'csv' ? $table : 'export', $formatter->extension());
    }

    /**
     * Approved extractions, lazily, oldest page last.
     *
     * @return iterable<Extraction>
     */
    private function approved(TenantId $tenant, string $documentType, ?SubjectRef $subject): iterable
    {
        $offset = 0;
        while ($offset < $this->maxDocuments) {
            $page = $this->store->search($tenant, [ExtractionStatus::Approved], $documentType, $subject, $offset, self::PAGE);
            foreach ($page as $extraction) {
                yield $extraction;
            }
            if (\count($page) < self::PAGE) {
                return;
            }
            $offset += self::PAGE;
        }
    }
}
