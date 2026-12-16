<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Throwable;

/**
 * An extraction engine could not read the document. {@see self::$transient} failures (timeout, rate limit, overload,
 * connection) may succeed later; the others will not. The reason is a static code (`timeout`, `refused`, `rejected`,
 * `truncated`, `invalid_output`, `process`, `unavailable`…), never the engine's own message.
 */
final class EngineFailedException extends DocumentExtractKitException
{
    /**
     * @param string $reason static reason code
     * @param bool $transient whether a later retry may succeed
     * @param bool $reachedProvider whether a remote call reached the provider (false: the budget reservation is released)
     * @param EngineUsage|null $usage what the failed call consumed, when known
     */
    public function __construct(
        public readonly string $reason,
        public readonly bool $transient = false,
        ?Throwable $previous = null,
        public readonly bool $reachedProvider = true,
        public readonly ?EngineUsage $usage = null,
    ) {
        parent::__construct('The extraction engine failed (' . $reason . ').', 0, $previous);
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_005';
    }
}
