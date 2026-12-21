<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function array_replace;
use function file_put_contents;
use function hash;
use function sprintf;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;

/**
 * Boots {@see TestKernel} with a configuration, creates the bundle's tables and runs commands. The compiled
 * containers of a previous run are removed once per class, so the extension, the configuration tree and the compiler
 * passes really run (coverage).
 */
abstract class KernelTestCase extends TestCase
{
    protected ?TestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        $files = new Filesystem();
        $files->remove(sys_get_temp_dir() . '/nowo-document-extract-kernel');
        $files->remove(TestKernel::storageDir());
        $files->mkdir(TestKernel::storageDir());
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     * @param 'first'|'named'|'second'|'standard' $host
     * @param array<string, string> $env environment variables of the kernel
     */
    protected function boot(array $config = [], array $features = [], string $host = 'standard', bool $schema = true, array $env = []): ContainerInterface
    {
        $this->kernel?->shutdown();
        $this->kernel = new TestKernel($config, $features, $host, $env);
        $this->kernel->boot();
        if ($schema) {
            $manager = $this->container()->get('nowo_document_extract_kit.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $tool    = new SchemaTool($manager);
            $classes = $manager->getMetadataFactory()->getAllMetadata();
            $tool->dropSchema($classes);
            $tool->createSchema($classes);
        }

        return $this->container();
    }

    /**
     * The test container of the booted kernel.
     *
     * @phpstan-impure
     */
    protected function container(): ContainerInterface
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * A service of the expected class.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $id, string $class): object
    {
        $service = $this->container()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The bundle's connection.
     */
    protected function connection(): Connection
    {
        return $this->service('nowo_document_extract_kit.connection', Connection::class);
    }

    /**
     * The recording audit sink.
     */
    protected function audit(): RecordingAuditSink
    {
        return $this->service('test.audit', RecordingAuditSink::class);
    }

    /**
     * Runs a command.
     *
     * @param array<string, mixed> $input
     */
    protected function command(string $name, array $input = [], bool $verbose = false): CommandTester
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        $tester      = new CommandTester($application->find($name));
        $tester->execute($input, ['interactive' => false] + ($verbose ? ['verbosity' => OutputInterface::VERBOSITY_VERBOSE] : []));

        return $tester;
    }

    /**
     * A document id from a number.
     */
    protected static function docId(int $number): DocumentId
    {
        return new DocumentId(sprintf('01936f2a-0000-7000-8000-%012d', $number));
    }

    /**
     * Stores an extraction (and, with `$content`, its source file) and returns it.
     *
     * @param array<string, mixed> $payload
     * @param list<SubjectRef> $subjects
     * @param array<string, mixed> $extra further named arguments of the extraction
     */
    protected function seed(
        int $number,
        ExtractionStatus $status = ExtractionStatus::PendingReview,
        string $type = 'receipt',
        array $payload = [],
        array $subjects = [],
        string $tenant = 'default',
        string $uploader = 'admin',
        ?string $content = 'source',
        string $mediaType = 'application/pdf',
        array $extra = [],
    ): Extraction {
        $tenantId  = new TenantId($tenant);
        $id        = self::docId($number);
        $reference = 'missing/' . $id->value;
        if ($content !== null) {
            $path = (string) tempnam(sys_get_temp_dir(), 'docx');
            file_put_contents($path, $content);
            $reference = $this->service(SourceFileStoreInterface::class, SourceFileStoreInterface::class)->put($tenantId, $id, $path, $mediaType);
        }
        $at = new DateTimeImmutable('2026-11-24 09:00:00', new DateTimeZone('UTC'));
        /** @var array<string, mixed> $arguments */
        $arguments = [
            'id'           => $id,
            'tenant'       => $tenantId,
            'documentType' => $type,
            'status'       => $status,
            'source'       => new SourceFile($reference, $mediaType, $content === null ? 10 : strlen($content), hash('sha256', $content . $number), 1),
            'uploadedBy'   => new ActorId($uploader),
            'createdAt'    => $at->modify('+' . $number . ' minutes'),
            'updatedAt'    => $at,
            'subjects'     => $subjects,
            'payload'      => $payload,
        ];
        $arguments = array_replace($arguments, $extra);
        // Named arguments from an array: the overrides keep the constructor's own checks.
        $extraction = (new ReflectionClass(Extraction::class))->newInstanceArgs($arguments);

        return $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class)->insert($extraction);
    }
}
