<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Config;

use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The bundle-configuration settings provider: same values for every tenant.
 */
#[CoversClass(ConfiguredConfigProvider::class)]
final class ConfiguredConfigProviderTest extends TestCase
{
    public function testDefaults(): void
    {
        $provider = new ConfiguredConfigProvider();
        $tenant   = new TenantId('acme');

        self::assertSame(0, $provider->remoteDailyCalls($tenant));
        self::assertSame(0, $provider->remoteDailyPages($tenant));
        self::assertSame(20, $provider->maxPages($tenant));
        self::assertSame(20971520, $provider->maxBytes($tenant));
        self::assertSame(90, $provider->retentionDays($tenant));
        self::assertSame(0, $provider->dataRetentionDays($tenant, 'invoice', ExtractionStatus::Approved));
        self::assertSame(0.85, $provider->acceptConfidence($tenant));
        self::assertSame(',', $provider->csvDelimiter($tenant));
        self::assertSame('.', $provider->csvDecimal($tenant));
        self::assertSame('claude-haiku-5-5', $provider->anthropicModel($tenant));
        self::assertNull($provider->anthropicApiKey($tenant));
        self::assertNull($provider->openAiCompatibleModel($tenant));
        self::assertNull($provider->openAiCompatibleApiKey($tenant));
    }

    public function testConfiguredValuesAreReturnedForEveryTenant(): void
    {
        $key      = 'sk-ant-REDACTED-TEST';
        $provider = new ConfiguredConfigProvider(5, 50, 8, 2048, 30, 45, 'model-x', $key, ['approved' => 365, 'failed' => 7], 0.9, ';', ',', 'local-vision', 'local-test-key');

        foreach ([new TenantId('acme'), new TenantId('globex')] as $tenant) {
            self::assertSame(5, $provider->remoteDailyCalls($tenant));
            self::assertSame(50, $provider->remoteDailyPages($tenant));
            self::assertSame(8, $provider->maxPages($tenant));
            self::assertSame(2048, $provider->maxBytes($tenant));
            self::assertSame(30, $provider->retentionDays($tenant));
            self::assertSame(45, $provider->pendingRetentionDays($tenant));
            self::assertSame(0.9, $provider->acceptConfidence($tenant));
            self::assertSame(';', $provider->csvDelimiter($tenant));
            self::assertSame(',', $provider->csvDecimal($tenant));
            self::assertSame('model-x', $provider->anthropicModel($tenant));
            self::assertSame($key, $provider->anthropicApiKey($tenant));
            self::assertSame('local-vision', $provider->openAiCompatibleModel($tenant));
            self::assertSame('local-test-key', $provider->openAiCompatibleApiKey($tenant));
            self::assertSame(365, $provider->dataRetentionDays($tenant, 'invoice', ExtractionStatus::Approved));
            self::assertSame(7, $provider->dataRetentionDays($tenant, 'invoice', ExtractionStatus::Failed));
            self::assertSame(0, $provider->dataRetentionDays($tenant, 'invoice', ExtractionStatus::Rejected), 'a status without a figure is kept');
        }
    }
}
