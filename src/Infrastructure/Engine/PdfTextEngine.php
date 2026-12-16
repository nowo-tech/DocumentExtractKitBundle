<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function is_executable;
use function preg_match_all;

/**
 * Reads the text layer of a born-digital PDF (`pdftotext -layout`, poppler) and fills the type's fields with its
 * heuristic finder. Declines scanned PDFs (too little text), so OCR or a model takes over. Free and local; the
 * heuristic values start at confidence 0.6 and rise only where the deterministic checks confirm them.
 */
final readonly class PdfTextEngine implements DocumentExtractorInterface
{
    /** Engine name. */
    public const NAME = 'pdf_text';

    /** Fewer letters or digits than this per page means a scan. */
    public const MIN_CHARS_PER_PAGE = 40;

    /**
     * @param string $binary path of `pdftotext` (env-only)
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private string $binary = '/usr/bin/pdftotext',
        private float $timeout = 30.0,
        private float $idleTimeout = 15.0,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * {@inheritDoc}
     */
    public function kind(): EngineKind
    {
        return EngineKind::Parser;
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(TenantId $tenant): bool
    {
        return is_executable($this->binary);
    }

    /**
     * {@inheritDoc}
     */
    public function region(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function retention(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function meteredByHost(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function model(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function estimate(ExtractionInput $input, DocumentTypeInterface $type): EngineUsage
    {
        return new EngineUsage(0);
    }

    /**
     * {@inheritDoc}
     */
    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
    {
        return $input->isPdf();
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        try {
            $result = $this->temp->with($input->bytes(), 'pdf', fn (string $file): CommandResult => $this->runner->run([$this->binary, '-layout', '-enc', 'UTF-8', '-q', $file, '-'], $this->timeout, $this->idleTimeout));
        } catch (RuntimeException $e) {
            throw new EngineFailedException('work_dir', true, $e);
        }
        if ($result->timedOut) {
            throw new EngineFailedException('timeout', false);
        }
        if (!$result->succeeded()) {
            throw new EngineFailedException('process', false);
        }
        $chars = preg_match_all('/[\p{L}\p{N}]/u', $result->output);
        if ($chars < self::MIN_CHARS_PER_PAGE * $input->pages) {
            throw new EngineDeclinedException();
        }

        return new EngineCandidate($type->findFields($result->output), [], 0.6, null, new EngineUsage($input->pages), $result->output);
    }
}
