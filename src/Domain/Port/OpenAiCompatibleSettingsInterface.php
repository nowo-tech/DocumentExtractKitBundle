<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The settings of the local vision model engine (`openai_compatible`): its model id and its optional API key, per
 * tenant. A separate port so that a host's own {@see DocumentExtractKitConfigProviderInterface} keeps working
 * unchanged: when the host provider also implements this interface it answers these settings too, else the bundle's
 * own source (configuration or runtime settings) answers them. Asked on every use, never cached; {@see Settings}
 * checks every answer.
 */
interface OpenAiCompatibleSettingsInterface
{
    /**
     * Model id sent to the endpoint (null = not configured: the engine is unavailable).
     */
    public function openAiCompatibleModel(TenantId $tenant): ?string;

    /**
     * API key sent as a bearer token to the configured base URL only (secret; null = the endpoint needs none). Never
     * cached, never logged.
     */
    public function openAiCompatibleApiKey(TenantId $tenant): ?string;
}
