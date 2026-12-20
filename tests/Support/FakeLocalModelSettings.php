<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;
use RuntimeException;

/**
 * {@see OpenAiCompatibleSettingsInterface} with public values (changed between calls like a rotated key) and a switch
 * that makes every method throw.
 */
final class FakeLocalModelSettings implements OpenAiCompatibleSettingsInterface
{
    public bool $fail = false;

    public function __construct(public ?string $model = 'local-vision-7b', public ?string $apiKey = null)
    {
    }

    public function openAiCompatibleModel(TenantId $tenant): ?string
    {
        return $this->fail ? throw new RuntimeException('settings down') : $this->model;
    }

    public function openAiCompatibleApiKey(TenantId $tenant): ?string
    {
        return $this->fail ? throw new RuntimeException('settings down') : $this->apiKey;
    }
}
