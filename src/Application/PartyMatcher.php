<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Asks the host's {@see PartyResolverInterface} about every party of a payload. A resolver failure leaves that party
 * unmatched (logged by class only): matching is a convenience and never blocks a document.
 */
final readonly class PartyMatcher
{
    /**
     * Collaborators.
     */
    public function __construct(private PartyResolverInterface $resolver, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * The matches by party role.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, PartyMatch>
     */
    public function match(TenantId $tenant, DocumentTypeInterface $type, array $payload): array
    {
        $matches = [];
        foreach ($type->parties($payload) as $role => $party) {
            try {
                $match = $this->resolver->resolve($tenant, $type->name(), $role, $party);
            } catch (Throwable $e) {
                $this->logger->warning('Document extract: the party resolver failed.', ['exception_class' => $e::class, 'role' => $role]);
                continue;
            }
            if ($match !== null) {
                $matches[$role] = $match;
            }
        }

        return $matches;
    }
}
