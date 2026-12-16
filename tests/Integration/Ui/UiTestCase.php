<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Ui;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\ConflictingWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_replace_recursive;

/**
 * Boots the UI kernel (TwigBundle, UiKit, FormKit, SecurityBundle with http_basic, the routes under
 * `/document-extract`) on the test database, with the host subject access.
 */
abstract class UiTestCase extends KernelTestCase
{
    protected KernelBrowser $browser;

    /**
     * @param array<string, mixed> $config merged over the UI defaults
     * @param array<string, bool> $features
     */
    protected function ui(array $config = [], array $features = []): KernelBrowser
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['ui' => ['enabled' => true], 'subject_access' => 'test.subject_access'], $config);
        $this->boot($merged, ['ui' => true] + $features);
        self::assertNotNull($this->kernel);
        $this->browser = new KernelBrowser($this->kernel);
        $this->browser->disableReboot();

        return $this->browser;
    }

    /**
     * Signs a user of the in-memory provider in.
     */
    protected function login(string $identifier, string $role = 'ROLE_ADMIN'): void
    {
        $this->browser->loginUser(new InMemoryUser($identifier, 'x', [$role]), 'main');
    }

    /**
     * GET a page.
     */
    protected function get(string $path): Crawler
    {
        return $this->browser->request('GET', $path);
    }

    /**
     * The status of the last response.
     */
    protected function code(): int
    {
        return $this->browser->getResponse()->getStatusCode();
    }

    /**
     * The body of the last response.
     */
    protected function body(): string
    {
        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * A header of the last response.
     */
    protected function header(string $name): ?string
    {
        return $this->browser->getResponse()->headers->get($name);
    }

    /**
     * The stored extraction of a number.
     */
    protected function stored(int $number): ?Extraction
    {
        return $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class)->find(self::docId($number));
    }

    /**
     * The write runner that can be made to give up on a lock conflict.
     */
    protected function writes(): ConflictingWriteRunner
    {
        return $this->service('test.write_runner', ConflictingWriteRunner::class);
    }
}
