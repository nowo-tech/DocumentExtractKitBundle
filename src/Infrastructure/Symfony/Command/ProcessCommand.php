<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Processes one waiting document now (in this process).
 */
#[AsCommand(name: 'nowo:document-extract:process', description: 'Process a queued or deferred document now')]
final class ProcessCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly ExtractionPipeline $pipeline)
    {
        parent::__construct();
    }

    /**
     * Arguments.
     */
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Extraction id');
    }

    /**
     * Runs the pipeline and prints the resulting status.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = ConsoleValue::string($input->getArgument('id'));
        if (!DocumentId::isValid($id)) {
            $output->writeln('<error>Invalid id.</error>');

            return Command::INVALID;
        }
        $status = $this->pipeline->process(new DocumentId($id));
        $output->writeln($status instanceof ExtractionStatus ? $status->value : 'Not waiting (already processed, claimed or unknown).');

        return Command::SUCCESS;
    }
}
