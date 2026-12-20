<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Closure;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;

use function array_key_exists;
use function count;
use function preg_match;
use function sprintf;

/**
 * Exports the approved extractions of one tenant and document type in a registered format, page by page (bounded
 * memory). Only approved data leaves through an export, and only rows the requesting actor may see.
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
        private Settings $settings,
        iterable $formatters,
        private int $maxDocuments = 10000,
        private bool $csvBom = false,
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
     * Writes the export to `$out` in the tenant's CSV dialect; returns the number of extractions written. `$visible`
     * filters the rows the requesting actor may see (the access checker, asked per document).
     *
     * @param resource $out
     * @param (Closure(Extraction): bool)|null $visible
     *
     * @throws ExportRefusedException on an unknown format, type or table
     */
    public function export(TenantId $tenant, string $documentType, string $format, $out, string $table = 'header', ?SubjectRef $subject = null, ?Closure $visible = null): int
    {
        $type      = $this->types->get($documentType) ?? throw new ExportRefusedException();
        $formatter = $this->formatter($format);
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $table) !== 1 || !array_key_exists($table, $type->csvTables())) {
            throw new ExportRefusedException();
        }

        return $formatter->write($this->approved($tenant, $documentType, $subject, $visible), $type, $out, $table, $this->settings->exportOptions($tenant, $this->csvBom));
    }

    /**
     * Writes one extraction (any status; the caller decides which may leave) in a registered format, in the tenant's
     * CSV dialect: the REST API result of one document. Returns false when its data was purged.
     *
     * @param resource $out
     *
     * @throws ExportRefusedException on an unknown format, type or table
     */
    public function exportOne(Extraction $extraction, string $format, $out, string $table = 'header'): bool
    {
        $type      = $this->types->get($extraction->documentType) ?? throw new ExportRefusedException();
        $formatter = $this->formatter($format);
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $table) !== 1 || !array_key_exists($table, $type->csvTables())) {
            throw new ExportRefusedException();
        }
        if ($extraction->isDataPurged()) {
            return false;
        }
        $formatter->write([$extraction], $type, $out, $table, $this->settings->exportOptions($extraction->tenant, $this->csvBom));

        return true;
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
     * Approved extractions the actor may see (data not purged), lazily.
     *
     * @param (Closure(Extraction): bool)|null $visible
     *
     * @return iterable<Extraction>
     */
    private function approved(TenantId $tenant, string $documentType, ?SubjectRef $subject, ?Closure $visible): iterable
    {
        $offset = 0;
        while ($offset < $this->maxDocuments) {
            $page = $this->store->search($tenant, [ExtractionStatus::Approved], $documentType, $subject, $offset, self::PAGE);
            foreach ($page as $extraction) {
                if (!$extraction->isDataPurged() && (!$visible instanceof Closure || $visible($extraction))) {
                    yield $extraction;
                }
            }
            if (count($page) < self::PAGE) {
                return;
            }
            $offset += self::PAGE;
        }
    }
}
