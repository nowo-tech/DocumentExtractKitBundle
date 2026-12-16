<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

use InvalidArgumentException;

use function is_string;
use function preg_match;

/**
 * One finding of the deterministic validation: a stable code (`TOTAL_MISMATCH`, `TAX_ID_INVALID`…), the field path it
 * concerns (`total`, `lines.2.amount`, `issuer.tax_id`; empty for the whole document) and a severity. Never a value.
 */
final readonly class Issue
{
    /**
     * @throws InvalidArgumentException on a malformed code or path
     */
    public function __construct(public string $code, public string $field, public Severity $severity = Severity::Error)
    {
        if (preg_match('/\A[A-Z][A-Z0-9_]{1,47}\z/D', $code) !== 1 || preg_match('/\A[a-z0-9_.]{0,128}\z/D', $field) !== 1) {
            throw new InvalidArgumentException('Invalid issue.');
        }
    }

    /**
     * An error.
     */
    public static function error(string $code, string $field = ''): self
    {
        return new self($code, $field, Severity::Error);
    }

    /**
     * A warning.
     */
    public static function warning(string $code, string $field = ''): self
    {
        return new self($code, $field, Severity::Warning);
    }

    /**
     * The stored form.
     *
     * @return array{code: string, field: string, severity: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'field' => $this->field, 'severity' => $this->severity->value];
    }

    /**
     * The issue of a stored form, or null when malformed.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $code     = $data['code'] ?? null;
        $field    = $data['field'] ?? null;
        $severity = is_string($data['severity'] ?? null) ? Severity::tryFrom($data['severity']) : null;
        if (!is_string($code) || !is_string($field) || $severity === null) {
            return null;
        }
        try {
            return new self($code, $field, $severity);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
