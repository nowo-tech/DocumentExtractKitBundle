<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\SettingsCatalog;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeLocalModelSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function str_repeat;

use const INF;
use const NAN;

/**
 * Settings clamp every provider answer, fail closed on remote caps and fall back to documented defaults.
 */
#[CoversClass(Settings::class)]
#[CoversClass(SettingsCatalog::class)]
final class SettingsTest extends TestCase
{
    private TenantId $tenant;

    protected function setUp(): void
    {
        $this->tenant = new TenantId('acme');
    }

    public function testEnvOnlySwitchesKeepTheirDefaults(): void
    {
        $settings = new Settings(new FakeConfigProvider());

        self::assertFalse($settings->remoteEnabled);
        self::assertSame(3, $settings->maxAttempts);
        self::assertSame(300, $settings->retryDelay);
        self::assertSame(20, $settings->remoteMaxPages);
        self::assertSame(1800, $settings->processingLease);
        self::assertSame(10, $settings->maxSubjects);
        self::assertFalse($settings->reuseDuplicates);
    }

    public function testPassesValuesWithinBounds(): void
    {
        $settings = new Settings(new FakeConfigProvider(remoteDailyCalls: 7, remoteDailyPages: 70, maxPages: 30, maxBytes: 2048, retentionDays: 10, dataRetentionDays: 5));

        self::assertSame(7, $settings->remoteDailyCalls($this->tenant));
        self::assertSame(70, $settings->remoteDailyPages($this->tenant));
        self::assertSame(30, $settings->maxPages($this->tenant));
        self::assertSame(2048, $settings->maxBytes($this->tenant));
        self::assertSame(10, $settings->retentionDays($this->tenant));
        self::assertSame(5, $settings->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Approved));
    }

    public function testClampsOutOfBoundValues(): void
    {
        $low  = new Settings(new FakeConfigProvider(remoteDailyCalls: -5, remoteDailyPages: -1, maxPages: 0, maxBytes: 1, retentionDays: 0, dataRetentionDays: -3));
        $high = new Settings(new FakeConfigProvider(remoteDailyCalls: 10 ** 9, remoteDailyPages: 10 ** 9, maxPages: 10 ** 6, maxBytes: 10 ** 12, retentionDays: 10 ** 6, dataRetentionDays: 10 ** 6));

        self::assertSame(0, $low->remoteDailyCalls($this->tenant));
        self::assertSame(0, $low->remoteDailyPages($this->tenant));
        self::assertSame(1, $low->maxPages($this->tenant));
        self::assertSame(1024, $low->maxBytes($this->tenant));
        self::assertSame(1, $low->retentionDays($this->tenant));
        self::assertSame(0, $low->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Rejected));

        self::assertSame(100000, $high->remoteDailyCalls($this->tenant));
        self::assertSame(1000000, $high->remoteDailyPages($this->tenant));
        self::assertSame(500, $high->maxPages($this->tenant));
        self::assertSame(104857600, $high->maxBytes($this->tenant));
        self::assertSame(3650, $high->retentionDays($this->tenant));
        self::assertSame(36500, $high->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Rejected));
    }

    public function testFailingProviderFailsClosedOnRemoteCapsAndFallsBackElsewhere(): void
    {
        $provider       = new FakeConfigProvider();
        $provider->fail = true;
        $settings       = new Settings($provider);

        self::assertSame(0, $settings->remoteDailyCalls($this->tenant));
        self::assertSame(0, $settings->remoteDailyPages($this->tenant));
        self::assertSame(20, $settings->maxPages($this->tenant));
        self::assertSame(20971520, $settings->maxBytes($this->tenant));
        self::assertSame(90, $settings->retentionDays($this->tenant));
        self::assertSame(180, $settings->pendingRetentionDays($this->tenant));
        self::assertSame(0, $settings->dataRetentionDays($this->tenant, 'fake', ExtractionStatus::Failed));
        self::assertSame(Settings::DEFAULT_ACCEPT, $settings->acceptConfidence($this->tenant));
        self::assertSame(Settings::DEFAULT_MODEL, $settings->anthropicModel($this->tenant));
        self::assertNull($settings->anthropicApiKey($this->tenant));
        $options = $settings->exportOptions($this->tenant, true);
        self::assertSame([',', '.', true], [$options->delimiter, $options->decimal, $options->bom]);
    }

    public function testPurgeDates(): void
    {
        $provider                                       = new FakeConfigProvider(retentionDays: 30, pendingRetentionDays: 5000);
        $provider->dataRetentionByType['fake:rejected'] = 7;
        $settings                                       = new Settings($provider);
        $at                                             = new DateTimeImmutable('2026-01-01 10:00:00');

        self::assertSame('2026-01-31 10:00:00', $settings->sourcePurgeAfter($this->tenant, $at)->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-08 10:00:00', $settings->dataPurgeAfter($this->tenant, 'fake', ExtractionStatus::Rejected, $at)?->format('Y-m-d H:i:s'));
        self::assertNull($settings->dataPurgeAfter($this->tenant, 'fake', ExtractionStatus::Approved, $at));
        self::assertSame('2035-12-30 10:00:00', $settings->reviewExpiresAfter($this->tenant, $at)->format('Y-m-d H:i:s'), 'clamped to 3650 days');
    }

    /**
     * @return iterable<string, array{float, float}>
     */
    public static function acceptCases(): iterable
    {
        yield 'kept' => [0.7, 0.7];
        yield 'rounded' => [0.12345, 0.123];
        yield 'too low' => [-1.0, 0.0];
        yield 'too high' => [3.0, 1.0];
        yield 'nan' => [NAN, Settings::DEFAULT_ACCEPT];
        yield 'infinite' => [INF, Settings::DEFAULT_ACCEPT];
    }

    #[DataProvider('acceptCases')]
    public function testAcceptConfidence(float $given, float $expected): void
    {
        self::assertSame($expected, (new Settings(new FakeConfigProvider(acceptConfidence: $given)))->acceptConfidence($this->tenant));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function dialectCases(): iterable
    {
        yield 'semicolon comma' => [';', ',', ';', ','];
        yield 'tab' => ["\t", '.', "\t", '.'];
        yield 'bad delimiter' => [':', '.', ',', '.'];
        yield 'bad decimal' => [';', ';', ',', '.'];
        yield 'same characters' => [',', ',', ',', '.'];
    }

    #[DataProvider('dialectCases')]
    public function testExportOptions(string $delimiter, string $decimal, string $expectedDelimiter, string $expectedDecimal): void
    {
        $options = (new Settings(new FakeConfigProvider(csvDelimiter: $delimiter, csvDecimal: $decimal)))->exportOptions($this->tenant);

        self::assertSame([$expectedDelimiter, $expectedDecimal, false], [$options->delimiter, $options->decimal, $options->bom]);
    }

    public function testAnthropicModelFallsBackOnImplausibleIds(): void
    {
        self::assertSame('claude-opus-5-5', (new Settings(new FakeConfigProvider(anthropicModel: 'claude-opus-5-5')))->anthropicModel($this->tenant));
        self::assertSame(Settings::DEFAULT_MODEL, (new Settings(new FakeConfigProvider(anthropicModel: 'Bad Model')))->anthropicModel($this->tenant));
        self::assertSame(Settings::DEFAULT_MODEL, (new Settings(new FakeConfigProvider(anthropicModel: 'ab')))->anthropicModel($this->tenant));
    }

    public function testAnthropicApiKeyIsTrimmedAndRefusedWhenBlankOrWithControlCharacters(): void
    {
        $key = 'sk-ant-REDACTED-TEST';

        self::assertSame($key, (new Settings(new FakeConfigProvider(anthropicApiKey: '  ' . $key . "\n")))->anthropicApiKey($this->tenant));
        self::assertNull((new Settings(new FakeConfigProvider(anthropicApiKey: null)))->anthropicApiKey($this->tenant));
        self::assertNull((new Settings(new FakeConfigProvider(anthropicApiKey: '   ')))->anthropicApiKey($this->tenant));
        self::assertNull((new Settings(new FakeConfigProvider(anthropicApiKey: 'sk-a b')))->anthropicApiKey($this->tenant));
        self::assertNull((new Settings(new FakeConfigProvider(anthropicApiKey: 'sk-' . "a\x7Fb")))->anthropicApiKey($this->tenant));
    }

    public function testLocalModelSettingsComeFromTheBundleSourceUnlessTheProviderAnswersThem(): void
    {
        $own = new FakeLocalModelSettings('local-vision', 'local-test-key');
        self::assertSame('local-vision', (new Settings(new FakeConfigProvider(), engineSettings: $own))->openAiCompatibleModel($this->tenant));
        self::assertSame('local-test-key', (new Settings(new FakeConfigProvider(), engineSettings: $own))->openAiCompatibleApiKey($this->tenant));
        self::assertNull((new Settings(new FakeConfigProvider()))->openAiCompatibleModel($this->tenant), 'no source, no engine');
        self::assertNull((new Settings(new FakeConfigProvider()))->openAiCompatibleApiKey($this->tenant));

        $host = new ConfiguredConfigProvider(openAiCompatibleModel: 'host-model', openAiCompatibleApiKey: 'host-key');
        $both = new Settings($host, engineSettings: $own);
        self::assertSame('host-model', $both->openAiCompatibleModel($this->tenant), 'a provider implementing the port answers');
        self::assertSame('host-key', $both->openAiCompatibleApiKey($this->tenant));
    }

    public function testTheAutoApprovalThresholdComesFromTheProviderOrTheConfigurationAndFailsClosed(): void
    {
        self::assertSame(0.98, (new Settings(new ConfiguredConfigProvider()))->autoApprovalMinConfidence($this->tenant), 'the default');
        self::assertSame(0.95, (new Settings(new ConfiguredConfigProvider(), autoApprovalMinConfidence: 0.95))->autoApprovalMinConfidence($this->tenant), 'a provider without the port: the configuration');

        $host                                 = new FakeConfigProvider();
        $host->autoApprovalThresholds['acme'] = 0.9912;
        self::assertSame(0.991, (new Settings($host, autoApprovalMinConfidence: 0.95))->autoApprovalMinConfidence($this->tenant), 'the provider answers, 3 decimals');
        $host->autoApprovalThresholds['acme'] = 0.1;
        self::assertSame(Settings::AUTO_APPROVAL_FLOOR, (new Settings($host))->autoApprovalMinConfidence($this->tenant), 'never below the floor');
        $host->autoApprovalThresholds['acme'] = 7.0;
        self::assertSame(1.0, (new Settings($host))->autoApprovalMinConfidence($this->tenant));
        $host->autoApprovalThresholds['acme'] = NAN;
        self::assertNull((new Settings($host))->autoApprovalMinConfidence($this->tenant), 'not a number: off');
        $host->fail = true;
        self::assertNull((new Settings($host))->autoApprovalMinConfidence($this->tenant), 'a failing provider: off');
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function localModels(): iterable
    {
        yield 'plain' => ['local-vision-7b', 'local-vision-7b'];
        yield 'with tag and org' => [' org/Vision-7B-Instruct:q4_K_M ', 'org/Vision-7B-Instruct:q4_K_M'];
        yield 'null' => [null, null];
        yield 'blank' => ['  ', null];
        yield 'space inside' => ['local vision', null];
        yield 'leading dot' => ['.hidden', null];
        yield 'too long' => [str_repeat('a', 129), null];
    }

    #[DataProvider('localModels')]
    public function testLocalModelIdsAreChecked(?string $given, ?string $expected): void
    {
        self::assertSame($expected, (new Settings(new FakeConfigProvider(), engineSettings: new FakeLocalModelSettings($given)))->openAiCompatibleModel($this->tenant));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function localKeys(): iterable
    {
        yield 'plain' => ['local-test-key', 'local-test-key'];
        yield 'trimmed' => ["  local-test-key\n", 'local-test-key'];
        yield 'null' => [null, null];
        yield 'blank' => [' ', null];
        yield 'space inside' => ['local key', null];
        yield 'control' => ["local\x7Fkey", null];
        yield 'non-ASCII' => ['local-kéy', null];
        yield 'too long' => [str_repeat('k', 513), null];
        yield 'longest' => [str_repeat('k', 512), str_repeat('k', 512)];
    }

    #[DataProvider('localKeys')]
    public function testLocalApiKeysAreChecked(?string $given, ?string $expected): void
    {
        self::assertSame($expected, (new Settings(new FakeConfigProvider(), engineSettings: new FakeLocalModelSettings('m-1', $given)))->openAiCompatibleApiKey($this->tenant));
    }

    public function testAFailingLocalModelSourceTurnsTheEngineOff(): void
    {
        $failing       = new FakeLocalModelSettings('local-vision', 'local-test-key');
        $failing->fail = true;
        $settings      = new Settings(new FakeConfigProvider(), engineSettings: $failing);

        self::assertNull($settings->openAiCompatibleModel($this->tenant));
        self::assertNull($settings->openAiCompatibleApiKey($this->tenant));
    }

    public function testCatalogueListsEverySettingWithItsShape(): void
    {
        $catalog = SettingsCatalog::settings();

        foreach (array_keys(Settings::BOUNDS) as $name) {
            self::assertArrayHasKey($name, $catalog);
        }
        self::assertTrue($catalog['anthropic_api_key']['secret']);
        self::assertTrue($catalog['openai_compatible_api_key']['secret']);
        self::assertFalse($catalog['openai_compatible_model']['env_only']);
        self::assertTrue($catalog['openai_compatible_base_url']['env_only']);
        self::assertTrue($catalog['openai_compatible_allow_private']['env_only']);
        self::assertTrue($catalog['openai_compatible_allow_http']['env_only']);
        self::assertTrue($catalog['remote_enabled']['env_only']);
        self::assertFalse($catalog['max_pages']['env_only']);
        self::assertSame(Settings::DEFAULT_MODEL, $catalog['anthropic_model']['default']);
        foreach ($catalog as $row) {
            self::assertSame(['type', 'default', 'secret', 'env_only', 'path'], array_keys($row));
        }
    }
}
