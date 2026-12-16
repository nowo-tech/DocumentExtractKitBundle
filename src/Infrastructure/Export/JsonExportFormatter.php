<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Export;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function fwrite;
use function json_encode;

use const DATE_ATOM;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * JSON export with a versioned envelope: `{"format": "nowo.document-extract", "format_version": 1, "document_type",
 * "schema_version", "documents": [{"id", "status", "subject", "approved_at", "engine", "confidence", "data"}]}`.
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
    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header'): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        fwrite($out, '{"format":"' . self::FORMAT . '","format_version":' . self::FORMAT_VERSION . ',"document_type":' . json_encode($type->name(), $flags) . ',"schema_version":' . $type->schemaVersion() . ',"documents":[');
        $first = true;
        foreach ($extractions as $extraction) {
            fwrite($out, ($first ? '' : ',') . json_encode(self::document($extraction), $flags));
            $first = false;
        }
        fwrite($out, ']}');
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
            'subject'     => $e->subject?->toArray(),
            'approved_at' => $e->reviewedAt?->format(DATE_ATOM),
            'engine'      => $e->engine,
            'confidence'  => $e->confidence,
            'data'        => $e->payload === [] ? new \stdClass() : $e->payload,
        ];
    }
}
