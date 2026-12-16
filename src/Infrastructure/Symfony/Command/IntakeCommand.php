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

use function count;
use function is_string;

/**
 * Takes in a local file (scanned, stored, queued) as the console actor `cli:<user>`.
 */
#[AsCommand(name: 'nowo:document-extract:intake', description: 'Take in a document file (scan, store, queue for extraction)')]
final class IntakeCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly IntakeService $intake, private readonly ?string $defaultTenant = TenantId::DEFAULT)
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
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id' . ($this->defaultTenant === null ? ' (required)' : ''), $this->defaultTenant)
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor recorded as uploader', 'cli')
            ->addOption('subject', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Host record to link it to, as type:id (repeatable)')
            ->addOption('idempotency-key', null, InputOption::VALUE_REQUIRED, 'Retry key: the same key returns the same extraction for a day');
    }

    /**
     * Takes the file in and prints the extraction id and status.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $request = new IntakeRequest(
                TenantOption::of($input, $this->defaultTenant),
                new ActorId('cli:' . ConsoleValue::string($input->getOption('actor'))),
                ConsoleValue::string($input->getOption('type')),
                ConsoleValue::string($input->getArgument('file')),
                self::subjects($input),
                self::opt($input, 'idempotency-key'),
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
     * The `--subject type:id` options.
     *
     * @throws InvalidArgumentException on a malformed one
     *
     * @return list<SubjectRef>
     */
    private static function subjects(InputInterface $input): array
    {
        $out = [];
        foreach ((array) $input->getOption('subject') as $value) {
            $parts = explode(':', ConsoleValue::string($value), 2);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException('A --subject is type:id.');
            }
            $out[] = new SubjectRef($parts[0], $parts[1]);
        }

        return $out;
    }

    /**
     * A string option or null.
     */
    private static function opt(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
