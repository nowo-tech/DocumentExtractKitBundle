<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedPartyResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_keys;
use function array_map;

/**
 * The matcher asks the resolver per party as the uploader, keeps at most five valid matches, best first.
 */
#[CoversClass(PartyMatcher::class)]
final class PartyMatcherTest extends TestCase
{
    public function testKeepsTheBestFiveSortedAndDropsNonMatches(): void
    {
        $resolver                    = new ScriptedPartyResolver();
        $resolver->answers['vendor'] = [
            self::match('1', 0.2),
            'not a match',
            self::match('2', 0.9),
            self::match('3', 0.5),
            self::match('4', 0.7),
            self::match('5', 0.1),
            self::match('6', 0.95),
            self::match('7', 0.3),
        ];
        $matches = (new PartyMatcher($resolver))->match(new TenantId('acme'), new ActorId('alice'), new FakeDocumentType(), ['vendor' => ['name' => 'Acme SL', 'tax_id' => 'B12345678']]);

        self::assertSame(['vendor'], array_keys($matches));
        self::assertSame(['6', '2', '4', '3', '7'], array_map(static fn (PartyMatch $m): string => $m->subject->id, $matches['vendor']));
        self::assertSame([['acme', 'alice', 'fake', 'vendor']], array_map(static fn (array $c): array => [$c[0], $c[1], $c[2], $c[3]], $resolver->calls));
        self::assertSame('Acme SL', $resolver->calls[0][4]->name);
    }

    public function testSkipsRolesWithoutCandidates(): void
    {
        $matches = (new PartyMatcher(new ScriptedPartyResolver()))->match(new TenantId('acme'), new ActorId('alice'), new FakeDocumentType(), ['vendor' => ['name' => 'Acme']]);

        self::assertSame([], $matches);
    }

    public function testNoPartiesNoQuestions(): void
    {
        $resolver = new ScriptedPartyResolver();
        self::assertSame([], (new PartyMatcher($resolver))->match(new TenantId('acme'), new ActorId('alice'), new FakeDocumentType(), ['total' => '1']));
        self::assertSame([], $resolver->calls);
    }

    public function testLogsAndSkipsAFailingResolver(): void
    {
        $resolver                    = new ScriptedPartyResolver();
        $resolver->answers['vendor'] = new RuntimeException('down');
        $logger                      = new RecordingLogger();

        $matches = (new PartyMatcher($resolver, $logger))->match(new TenantId('acme'), new ActorId('alice'), new FakeDocumentType(), ['vendor' => ['name' => 'Acme']]);

        self::assertSame([], $matches);
        self::assertSame(['warning: Document extract: the party resolver failed.'], $logger->lines());
        self::assertSame(['exception_class' => RuntimeException::class, 'role' => 'vendor'], $logger->records[0][2]);
    }

    public function testWithoutDropsOneRecordAndEmptyRoles(): void
    {
        $matches = ['vendor' => [self::match('1', 0.9), self::match('2', 0.5)], 'customer' => [self::match('1', 0.8)]];

        $left = PartyMatcher::without($matches, new SubjectRef('supplier', '1'));

        self::assertSame(['vendor'], array_keys($left));
        self::assertSame(['2'], array_map(static fn (PartyMatch $m): string => $m->subject->id, $left['vendor']));
        self::assertSame($matches, PartyMatcher::without($matches, new SubjectRef('supplier', '9')));
    }

    private static function match(string $id, float $confidence): PartyMatch
    {
        return new PartyMatch(new SubjectRef('supplier', $id), $confidence, PartyMatch::NAME_SIMILAR);
    }
}
