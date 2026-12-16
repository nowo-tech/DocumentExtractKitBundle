<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An erasure that leaves rows behind (concurrent changes kept winning) is reported and fails the command.
 */
#[CoversClass(PersonalDataCommand::class)]
final class PersonalDataCommandTest extends TestCase
{
    public function testRowsLeftAfterTheRetriesFailTheCommand(): void
    {
        $store = new InMemoryExtractionStore();
        $store->put(Extractions::make(1, uploadedBy: 'alice'));
        $store->updateOutcomes = [false, false, false];
        $sources               = new TempDirSourceFileStore();
        $command               = new PersonalDataCommand(new PersonalData($store, $sources, new SequentialIdGenerator(), new ImmediateWriteRunner(), new RecordingEventDispatcher(), new Auditor(new RecordingAuditSink()), new MockClock(Extractions::NOW)), 'acme');
        $tester                = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['scope' => 'actor', 'value' => 'alice', '--erase' => true]));
        self::assertStringContainsString('1 document(s) kept changing concurrently and were not erased; run the command again.', $tester->getDisplay());
        $sources->cleanUp();
    }

    public function testPartySearchWithoutPartyKeysFailsWithTheReason(): void
    {
        $sources = new TempDirSourceFileStore();
        $command = new PersonalDataCommand(new PersonalData(new InMemoryExtractionStore(), $sources, new SequentialIdGenerator(), new ImmediateWriteRunner(), new RecordingEventDispatcher(), new Auditor(new RecordingAuditSink()), new MockClock(Extractions::NOW)), 'acme');
        $tester  = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['scope' => 'party', 'value' => 'B12345678']));
        self::assertStringContainsString('Party keys are off', $tester->getDisplay());
        $sources->cleanUp();
    }
}
