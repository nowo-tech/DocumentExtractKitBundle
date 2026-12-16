<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

use function array_map;
use function array_sum;
use function array_values;
use function count;
use function max;
use function min;
use function round;
use function str_starts_with;

/**
 * The result of validating a document: the issues and the confidence of each field (0 to 1), after the checks raised
 * it (a total that adds up) or lowered it (a total that does not). The overall confidence is the mean of the field
 * confidences minus 0.2 per error, between 0 and 1.
 */
final readonly class ValidationReport
{
    /** @var list<Issue> */
    public array $issues;

    /** @var array<string, float> */
    public array $fieldConfidence;

    /**
     * @param list<Issue> $issues
     * @param array<string, float> $fieldConfidence field path => 0..1
     */
    public function __construct(array $issues, array $fieldConfidence)
    {
        $this->issues = array_values($issues);
        $clamped      = [];
        foreach ($fieldConfidence as $field => $value) {
            $clamped[$field] = round(max(0.0, min(1.0, $value)), 3);
        }
        // Engine confidences are self-reported: fields of an error are never trusted more than 0.3.
        foreach ($this->issues as $issue) {
            if ($issue->severity !== Severity::Error || $issue->field === '') {
                continue;
            }
            foreach ($clamped as $field => $value) {
                if ($field === $issue->field || str_starts_with($field, $issue->field . '.')) {
                    $clamped[$field] = min($value, 0.3);
                }
            }
        }
        $this->fieldConfidence = $clamped;
    }

    /**
     * Overall confidence between 0 and 1 (three decimals).
     */
    public function confidence(): float
    {
        if ($this->fieldConfidence === []) {
            return 0.0;
        }
        $mean = array_sum($this->fieldConfidence) / count($this->fieldConfidence);

        return round(max(0.0, min(1.0, $mean - 0.2 * $this->errorCount())), 3);
    }

    /**
     * Number of errors.
     */
    public function errorCount(): int
    {
        $n = 0;
        foreach ($this->issues as $issue) {
            $n += $issue->severity === Severity::Error ? 1 : 0;
        }

        return $n;
    }

    /**
     * The codes of the issues, in order.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Issue $issue): string => $issue->code, $this->issues);
    }
}
