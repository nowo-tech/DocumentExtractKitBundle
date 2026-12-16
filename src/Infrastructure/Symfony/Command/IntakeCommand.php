<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Takes in a local file (scanned, stored, queued) as the console actor `cli:<user>`.
 */
#[AsCommand(name: 'nowo:document-extract:intake', description: 'Take in a document file (scan, store, queue for extraction)')]
final class IntakeCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly IntakeService $intake, private readonly string $defaultTenant = TenantId::DEFAULT)
    {
        parent::__construct();
    }

    /**
     * Arguments and options.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path of the document')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Document type (receipt, invoice, bank_statement…)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id', $this->defaultTenant)
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor recorded as uploader', 'cli')
            ->addOption('subject-type', null, InputOption::VALUE_REQUIRED, 'Host record type to attach it to')
            ->addOption('subject-id', null, InputOption::VALUE_REQUIRED, 'Host record id to attach it to');
    }

    /**
     * Takes the file in and prints the extraction id and status.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $request = new IntakeRequest(
                new TenantId((string) $input->getOption('tenant')),
                new ActorId('cli:' . (string) $input->getOption('actor')),
                (string) $input->getOption('type'),
                (string) $input->getArgument('file'),
                SubjectRef::fromNullable(self::opt($input, 'subject-type'), self::opt($input, 'subject-id')),
            );
            $extraction = $this->intake->intake($request);
        } catch (IntakeRefusedException $e) {
            $output->writeln('<error>Refused: ' . $e->reason . '</error>');

            return Command::FAILURE;
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }
        $output->writeln($extraction->id->value . ' ' . $extraction->status->value);

        return Command::SUCCESS;
    }

    /**
     * A string option or null.
     */
    private static function opt(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
