<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Api;

use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\UiTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function array_replace_recursive;
use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Boots the kernel with the REST API under `/api/document-extract/v1` (a stateless Bearer `access_token` firewall on `/api/`),
 * the host access checker and subject access, and sends API requests as a user of the in-memory provider.
 */
abstract class ApiTestCase extends UiTestCase
{
    /** Base path of the API. */
    protected const BASE = '/api/document-extract/v1';

    protected Files $files;

    protected function setUp(): void
    {
        $this->files = new Files();
    }

    protected function tearDown(): void
    {
        $this->files->cleanUp();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $config merged over the API defaults
     * @param array<string, bool> $features
     */
    protected function api(array $config = [], array $features = []): KernelBrowser
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive(['api' => ['enabled' => true], 'security' => ['access_checker' => 'test.access_checker']], $config);

        return $this->ui($merged, ['api' => true] + $features);
    }

    /**
     * Sends a request as `$user` (null: no credentials).
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $files
     * @param array<string, string> $server
     */
    protected function send(string $method, string $path, ?string $user = 'admin', array $parameters = [], array $files = [], array $server = [], ?string $content = null): void
    {
        if ($user !== null) {
            $server += ['HTTP_AUTHORIZATION' => 'Bearer ' . $user];
        }
        $this->browser->request($method, self::BASE . $path, $parameters, $files, $server, $content);
    }

    /**
     * Sends a JSON body.
     *
     * @param array<string, mixed>|list<mixed> $body
     * @param array<string, string> $server
     */
    protected function sendJson(string $method, string $path, array $body, ?string $ifMatch = null, string $user = 'admin', array $server = []): void
    {
        $server += ['CONTENT_TYPE' => 'application/json'];
        if ($ifMatch !== null) {
            $server['HTTP_IF_MATCH'] = $ifMatch;
        }
        $this->send($method, $path, $user, [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * The decoded JSON body of the last answer.
     *
     * @return array<string, mixed>
     */
    protected function data(): array
    {
        $data = json_decode($this->body(), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * Asserts a problem answer.
     */
    protected function assertProblem(int $status, string $code, ?string $reason = null): void
    {
        self::assertSame($status, $this->code(), $this->body());
        self::assertSame('application/problem+json', $this->header('Content-Type'));
        self::assertSame('no-store, private', $this->header('Cache-Control'));
        $data = $this->data();
        self::assertSame($status, $data['status']);
        self::assertSame($code, $data['code']);
        self::assertIsString($data['detail']);
        if ($reason === null) {
            self::assertArrayNotHasKey('reason', $data);
        } else {
            self::assertSame($reason, $data['reason']);
        }
        self::assertTrue(!isset($data['trace']) && !isset($data['exception']), 'no internals');
        self::assertFalse(is_array($data['detail']));
    }
}
