<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function fwrite;

/**
 * {@see ExportFormatterInterface} that writes one id per line and records what it was given.
 */
final class RecordingExportFormatter implements ExportFormatterInterface
{
    /** @var list<string> */
    public array $written = [];

    public ?string $table = null;

    public ?ExportOptions $options = null;

    public ?DocumentTypeInterface $type = null;

    public function __construct(private readonly string $name = 'csv', private readonly string $extension = 'csv')
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function mediaType(): string
    {
        return 'text/plain';
    }

    public function extension(): string
    {
        return $this->extension;
    }

    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header', ExportOptions $options = new ExportOptions()): int
    {
        $this->type    = $type;
        $this->table   = $table;
        $this->options = $options;
        $n             = 0;
        foreach ($extractions as $extraction) {
            /* @var Extraction $extraction */
            $this->written[] = $extraction->id->value;
            fwrite($out, $extraction->id->value . "\n");
            ++$n;
        }

        return $n;
    }
}
