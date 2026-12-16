<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Where an engine runs. `parser`: deterministic reading of a structured file or text layer (tried first, free);
 * `local`: on this host (OCR); `remote`: a third-party service (opt-in, capped, document leaves the host).
 */
enum EngineKind: string
{
    case Parser = 'parser';
    case Local  = 'local';
    case Remote = 'remote';
}
