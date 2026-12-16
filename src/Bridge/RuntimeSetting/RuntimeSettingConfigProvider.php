<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting;

use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use UnexpectedValueException;

use function is_int;
use function is_string;

/**
 * The settings port answered by nowo-tech/runtime-setting-contract: each setting has a registered definition whose
 * `runtime.<setting>.source` the host chose (`env`, `db`, `db_then_env`). The resolver keeps a value for one unit of
 * work only (cleared at every request, command and message boundary) and caches nothing secret across requests; a
 * value changed in the database reaches a long-running worker without a restart. The contract's types stay in this
 * adapter (REQ-ARCH-001 rule 3). A failure or a value of the wrong type throws; {@see \Nowo\DocumentExtractKitBundle\Application\Settings}
 * then applies the documented fallback (limits) or fails closed (remote caps, API key).
 */
final readonly class RuntimeSettingConfigProvider implements DocumentExtractKitConfigProviderInterface
{
    /**
     * @param array<string, RuntimeSettingDefinition> $definitions setting name => definition
     */
    public function __construct(private RuntimeSettingResolver $resolver, private array $definitions)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyCalls(): int
    {
        return $this->int('remote_daily_calls');
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyPages(): int
    {
        return $this->int('remote_daily_pages');
    }

    /**
     * {@inheritDoc}
     */
    public function maxPages(): int
    {
        return $this->int('max_pages');
    }

    /**
     * {@inheritDoc}
     */
    public function maxBytes(): int
    {
        return $this->int('max_bytes');
    }

    /**
     * {@inheritDoc}
     */
    public function retentionDays(): int
    {
        return $this->int('retention_days');
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicModel(): string
    {
        $value = $this->value('anthropic_model');

        return is_string($value) ? $value : throw new UnexpectedValueException('The setting anthropic_model is not a string.');
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicApiKey(): ?string
    {
        $value = $this->value('anthropic_api_key');

        return is_string($value) ? $value : null;
    }

    /**
     * An integer setting.
     */
    private function int(string $name): int
    {
        $value = $this->value($name);

        return is_int($value) ? $value : throw new UnexpectedValueException('The setting ' . $name . ' is not an integer.');
    }

    /**
     * The resolved value of a setting.
     */
    private function value(string $name): string|int|float|bool|null
    {
        $definition = $this->definitions[$name] ?? throw new UnexpectedValueException('Unknown setting ' . $name . '.');

        return $this->resolver->get($definition);
    }
}
