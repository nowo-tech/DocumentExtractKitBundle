<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use DateTimeImmutable;
use InvalidArgumentException;

use function preg_match;
use function strlen;

/**
 * The budget guard's answer: granted (with an opaque reservation id to settle or release), or denied with the cap
 * that refused (`tenant_day_calls`, `org_month_cost`, `user_day_tokens`… — a code the review page and the audit
 * show) and, when known, when to try again.
 */
final readonly class BudgetDecision
{
    /**
     * @param string|null $reason denial code, `[a-z][a-z0-9_]{0,63}`
     * @param string|null $reservationId opaque id of a granted reservation (null: nothing to settle)
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public bool $granted,
        public ?string $reason = null,
        public ?DateTimeImmutable $retryAfter = null,
        public ?string $reservationId = null,
    ) {
        if ($reason !== null && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason) !== 1) {
            throw new InvalidArgumentException('Invalid budget reason.');
        }
        if ($reservationId !== null && ($reservationId === '' || strlen($reservationId) > 255)) {
            throw new InvalidArgumentException('Invalid reservation id.');
        }
    }

    /**
     * A grant.
     */
    public static function grant(?string $reservationId = null): self
    {
        return new self(true, null, null, $reservationId);
    }

    /**
     * A denial.
     */
    public static function deny(string $reason, ?DateTimeImmutable $retryAfter = null): self
    {
        return new self(false, $reason, $retryAfter);
    }
}
