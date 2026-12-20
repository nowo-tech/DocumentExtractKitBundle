<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;

use function str_contains;

use const DNS_AAAA;

/**
 * DNS answers for guard tests (no network): host => addresses; each lookup is recorded. `$answers` may change between
 * calls, like a rebinding resolver would.
 */
final class FakeDnsLookup implements HostnameDnsLookupInterface
{
    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param array<string, list<string>> $answers
     */
    public function __construct(public array $answers = [])
    {
    }

    public function dnsGetRecord(string $hostname, int $type): array
    {
        $this->lookups[] = $hostname;
        $rows            = [];
        foreach ($this->answers[$hostname] ?? [] as $ip) {
            $v6 = str_contains($ip, ':');
            if ($v6 === ($type === DNS_AAAA)) {
                $rows[] = $v6 ? ['ipv6' => $ip] : ['ip' => $ip];
            }
        }

        return $rows;
    }

    public function hostByNameL(string $hostname): array|false
    {
        return false;
    }
}
