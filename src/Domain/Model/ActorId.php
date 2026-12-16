<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;

/**
 * Who uploaded or reviewed a document (a user identifier, `cli:<name>`, `system`): 1–128 printable ASCII bytes,
 * compared exactly. Personal data: erased or exported through {@see PersonalData}.
 */
final readonly class ActorId
{
    /** Longest id. */
    public const MAX = 128;

    /** The actor of unattended work (Messenger, scheduler). */
    public const SYSTEM = 'system';

    public string $value;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(string $value)
    {
        $this->value = ExactText::check($value, self::MAX, 'actor id');
    }
}
