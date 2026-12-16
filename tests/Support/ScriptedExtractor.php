<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Closure;
use LogicException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Throwable;

use function array_shift;

/**
 * A scriptable {@see DocumentExtractorInterface}: each `extract()` call takes the next step — a candidate to return,
 * a throwable to throw or a closure of the input. Records the inputs it was given.
 */
final class ScriptedExtractor implements DocumentExtractorInterface
{
    /** @var list<(Closure(ExtractionInput): EngineCandidate)|EngineCandidate|Throwable> */
    public array $steps;

    /** @var list<ExtractionInput> */
    public array $inputs = [];

    public int $estimates = 0;

    /**
     * @param list<(Closure(ExtractionInput): EngineCandidate)|EngineCandidate|Throwable> $steps
     */
    public function __construct(
        private readonly string $name,
        private readonly EngineKind $kind = EngineKind::Local,
        array $steps = [],
        public bool $available = true,
        public bool $supported = true,
        public bool $metered = false,
        public ?string $regionValue = null,
        public ?string $retentionValue = null,
        public ?string $modelValue = null,
        public EngineUsage $estimate = new EngineUsage(),
    ) {
        $this->steps = $steps;
    }

    /**
     * A candidate with these fields.
     *
     * @param array<string, mixed> $fields
     * @param array<string, float> $confidence
     */
    public static function candidate(array $fields, array $confidence = [], float $default = 0.9, ?string $model = null, EngineUsage $usage = new EngineUsage(), ?string $text = null, ?float $textConfidence = null): EngineCandidate
    {
        return new EngineCandidate($fields, $confidence, $default, $model, $usage, $text, $textConfidence);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function kind(): EngineKind
    {
        return $this->kind;
    }

    public function isAvailable(TenantId $tenant): bool
    {
        return $this->available;
    }

    public function region(TenantId $tenant): ?string
    {
        return $this->regionValue;
    }

    public function retention(TenantId $tenant): ?string
    {
        return $this->retentionValue;
    }

    public function meteredByHost(): bool
    {
        return $this->metered;
    }

    public function model(TenantId $tenant): ?string
    {
        return $this->modelValue;
    }

    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
    {
        return $this->supported;
    }

    public function estimate(ExtractionInput $input, DocumentTypeInterface $type): EngineUsage
    {
        ++$this->estimates;

        return $this->estimate;
    }

    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        $this->inputs[] = $input;
        $step           = array_shift($this->steps) ?? throw new LogicException('No scripted step left for engine ' . $this->name . '.');
        if ($step instanceof Throwable) {
            throw $step;
        }

        return $step instanceof Closure ? $step($input) : $step;
    }
}
