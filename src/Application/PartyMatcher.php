<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_filter;
use function array_slice;
use function array_values;
use function usort;

/**
 * Asks the host's party resolver for candidates of every party of a payload (as the uploader), keeping the best
 * {@see PartyMatch::MAX_PER_PARTY} of each, best first. A failing resolver is logged (class only) and skipped.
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
     * The candidates by party role.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, list<PartyMatch>>
     */
    public function match(TenantId $tenant, ActorId $actor, DocumentTypeInterface $type, array $payload): array
    {
        $matches = [];
        foreach ($type->parties($payload) as $role => $party) {
            try {
                $candidates = $this->resolver->resolve($tenant, $actor, $type->name(), $role, $party);
            } catch (Throwable $e) {
                $this->logger->warning('Document extract: the party resolver failed.', ['exception_class' => $e::class, 'role' => $role]);
                continue;
            }
            $valid = [];
            foreach ($candidates as $candidate) {
                if ($candidate instanceof PartyMatch) {
                    $valid[] = $candidate;
                }
            }
            if ($valid === []) {
                continue;
            }
            usort($valid, static fn (PartyMatch $a, PartyMatch $b): int => $b->confidence <=> $a->confidence);
            $matches[$role] = array_slice($valid, 0, PartyMatch::MAX_PER_PARTY);
        }

        return $matches;
    }

    /**
     * The candidates without one host record (it was unlinked or erased); roles left empty are dropped.
     *
     * @param array<string, list<PartyMatch>> $matches
     *
     * @return array<string, list<PartyMatch>>
     */
    public static function without(array $matches, SubjectRef $subject): array
    {
        $out = [];
        foreach ($matches as $role => $candidates) {
            $kept = array_values(array_filter($candidates, static fn (PartyMatch $m): bool => !$m->subject->equals($subject)));
            if ($kept !== []) {
                $out[$role] = $kept;
            }
        }

        return $out;
    }
}
