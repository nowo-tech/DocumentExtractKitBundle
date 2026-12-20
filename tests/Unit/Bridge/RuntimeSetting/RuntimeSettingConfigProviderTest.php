<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Bridge\RuntimeSetting;

use Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Runtime settings serve the instance-wide values; the others come from the configured provider.
 */
#[CoversClass(RuntimeSettingConfigProvider::class)]
final class RuntimeSettingConfigProviderTest extends TestCase
{
    private TenantId $tenant;

    protected function setUp(): void
    {
        $this->tenant = new TenantId('acme');
    }

    public function testServesTheRuntimeSettings(): void
    {
        $key      = 'sk-ant-REDACTED-TEST';
        $provider = $this->provider([
            'remote_daily_calls'     => [RuntimeSettingType::Int, 11],
            'remote_daily_pages'     => [RuntimeSettingType::Int, 22],
            'max_pages'              => [RuntimeSettingType::Int, 33],
            'max_bytes'              => [RuntimeSettingType::Int, 4096],
            'retention_days'         => [RuntimeSettingType::Int, 55],
            'pending_retention_days' => [RuntimeSettingType::Int, 66],
            'anthropic_model'        => [RuntimeSettingType::String, 'claude-opus-5-5'],
            'anthropic_api_key'      => [RuntimeSettingType::String, $key],
        ]);

        self::assertSame(11, $provider->remoteDailyCalls($this->tenant));
        self::assertSame(22, $provider->remoteDailyPages($this->tenant));
        self::assertSame(33, $provider->maxPages($this->tenant));
        self::assertSame(4096, $provider->maxBytes($this->tenant));
        self::assertSame(55, $provider->retentionDays($this->tenant));
        self::assertSame(66, $provider->pendingRetentionDays($this->tenant));
        self::assertSame('claude-opus-5-5', $provider->anthropicModel($this->tenant));
        self::assertSame($key, $provider->anthropicApiKey($this->tenant));
    }

    public function testFallsBackToTheConfiguredProviderForTheOtherSettings(): void
    {
        $configured                                       = new FakeConfigProvider(dataRetentionDays: 9, acceptConfidence: 0.7, csvDelimiter: ';', csvDecimal: ',');
        $configured->dataRetentionByType['fake:rejected'] = 3;
        $provider                                         = $this->provider([], $configured);

        self::assertSame(3, $provider->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Rejected));
        self::assertSame(9, $provider->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Approved));
        self::assertSame(0.7, $provider->acceptConfidence($this->tenant));
        self::assertSame(';', $provider->csvDelimiter($this->tenant));
        self::assertSame(',', $provider->csvDecimal($this->tenant));
    }

    public function testServesTheLocalModelSettings(): void
    {
        $provider = $this->provider([
            'openai_compatible_model'   => [RuntimeSettingType::String, 'local-vision'],
            'openai_compatible_api_key' => [RuntimeSettingType::String, 'local-test-key'],
        ]);
        self::assertSame('local-vision', $provider->openAiCompatibleModel($this->tenant));
        self::assertSame('local-test-key', $provider->openAiCompatibleApiKey($this->tenant));

        $unset = $this->provider(['openai_compatible_model' => [RuntimeSettingType::String, null], 'openai_compatible_api_key' => [RuntimeSettingType::String, null]]);
        self::assertNull($unset->openAiCompatibleModel($this->tenant));
        self::assertNull($unset->openAiCompatibleApiKey($this->tenant));
    }

    public function testAnUnsetApiKeyIsNull(): void
    {
        self::assertNull($this->provider(['anthropic_api_key' => [RuntimeSettingType::String, null]])->anthropicApiKey($this->tenant));
    }

    public function testRefusesAValueOfTheWrongType(): void
    {
        $provider = $this->provider(['max_pages' => [RuntimeSettingType::String, '20'], 'anthropic_model' => [RuntimeSettingType::Int, 5]]);

        try {
            $provider->maxPages($this->tenant);
            self::fail('Expected a refusal.');
        } catch (UnexpectedValueException $e) {
            self::assertSame('The setting max_pages is not an integer.', $e->getMessage());
        }
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The setting anthropic_model is not a string.');
        $provider->anthropicModel($this->tenant);
    }

    public function testRefusesAnUndefinedSetting(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown setting retention_days.');
        $this->provider([])->retentionDays($this->tenant);
    }

    /**
     * @param array<string, array{RuntimeSettingType, int|string|null}> $values
     */
    private function provider(array $values, ?FakeConfigProvider $configured = null): RuntimeSettingConfigProvider
    {
        $definitions = [];
        foreach ($values as $name => [$type, $value]) {
            $definitions[$name] = new RuntimeSettingDefinition('document_extract.' . $name, $type, configured: $value);
        }

        return new RuntimeSettingConfigProvider(new RuntimeSettingResolver(new InMemoryRuntimeSettingStore()), $definitions, $configured ?? new FakeConfigProvider());
    }
}
