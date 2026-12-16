<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

/**
 * Severity of a validation issue: an `error` means the data is inconsistent, a `warning` that a person should look.
 */
enum Severity: string
{
    case Error   = 'error';
    case Warning = 'warning';
}
