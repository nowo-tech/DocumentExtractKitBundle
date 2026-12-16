<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function json_encode;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Data-subject requests for an actor: export (JSON) what the bundle holds about them, or erase their id.
 */
#[AsCommand(name: 'nowo:document-extract:personal-data', description: 'Export or erase what the bundle holds about an actor')]
final class PersonalDataCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly PersonalData $personalData)
    {
        parent::__construct();
    }

    /**
     * Arguments and options.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('actor', InputArgument::REQUIRED, 'Actor id (user identifier)')
            ->addOption('erase', null, InputOption::VALUE_NONE, 'Replace the actor id by "erased" instead of exporting');
    }

    /**
     * Exports or erases.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $actor = new ActorId((string) $input->getArgument('actor'));
        } catch (InvalidArgumentException) {
            $output->writeln('<error>Invalid actor id.</error>');

            return Command::INVALID;
        }
        if ($input->getOption('erase') === true) {
            $total = 0;
            do {
                $changed = $this->personalData->eraseActor($actor);
                $total += $changed;
            } while ($changed === PersonalData::BATCH);
            $output->writeln(\sprintf('Erased the actor on %d extraction(s).', $total));

            return Command::SUCCESS;
        }
        $output->writeln(json_encode($this->personalData->export($actor), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
