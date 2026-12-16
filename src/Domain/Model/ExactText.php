<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function preg_match;
use function sprintf;
use function strlen;

/**
 * Checks of exact-key identifiers (REQ-SEC-006): never trimmed or case-folded, compared byte for byte, bounded.
 */
final class ExactText
{
    /**
     * Returns `$value` when it is 1 to `$max` bytes of printable ASCII without leading or trailing white space.
     *
     * @throws InvalidArgumentException
     */
    public static function check(string $value, int $max, string $what): string
    {
        if ($value === '' || strlen($value) > $max || preg_match('/\A[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?\z/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid %s.', $what));
        }

        return $value;
    }
}
