<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Input\InputInterface;

use function is_string;

/**
 * The `--tenant` option of the commands: required when `tenant.required` is on (multi-tenant hosts: never fall back
 * to a default tenant), else defaulting to `tenant.default`.
 */
final class TenantOption
{
    /**
     * The tenant of the input.
     *
     * @param string|null $default null when a tenant is required
     *
     * @throws InvalidArgumentException when it is missing or malformed
     */
    public static function of(InputInterface $input, ?string $default): TenantId
    {
        $value = $input->getOption('tenant');
        $value = is_string($value) && $value !== '' ? $value : $default;

        return $value === null ? throw new InvalidArgumentException('The --tenant option is required.') : new TenantId($value);
    }
}
