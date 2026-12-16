<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * What an actor wants to do, checked by {@see AccessCheckerInterface} (with the document when there is one).
 */
enum DocumentAction: string
{
    case View    = 'view';
    case Upload  = 'upload';
    case Review  = 'review';
    case Approve = 'approve';
    case Link    = 'link';
    case Erase   = 'erase';
    case Export  = 'export';
}
