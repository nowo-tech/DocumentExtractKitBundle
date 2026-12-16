<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Export;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use stdClass;

use function fwrite;
use function json_encode;
use function round;

use const DATE_ATOM;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * JSON export with a versioned envelope: `{"format": "nowo.document-extract", "format_version": 1, "document_type",
 * "schema_version", "documents": [{"id", "status", "subjects", "approved_at", "engine", "confidence", "data"}]}`.
 * Streamed document by document.
 */
final readonly class JsonExportFormatter implements ExportFormatterInterface
{
    /** Envelope id. */
    public const FORMAT = 'nowo.document-extract';

    /** Envelope version; bumped on any breaking change of the envelope. */
    public const FORMAT_VERSION = 1;

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'json';
    }

    /**
     * {@inheritDoc}
     */
    public function mediaType(): string
    {
        return 'application/json';
    }

    /**
     * {@inheritDoc}
     */
    public function extension(): string
    {
        return 'json';
    }

    /**
     * {@inheritDoc}
     */
    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header', ExportOptions $options = new ExportOptions()): int
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        fwrite($out, '{"format":"' . self::FORMAT . '","format_version":' . self::FORMAT_VERSION . ',"document_type":' . json_encode($type->name(), $flags) . ',"schema_version":' . $type->schemaVersion() . ',"documents":[');
        $count = 0;
        foreach ($extractions as $extraction) {
            fwrite($out, ($count === 0 ? '' : ',') . json_encode(self::document($extraction), $flags));
            ++$count;
        }
        fwrite($out, ']}');

        return $count;
    }

    /**
     * One exported document.
     *
     * @return array<string, mixed>
     */
    private static function document(Extraction $e): array
    {
        return [
            'id'          => $e->id->value,
            'status'      => $e->status->value,
            'subjects'    => SubjectRef::listToArray($e->subjects),
            'approved_at' => $e->reviewedAt?->format(DATE_ATOM),
            'engine'      => $e->engine,
            'confidence'  => $e->confidence === null ? null : round($e->confidence, 3),
            'data'        => $e->payload === [] ? new stdClass() : $e->payload,
        ];
    }
}
