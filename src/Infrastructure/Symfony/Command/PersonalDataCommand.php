<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\ErasureResult;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use UnexpectedValueException;

use function explode;
use function in_array;
use function json_encode;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Data-subject requests and deletions: export or erase what the bundle holds about an actor, a host record or a
 * person found by tax id / IBAN / e-mail; erase one document or a whole tenant. Erasures run as the console actor
 * `cli:<--by>` and are audited.
 */
#[AsCommand(name: 'nowo:document-extract:personal-data', description: 'Export or erase personal data (actor, host record, party, document, tenant)')]
final class PersonalDataCommand extends Command
{
    /** Scopes. */
    private const SCOPES = ['actor', 'subject', 'party', 'document', 'tenant'];

    /**
     * Collaborators.
     */
    public function __construct(private readonly PersonalData $personalData, private readonly ?string $defaultTenant = TenantId::DEFAULT)
    {
        parent::__construct();
    }

    /**
     * Arguments and options.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('scope', InputArgument::REQUIRED, 'actor, subject (type:id), party (tax id, IBAN or e-mail), document (id) or tenant')
            ->addArgument('value', InputArgument::OPTIONAL, 'The actor id, type:id, tax id / IBAN / e-mail or document id')
            ->addOption('erase', null, InputOption::VALUE_NONE, 'Erase instead of exporting (actor, subject, document, tenant)')
            ->addOption('all-tenants', null, InputOption::VALUE_NONE, 'Actor scope only: every tenant instead of --tenant')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id' . ($this->defaultTenant === null ? ' (required)' : ''), $this->defaultTenant)
            ->addOption('by', null, InputOption::VALUE_REQUIRED, 'Operator recorded in the audit', 'cli');
    }

    /**
     * Exports or erases.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scope = ConsoleValue::string($input->getArgument('scope'));
        $value = ConsoleValue::string($input->getArgument('value'));
        $erase = $input->getOption('erase') === true;
        try {
            $by = new ActorId('cli:' . ConsoleValue::string($input->getOption('by')));
            if (!in_array($scope, self::SCOPES, true) || ($value === '' && $scope !== 'tenant') || ($erase && $scope === 'party')) {
                throw new InvalidArgumentException('Unknown scope, missing value, or a party cannot be erased (erase its documents).');
            }
            if ($scope === 'actor') {
                $all = $input->getOption('all-tenants') === true;

                return $this->actor($all ? null : TenantOption::of($input, $this->defaultTenant), new ActorId($value), $erase, $by, $output);
            }
            $tenant = TenantOption::of($input, $this->defaultTenant);

            return match ($scope) {
                'subject'  => $this->subject($tenant, self::subjectRef($value), $erase, $by, $output),
                'party'    => $this->print($output, $this->personalData->findByPartyKey($tenant, $value)),
                'document' => $this->document($tenant, $value, $erase, $by, $output),
                default    => $this->tenant($tenant, $erase, $by, $output),
            };
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        } catch (ExtractionNotFoundException) {
            $output->writeln('<error>Not found.</error>');

            return Command::FAILURE;
        } catch (UnexpectedValueException $e) {
            // Party keys off or unusable: a configuration message, never a value.
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
    }

    /**
     * Actor scope (one tenant, or every tenant with --all-tenants).
     */
    private function actor(?TenantId $tenant, ActorId $actor, bool $erase, ActorId $by, OutputInterface $output): int
    {
        if (!$erase) {
            return $this->print($output, $this->personalData->export($tenant, $actor));
        }

        return $this->report($output, $this->personalData->eraseActor($tenant, $actor, $by), 'Erased the actor on %d extraction(s).');
    }

    /**
     * Subject scope.
     */
    private function subject(TenantId $tenant, SubjectRef $subject, bool $erase, ActorId $by, OutputInterface $output): int
    {
        if (!$erase) {
            return $this->print($output, $this->personalData->exportSubject($tenant, $subject));
        }

        return $this->report($output, $this->personalData->eraseSubject($tenant, $subject, $by), 'Erased or unlinked %d document(s).');
    }

    /**
     * Prints an erasure result; rows left make the command fail.
     */
    private function report(OutputInterface $output, ErasureResult $result, string $message): int
    {
        $output->writeln(sprintf($message, $result->done));
        if (!$result->isComplete()) {
            $output->writeln(sprintf('<error>%d document(s) kept changing concurrently and were not erased; run the command again.</error>', $result->remaining));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Document scope.
     */
    private function document(TenantId $tenant, string $id, bool $erase, ActorId $by, OutputInterface $output): int
    {
        if (!DocumentId::isValid($id)) {
            throw new InvalidArgumentException('Invalid document id.');
        }
        if (!$erase) {
            throw new InvalidArgumentException('Export a document through its subject or party.');
        }
        $this->personalData->eraseDocument($tenant, new DocumentId($id), $by);
        $output->writeln('Erased.');

        return Command::SUCCESS;
    }

    /**
     * Tenant scope (erase only).
     */
    private function tenant(TenantId $tenant, bool $erase, ActorId $by, OutputInterface $output): int
    {
        if (!$erase) {
            throw new InvalidArgumentException('A tenant can only be erased.');
        }

        return $this->report($output, $this->personalData->eraseTenant($tenant, $by), 'Erased %d document(s).');
    }

    /**
     * A `type:id` value.
     *
     * @throws InvalidArgumentException
     */
    private static function subjectRef(string $value): SubjectRef
    {
        $parts = explode(':', $value, 2);

        return isset($parts[1]) ? new SubjectRef($parts[0], $parts[1]) : throw new InvalidArgumentException('A subject is type:id.');
    }

    /**
     * Prints JSON.
     *
     * @param list<array<string, mixed>> $data
     */
    private function print(OutputInterface $output, array $data): int
    {
        $output->writeln(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return Command::SUCCESS;
    }
}
