<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * What an actor wants to do, checked by {@see AccessCheckerInterface}.
 */
enum DocumentAction: string
{
    case View   = 'view';
    case Upload = 'upload';
    case Review = 'review';
    case Export = 'export';
}
