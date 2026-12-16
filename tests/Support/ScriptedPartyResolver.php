<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Throwable;

/**
 * {@see PartyResolverInterface} answering scripted candidates per role (or throwing); records the questions.
 */
final class ScriptedPartyResolver implements PartyResolverInterface
{
    /** @var array<string, list<mixed>|Throwable> role => candidates, or the error to throw */
    public array $answers = [];

    /** @var list<array{string, string, string, string, Party}> tenant, actor, type, role, party */
    public array $calls = [];

    public function resolve(TenantId $tenant, ActorId $actor, string $documentType, string $role, Party $party): array
    {
        $this->calls[] = [$tenant->value, $actor->value, $documentType, $role, $party];
        $answer        = $this->answers[$role] ?? [];
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        /* @phpstan-ignore return.type (deliberately untrusted: the matcher filters non-matches) */
        return $answer;
    }
}
